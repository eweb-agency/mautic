<?php

declare(strict_types=1);

namespace MauticPlugin\EwebSaasBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\UserBundle\Security\LocalLoginGate;
use Symfony\Component\Console\Command\Command;

final class EmergencyLoginCommandFunctionalTest extends MauticMysqlTestCase
{
    private const COMMAND = 'mautic:saas:login:emergency';

    protected function setUp(): void
    {
        $this->configParams['saml_idp_metadata'] = 'any_string';
        parent::setUp();
    }

    protected function beforeTearDown(): void
    {
        self::getContainer()->get(LocalLoginGate::class)->close();
    }

    public function testOpenShowClose(): void
    {
        $this->assertFalse($this->runAction([])['open']);

        $opened = $this->runAction(['action' => 'open', '--minutes' => '10']);
        $this->assertTrue($opened['open']);
        $this->assertEqualsWithDelta(600, $opened['secondsLeft'], 2);
        $this->assertTrue($this->runAction(['action' => 'status'])['open']);

        $this->assertFalse($this->runAction(['action' => 'close'])['open']);
    }

    public function testRefusesABadDuration(): void
    {
        foreach (['0', '61', '-5', 'x'] as $minutes) {
            $this->assertSame(Command::INVALID, $this->testSymfonyCommand(self::COMMAND, ['action' => 'open', '--minutes' => $minutes])->getStatusCode());
        }
        $this->assertSame(Command::INVALID, $this->testSymfonyCommand(self::COMMAND, ['action' => 'stay-open'])->getStatusCode());
        $this->assertFalse(self::getContainer()->get(LocalLoginGate::class)->isOpen());
    }

    /**
     * @param array<string, string> $input
     *
     * @return array{ssoOnly: bool, open: bool, secondsLeft: int}
     */
    private function runAction(array $input): array
    {
        $tester = $this->testSymfonyCommand(self::COMMAND, $input);
        $tester->assertCommandIsSuccessful();

        return json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
    }
}
