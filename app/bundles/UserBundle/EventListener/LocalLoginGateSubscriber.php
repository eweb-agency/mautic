<?php

declare(strict_types=1);

namespace Mautic\UserBundle\EventListener;

use Mautic\UserBundle\Security\LocalLoginGate;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\HttpUtils;

/**
 * While the local form is closed, passwords are refused before the firewall
 * reads them, and local passwords cannot be reset either.
 *
 * The form shown to connect an outside application stays closed even during an
 * emergency opening: it is of no use to get back in.
 */
final class LocalLoginGateSubscriber implements EventSubscriberInterface
{
    private const ROUTES       = ['mautic_user_logincheck', 'mautic_user_passwordreset', 'mautic_user_passwordresetconfirm'];
    private const OAUTH_ROUTES = ['mautic_oauth2_server_auth_login', 'mautic_oauth2_server_auth_login_check'];

    public function __construct(
        private LocalLoginGate $gate,
        private UrlGeneratorInterface $urlGenerator,
        private HttpUtils $httpUtils,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // After the router (32), before the firewall (8).
        return [KernelEvents::REQUEST => ['onKernelRequest', 20]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->gate->isSsoOnly()) {
            return;
        }

        $request = $event->getRequest();
        if ($this->targets($request, self::OAUTH_ROUTES, '/oauth/v2/authorize_login_check')
            || (!$this->gate->isOpen() && $this->targets($request, self::ROUTES, '/s/login_check'))) {
            $event->setResponse(new RedirectResponse($this->urlGenerator->generate('login')));
        }
    }

    /**
     * @param string[] $routes
     */
    private function targets(Request $request, array $routes, string $checkPath): bool
    {
        // The second test is the one the form authenticator itself relies on.
        return in_array($request->attributes->get('_route'), $routes, true) || $this->httpUtils->checkRequestPath($request, $checkPath);
    }
}
