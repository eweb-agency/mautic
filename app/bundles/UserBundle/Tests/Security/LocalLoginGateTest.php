<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\Security;

use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\UserBundle\Security\LocalLoginGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocalLoginGateTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/'.uniqid('gate', true);
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        @unlink($this->dir.'/local-login-until');
        rmdir($this->dir);
    }

    public function testFormIsAlwaysOpenWithoutSso(): void
    {
        $this->assertTrue($this->gate(false)->isOpen());
    }

    public function testOpensForAWhileThenCloses(): void
    {
        $gate = $this->gate();
        $this->assertFalse($gate->isOpen());

        $gate->open(30);
        $this->assertTrue($gate->isOpen());
        $this->assertEqualsWithDelta(1800, $gate->getSecondsLeft(), 2);

        $gate->close();
        $this->assertFalse($gate->isOpen());
        $gate->close();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableOpenings(): iterable
    {
        yield 'over' => [(string) (time() - 1)];
        yield 'too far away' => [(string) (time() + 7200)];
        yield 'not a time' => ['always'];
        yield 'empty' => [''];
    }

    #[DataProvider('unusableOpenings')]
    public function testUnusableOpeningKeepsItClosed(string $content): void
    {
        file_put_contents($this->dir.'/local-login-until', $content);
        $this->assertFalse($this->gate()->isOpen());
    }

    public function testRefusesALongOpening(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->gate()->open(61);
    }

    private function gate(bool $saml = true): LocalLoginGate
    {
        $paths = $this->createMock(PathsHelper::class);
        $paths->method('getLocalConfigurationFile')->willReturn($this->dir.'/local.php');

        return new LocalLoginGate($saml, $paths);
    }
}
