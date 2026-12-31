<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Security;

use Symfony\Component\HttpFoundation\RateLimiter\PeekableRequestRateLimiterInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimit;

/**
 * Keeps password attempts from locking single sign-on.
 *
 * Both share a firewall, hence a counter. Counting attempts makes sense for a
 * password that can be guessed, not for a signed response from the identity
 * provider.
 */
final class SamlAwareLoginRateLimiter implements PeekableRequestRateLimiterInterface
{
    private const SAML_CHECK_ROUTE = 'lightsaml_sp.login_check';

    public function __construct(private PeekableRequestRateLimiterInterface $limiter)
    {
    }

    public function consume(Request $request): RateLimit
    {
        return $this->isSaml($request) ? $this->unlimited() : $this->limiter->consume($request);
    }

    public function peek(Request $request): RateLimit
    {
        return $this->isSaml($request) ? $this->unlimited() : $this->limiter->peek($request);
    }

    public function reset(Request $request): void
    {
        if (!$this->isSaml($request)) {
            $this->limiter->reset($request);
        }
    }

    private function isSaml(Request $request): bool
    {
        return self::SAML_CHECK_ROUTE === $request->attributes->get('_route');
    }

    private function unlimited(): RateLimit
    {
        return new RateLimit(\PHP_INT_MAX, new \DateTimeImmutable(), true, \PHP_INT_MAX);
    }
}
