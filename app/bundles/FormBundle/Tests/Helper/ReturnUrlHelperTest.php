<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Tests\Helper;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\FormBundle\Helper\ReturnUrlHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ReturnUrlHelperTest extends TestCase
{
    /**
     * @return iterable<string, array{0: mixed, 1: ?string, 2: ?string, 3?: list<string>}>
     */
    public static function dataReturnUrls(): iterable
    {
        $page = 'https://www.customer.example/contact';

        yield 'no return URL: the page that sent the form' => ['', $page, $page];
        yield 'no return URL: the page keeps its query' => [null, $page.'?email=jane@doe.example&a=1', $page.'?email=jane%40doe.example&a=1'];
        yield 'no return URL: previous messages are removed' => [null, $page.'?mauticError=oops', $page];
        yield 'another page of the website that sent the form' => ['https://www.customer.example/thanks', $page, 'https://www.customer.example/thanks'];
        yield 'browser that only sends the origin' => ['https://www.customer.example/thanks', 'https://www.customer.example/', 'https://www.customer.example/thanks'];
        yield 'relative URL' => ['/my-landing-page', null, '/my-landing-page'];
        yield 'this instance' => ['https://space.example/page', null, 'https://space.example/page'];
        yield 'listed domain' => ['https://trusted.example/landing', null, 'https://trusted.example/landing', ['https://trusted.example']];
        yield 'listed wildcard domain' => ['https://sub.wildcard.example/page', null, 'https://sub.wildcard.example/page', ['https://*.wildcard.example']];

        yield 'nothing to go back to' => ['', null, null];
        yield 'other website' => ['https://other.example/page', $page, null];
        yield 'other website, no referer' => ['https://other.example/page', null, null];
        yield 'other website than the listed one' => ['https://other.example/page', null, null, ['https://trusted.example']];
        yield 'protocol-relative URL' => ['//other.example/page', $page, null];
        yield 'relative URL with a backslash' => ['/\\other.example/page', $page, null];
        yield 'absolute URL with a backslash' => ['https://other.example\\@www.customer.example/page', $page, null];
        yield 'credentials before the host' => ['https://www.customer.example:x@other.example/page', $page, null];
        yield 'trusted name used as a subdomain' => ['https://www.customer.example.other.example/', $page, null];
        yield 'script' => ['javascript:alert(1)', $page, null];
        yield 'not a string' => [['https://other.example/page'], null, null];
    }

    /**
     * @param list<string> $validDomains
     */
    #[DataProvider('dataReturnUrls')]
    public function testGetTrustedUrl(mixed $requestedUrl, ?string $referer, ?string $expected, array $validDomains = []): void
    {
        $coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $coreParametersHelper->method('get')->willReturnMap([
            ['site_url', null, 'https://space.example'],
            ['cors_valid_domains', null, $validDomains],
        ]);

        $request = Request::create('https://space.example/form/submit', 'POST');
        $request->server->remove('HTTP_REFERER');
        if (null !== $referer) {
            $request->server->set('HTTP_REFERER', $referer);
        }

        $this->assertSame($expected, (new ReturnUrlHelper($coreParametersHelper))->getTrustedUrl($request, $requestedUrl));
    }
}
