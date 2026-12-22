<?php

declare(strict_types=1);

namespace MauticPlugin\EwebAiBundle\Tests\Unit\Service;

use Doctrine\DBAL\Connection;
use Mautic\CoreBundle\Helper\UserHelper;
use MauticPlugin\EwebAiBundle\Service\AiQuota;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Le coût d'une réponse et les réglages du budget et de la limite horaire.
 * Le compteur en base est couvert par AiQuotaFunctionalTest.
 */
final class AiQuotaTest extends TestCase
{
    /** @var array<string, string|null> */
    private array $sauvegarde = [];

    protected function setUp(): void
    {
        foreach (['SENDLY_AI_MONTHLY_BUDGET_USD', 'SENDLY_AI_HOURLY_LIMIT'] as $cle) {
            $this->sauvegarde[$cle] = $_ENV[$cle] ?? null;
            unset($_ENV[$cle], $_SERVER[$cle]);
            putenv($cle);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->sauvegarde as $cle => $valeur) {
            unset($_ENV[$cle], $_SERVER[$cle]);
            putenv($cle);
            if (null !== $valeur) {
                $_ENV[$cle] = $valeur;
            }
        }
    }

    public function testLeCoutSuitLeTarifDuModele(): void
    {
        // 1 000 jetons d'entrée à 0,10 $ et 500 de sortie à 0,50 $ par million.
        self::assertSame(350, AiQuota::coutMicroDollars('claude-haiku-5-5', ['input_tokens' => 1000, 'output_tokens' => 500]));

        // Entrée 2 $, écriture de cache 2,50 $, lecture 0,10 $, sortie 10 $.
        self::assertSame(14700, AiQuota::coutMicroDollars('claude-sonnet-5-5', [
            'input_tokens'                => 1000,
            'output_tokens'               => 1000,
            'cache_read_input_tokens'     => 2000,
            'cache_creation_input_tokens' => 1000,
        ]));
    }

    public function testUnSuffixeDeVersionGardeLeTarifDuModele(): void
    {
        self::assertSame(
            AiQuota::coutMicroDollars('claude-haiku-5-5', ['input_tokens' => 4000, 'output_tokens' => 900]),
            AiQuota::coutMicroDollars('claude-haiku-5-5-20261201', ['input_tokens' => 4000, 'output_tokens' => 900]),
        );
    }

    public function testAuDelaDeCentMilleJetonsLeTarifLongSApplique(): void
    {
        self::assertSame(77500, AiQuota::coutMicroDollars('claude-haiku-5-5', ['input_tokens' => 150000, 'output_tokens' => 1000]));

        // Le seuil compte aussi les lectures de cache : 10 000 + 95 000 > 100 000.
        self::assertSame(9750, AiQuota::coutMicroDollars('claude-haiku-5-5', [
            'input_tokens'            => 10000,
            'cache_read_input_tokens' => 95000,
        ]));
    }

    public function testLesEcrituresDeCacheAUneHeureOntLeurTarif(): void
    {
        self::assertSame(4000, AiQuota::coutMicroDollars('claude-sonnet-5-5', [
            'cache_creation_input_tokens' => 1000,
            'cache_creation'              => ['ephemeral_5m_input_tokens' => 0, 'ephemeral_1h_input_tokens' => 1000],
        ]));
    }

    public function testUnModeleInconnuEstCompteAuTarifLePlusEleve(): void
    {
        $usage = ['input_tokens' => 1000, 'output_tokens' => 1000];

        self::assertSame(
            AiQuota::coutMicroDollars('claude-sonnet-5-5', $usage),
            AiQuota::coutMicroDollars('un-modele-pas-encore-tarife', $usage),
        );
    }

    public function testLeCoutEstArrondiAuMicroDollarSuperieurEtNeDevientJamaisNegatif(): void
    {
        self::assertSame(1, AiQuota::coutMicroDollars('claude-haiku-5-5', ['output_tokens' => 1]));
        self::assertSame(0, AiQuota::coutMicroDollars('claude-haiku-5-5', ['input_tokens' => -500, 'output_tokens' => 'beaucoup']));
        self::assertSame(0, AiQuota::coutMicroDollars('claude-haiku-5-5', []));
    }

    public function testLeBudgetParDefautEstDeDixDollars(): void
    {
        self::assertSame(10_000_000, $this->quota()->budgetMicroDollars());
    }

    public function testLeBudgetSeRegleParEspace(): void
    {
        $_ENV['SENDLY_AI_MONTHLY_BUDGET_USD'] = '25';
        self::assertSame(25_000_000, $this->quota()->budgetMicroDollars());

        $_ENV['SENDLY_AI_MONTHLY_BUDGET_USD'] = '2.5';
        self::assertSame(2_500_000, $this->quota()->budgetMicroDollars());

        $_ENV['SENDLY_AI_MONTHLY_BUDGET_USD'] = 'beaucoup';
        self::assertSame(10_000_000, $this->quota()->budgetMicroDollars());
    }

    public function testUnBudgetNulCoupeLeCopilotSansInterrogerLaBase(): void
    {
        $_ENV['SENDLY_AI_MONTHLY_BUDGET_USD'] = '0';
        $connexion                            = $this->createMock(Connection::class);
        $connexion->expects(self::never())->method('createQueryBuilder');

        self::assertTrue($this->quota($connexion)->budgetAtteint());

        $_ENV['SENDLY_AI_MONTHLY_BUDGET_USD'] = '-3';
        self::assertTrue($this->quota($connexion)->budgetAtteint());
    }

    public function testLaLimiteHoraireParDefautEstDeSoixante(): void
    {
        self::assertSame(60, $this->quota()->limiteParHeure());

        $_ENV['SENDLY_AI_HOURLY_LIMIT'] = '30';
        self::assertSame(30, $this->quota()->limiteParHeure());

        $_ENV['SENDLY_AI_HOURLY_LIMIT'] = '0';
        self::assertSame(0, $this->quota()->limiteParHeure());

        $_ENV['SENDLY_AI_HOURLY_LIMIT'] = 'trente';
        self::assertSame(60, $this->quota()->limiteParHeure());
    }

    public function testLeMoisSuivantCommenceLePremierAMinuitUtc(): void
    {
        self::assertSame(3600, AiQuota::secondesAvantMoisProchain(new \DateTimeImmutable('2026-12-31 23:00:00', new \DateTimeZone('UTC'))));
        self::assertSame(3600, AiQuota::secondesAvantMoisProchain(new \DateTimeImmutable('2027-01-01 00:00:00', new \DateTimeZone('Europe/Paris'))));
    }

    private function quota(?Connection $connexion = null): AiQuota
    {
        return new AiQuota(
            $connexion ?? $this->createMock(Connection::class),
            $this->createMock(UserHelper::class),
            new RequestStack(),
            new NullLogger(),
        );
    }
}
