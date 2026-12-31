<?php

namespace Mautic\UserBundle\Security\Authentication;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

class AuthenticationHandler implements AuthenticationSuccessHandlerInterface, AuthenticationFailureHandlerInterface
{
    public function __construct(
        private RouterInterface $router,
        private LoggerInterface $logger,
    ) {
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token): ?Response
    {
        // Remove post_logout if set
        $request->getSession()->remove('post_logout');

        $format = $request->request->get('format');

        if ('json' == $format) {
            $array    = ['success' => true];
            $response = new Response(json_encode($array));
            $response->headers->set('Content-Type', 'application/json');

            return $response;
        } else {
            $redirectUrl = $request->getSession()->get('_security.main.target_path', $this->router->generate('mautic_dashboard_index'));

            return new RedirectResponse($redirectUrl);
        }
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        // Remove post_logout if set
        $request->getSession()->remove('post_logout');

        $route = $request->attributes->get('_route');
        // The reason only: neither the username nor the address.
        $this->logger->warning('Login refused.', [
            'route'  => $route,
            'reason' => $exception::class,
            'cause'  => null !== $exception->getPrevious() ? $exception->getPrevious()::class : null,
        ]);

        $format = $request->request->get('format');

        if ('json' == $format) {
            $array    = ['success' => false, 'message' => $exception->getMessage()];
            $response = new Response(json_encode($array));
            $response->headers->set('Content-Type', 'application/json');

            return $response;
        } else {
            // Redirect to external URL if configured (e.g. saas-core dashboard).
            // Not from the local form: there, the person must read why it failed.
            $failureRedirectUrl = getenv('MAUTIC_AUTH_FAILURE_REDIRECT_URL');
            if ('mautic_user_logincheck' !== $route && $failureRedirectUrl && str_starts_with($failureRedirectUrl, 'http')) {
                $separator = str_contains($failureRedirectUrl, '?') ? '&' : '?';

                return new RedirectResponse($failureRedirectUrl.$separator.'error=access_denied');
            }

            $request->getSession()->set(SecurityRequestAttributes::AUTHENTICATION_ERROR, $exception);

            return new RedirectResponse($this->router->generate('login'));
        }
    }
}
