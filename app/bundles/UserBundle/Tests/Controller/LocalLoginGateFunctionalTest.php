<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\UserBundle\Security\LocalLoginGate;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

final class LocalLoginGateFunctionalTest extends MauticMysqlTestCase
{
    private const PASSWORD = 'Maut1cR0cks!';

    protected function setUp(): void
    {
        if (strpos($this->name(), 'WithSaml') > 0) {
            $this->configParams['saml_idp_metadata'] = 'any_string';
        }

        parent::setUp();
        $this->logoutUser();
        $this->clearAttempts();
        $this->client->followRedirects(false);
    }

    protected function beforeTearDown(): void
    {
        putenv('MAUTIC_AUTH_FAILURE_REDIRECT_URL');
        self::getContainer()->get(LocalLoginGate::class)->close();
        $this->clearAttempts();
    }

    public function testLoginPageSendsToSsoWithSaml(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/login');
        $this->assertResponseStatusCodeSame(200);
        $this->assertResponseHeaderSame('Refresh', '0; url=/s/dashboard');
        $this->assertCount(0, $crawler->filter('input[name="_password"]'));
        $this->assertSame('/s/dashboard', $crawler->filter('a.btn-primary')->attr('href'));
        $this->assertStringNotContainsString('SendlyAiConfig', (string) $this->client->getResponse()->getContent());

        $this->client->request(Request::METHOD_GET, '/s/dashboard');
        $this->assertResponseRedirects('/saml/discovery');
    }

    public function testRightPasswordIsRefusedWithSaml(): void
    {
        $this->submit($this->openForm(), self::PASSWORD, close: true);
        $this->assertResponseRedirects('/s/login');
        $this->assertSignedOut();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function passwordResetPaths(): iterable
    {
        yield 'ask' => ['/passwordreset'];
        yield 'confirm' => ['/passwordresetconfirm'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('passwordResetPaths')]
    public function testPasswordResetIsClosedWithSaml(string $path): void
    {
        $this->client->request(Request::METHOD_GET, $path);
        $this->assertResponseRedirects('/s/login');
    }

    public function testLogoutDoesNotSignBackInWithSaml(): void
    {
        $this->submit($this->openForm(), self::PASSWORD);
        $this->client->request(Request::METHOD_GET, '/s/logout');
        self::getContainer()->get(LocalLoginGate::class)->close();

        $this->client->request(Request::METHOD_GET, '/s/login');
        $this->assertResponseStatusCodeSame(200);
        $this->assertFalse($this->client->getResponse()->headers->has('Refresh'));
    }

    public function testFailedSignInDoesNotLoopWithSaml(): void
    {
        $this->submit($this->openForm(), 'wrong');
        self::getContainer()->get(LocalLoginGate::class)->close();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/login');
        $this->assertResponseStatusCodeSame(200);
        $this->assertFalse($this->client->getResponse()->headers->has('Refresh'));
        $this->assertStringContainsString('Sign-in did not go through', $crawler->text());
    }

    public function testUnreadableSsoResponseDoesNotLoopWithSaml(): void
    {
        $this->client->request(Request::METHOD_POST, '/s/saml/login_check', ['SAMLResponse' => base64_encode('<x/>')]);
        $this->assertResponseRedirects('/s/login');

        $this->client->request(Request::METHOD_GET, '/s/login');
        $this->assertResponseStatusCodeSame(200);
        $this->assertFalse($this->client->getResponse()->headers->has('Refresh'));
    }

    public function testSendsOnOnlyOnceInARowWithSaml(): void
    {
        $sent = [];
        for ($i = 0; $i < 3; ++$i) {
            $this->client->request(Request::METHOD_GET, '/s/login');
            $sent[] = $this->client->getResponse()->headers->has('Refresh');
        }

        $this->assertSame([true, false, true], $sent);
    }

    public function testEmergencyAccessSignsInWithSaml(): void
    {
        $crawler = $this->openForm();
        $this->assertStringContainsString('Emergency access: this page closes in 30 minutes.', $crawler->text());

        $this->submit($crawler, self::PASSWORD);
        $this->assertResponseRedirects('/s/dashboard');
        $this->client->request(Request::METHOD_GET, '/s/account');
        $this->assertResponseStatusCodeSame(200);
    }

    public function testLockoutSaysWhyAndHowLongWithSaml(): void
    {
        putenv('MAUTIC_AUTH_FAILURE_REDIRECT_URL=https://portal.example.com/dashboard');

        $crawler = $this->openForm();
        for ($i = 0; $i < 3; ++$i) {
            $this->submit($crawler, 'wrong');
            $this->assertResponseRedirects('/s/login');
            $crawler = $this->client->followRedirect();
            $this->assertStringContainsString('Invalid login', $crawler->text());
        }

        $this->submit($crawler, self::PASSWORD);
        $this->assertResponseRedirects('/s/login');
        $this->assertMatchesRegularExpression('/Too many attempts with a wrong password.*paused for (29|30) minutes/', $this->client->followRedirect()->text());
        $this->assertSignedOut();
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function applicationFormRequests(): iterable
    {
        foreach (['closed' => false, 'emergency access' => true] as $state => $emergency) {
            yield 'form, '.$state => [Request::METHOD_GET, $emergency];
            yield 'right password, '.$state => [Request::METHOD_POST, $emergency];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('applicationFormRequests')]
    public function testApplicationFormIsClosedWithSaml(string $method, bool $emergency): void
    {
        if ($emergency) {
            self::getContainer()->get(LocalLoginGate::class)->open(30);
        }

        $path = Request::METHOD_POST === $method ? '/oauth/v2/authorize_login_check' : '/oauth/v2/authorize_login';
        $this->client->request($method, $path, ['_username' => 'admin', '_password' => self::PASSWORD]);
        $this->assertResponseRedirects('/s/login');

        // Still not signed in: the consent page asks for it.
        $this->client->request(Request::METHOD_GET, '/oauth/v2/authorize');
        $this->assertResponseRedirects('https://localhost/oauth/v2/authorize_login');
    }

    public function testApplicationFormStaysWhenSamlIsOff(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/oauth/v2/authorize_login');
        $this->assertResponseStatusCodeSame(200);
        $this->assertCount(1, $crawler->filter('input[name="_password"]'));
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function passwordRequests(): iterable
    {
        $basic = 'Basic '.base64_encode('admin:'.self::PASSWORD);
        yield 'first API' => ['/api/contacts', ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => self::PASSWORD, 'HTTP_AUTHORIZATION' => $basic]];
        yield 'second API' => ['/api/v2/projects', ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => self::PASSWORD, 'HTTP_AUTHORIZATION' => $basic]];
    }

    /**
     * @param array<string, string> $server
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('passwordRequests')]
    public function testApplicationsCannotUseAPasswordWithSaml(string $path, array $server): void
    {
        self::getContainer()->get(LocalLoginGate::class)->open(30);

        $this->client->request(Request::METHOD_GET, $path, server: $server);
        $this->assertResponseStatusCodeSame(403);
        $this->assertStringContainsString('access_denied', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @param array<string, string> $server
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('passwordRequests')]
    public function testApplicationsMayUseAPasswordWhenSamlIsOff(string $path, array $server): void
    {
        $this->client->request(Request::METHOD_GET, $path, server: $server);
        $this->assertResponseStatusCodeSame(200);
    }

    public function testFormStaysWhenSamlIsOff(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/login');
        $this->assertResponseStatusCodeSame(200);
        $this->assertFalse($this->client->getResponse()->headers->has('Refresh'));
        $this->assertStringNotContainsString('Emergency access', $crawler->text());

        $this->submit($crawler, self::PASSWORD);
        $this->assertResponseRedirects('/s/dashboard');
    }

    private function openForm(): Crawler
    {
        self::getContainer()->get(LocalLoginGate::class)->open(30);

        return $this->client->request(Request::METHOD_GET, '/s/login');
    }

    private function submit(Crawler $page, string $password, bool $close = false): void
    {
        $form = $page->filter('form[name="login"]')->form(['_username' => 'admin', '_password' => $password]);
        if ($close) {
            self::getContainer()->get(LocalLoginGate::class)->close();
        }
        $this->client->submit($form);
    }

    private function assertSignedOut(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/account');
        $this->assertResponseRedirects('/saml/discovery');
    }

    private function clearAttempts(): void
    {
        $pool = self::getContainer()->get('cache.rate_limiter');
        \assert($pool instanceof CacheItemPoolInterface);
        $pool->clear();
    }
}
