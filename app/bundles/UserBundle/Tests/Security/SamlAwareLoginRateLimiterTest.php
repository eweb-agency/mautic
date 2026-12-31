<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\Security;

use Mautic\UserBundle\Security\SamlAwareLoginRateLimiter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RateLimiter\PeekableRequestRateLimiterInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimit;

final class SamlAwareLoginRateLimiterTest extends TestCase
{
    public function testSsoIsNeverCounted(): void
    {
        $inner = $this->createMock(PeekableRequestRateLimiterInterface::class);
        $inner->expects($this->never())->method($this->anything());

        $limiter = new SamlAwareLoginRateLimiter($inner);
        $request = $this->request('lightsaml_sp.login_check');
        $this->assertTrue($limiter->consume($request)->isAccepted());
        $this->assertTrue($limiter->peek($request)->isAccepted());
        $limiter->reset($request);
    }

    public function testPasswordsAreCounted(): void
    {
        $refused = new RateLimit(0, new \DateTimeImmutable('+30 minutes'), false, 3);
        $request = $this->request('mautic_user_logincheck');
        $inner   = $this->createMock(PeekableRequestRateLimiterInterface::class);
        $inner->expects($this->once())->method('consume')->with($request)->willReturn($refused);
        $inner->expects($this->once())->method('peek')->with($request)->willReturn($refused);
        $inner->expects($this->once())->method('reset')->with($request);

        $limiter = new SamlAwareLoginRateLimiter($inner);
        $this->assertSame($refused, $limiter->consume($request));
        $this->assertSame($refused, $limiter->peek($request));
        $limiter->reset($request);
    }

    private function request(string $route): Request
    {
        $request = new Request();
        $request->attributes->set('_route', $route);

        return $request;
    }
}
