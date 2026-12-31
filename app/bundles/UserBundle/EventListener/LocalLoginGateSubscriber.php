<?php

declare(strict_types=1);

namespace Mautic\UserBundle\EventListener;

use Mautic\UserBundle\Security\LocalLoginGate;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\HttpUtils;

/**
 * While the local form is closed, passwords are refused before the firewall
 * reads them, and local passwords cannot be reset either.
 */
final class LocalLoginGateSubscriber implements EventSubscriberInterface
{
    private const ROUTES = ['mautic_user_logincheck', 'mautic_user_passwordreset', 'mautic_user_passwordresetconfirm'];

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
        if (!$event->isMainRequest() || $this->gate->isOpen()) {
            return;
        }

        $request = $event->getRequest();
        // The second test is the one the form authenticator itself relies on.
        if (in_array($request->attributes->get('_route'), self::ROUTES, true) || $this->httpUtils->checkRequestPath($request, '/s/login_check')) {
            $event->setResponse(new RedirectResponse($this->urlGenerator->generate('login')));
        }
    }
}
