<?php

declare(strict_types=1);

namespace MauticPlugin\EwebAiBundle\Tests\Unit\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use Mautic\CoreBundle\Helper\UserHelper;
use MauticPlugin\EwebAiBundle\Service\AiCopilotService;
use MauticPlugin\EwebAiBundle\Service\AiQuota;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Le service vérifie le budget du mois avant chaque appel au fournisseur et
 * note la consommation de chaque réponse.
 */
final class AiCopilotBudgetTest extends TestCase
{
    private const ENV = ['SENDLY_ANTHROPIC_KEY', 'SENDLY_AI_ENTITLED', 'SENDLY_AI_MONTHLY_BUDGET_USD'];

    /** @var array<string, string|null> */
    private array $sauvegarde = [];

    protected function setUp(): void
    {
        foreach (self::ENV as $cle) {
            $this->sauvegarde[$cle] = $_ENV[$cle] ?? null;
            unset($_ENV[$cle], $_SERVER[$cle]);
            putenv($cle);
        }
        $_ENV['SENDLY_ANTHROPIC_KEY'] = 'test-key';
        $_ENV['SENDLY_AI_ENTITLED']   = '1';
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

    public function testBudgetAtteintAucunAppelNePart(): void
    {
        $_ENV['SENDLY_AI_MONTHLY_BUDGET_USD'] = '0';

        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('request');

        $connexion = $this->createMock(Connection::class);
        $connexion->expects(self::never())->method('insert');

        $service = new AiCopilotService($client, new NullLogger(), 0, $this->quota($connexion));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('AI budget reached.');
        $service->suggestSubjects(['topic' => 'Soldes d’hiver', 'count' => 3]);
    }

    public function testLaConsommationDeChaqueReponseEstNotee(): void
    {
        $_ENV['SENDLY_AI_MONTHLY_BUDGET_USD'] = '10';

        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('request')->willReturn(new Response(200, [], json_encode([
            'model'       => 'claude-haiku-5-5',
            'content'     => [['type' => 'text', 'text' => "Soldes d’hiver : -30 %\nLes soldes commencent\nDernier jour des soldes"]],
            'stop_reason' => 'end_turn',
            'usage'       => ['input_tokens' => 1000, 'output_tokens' => 500],
        ], JSON_THROW_ON_ERROR)));

        $ecrit     = [];
        $connexion = $this->createMock(Connection::class);
        $connexion->method('createQueryBuilder')->willReturnCallback(
            fn () => new QueryBuilder($this->connexionQuiRepond('0'))
        );
        $connexion->expects(self::once())->method('insert')->willReturnCallback(
            function (string $table, array $ligne) use (&$ecrit): int {
                $ecrit = $ligne;

                return 1;
            }
        );

        $service = new AiCopilotService($client, new NullLogger(), 0, $this->quota($connexion));
        self::assertCount(3, $service->suggestSubjects(['topic' => 'Soldes d’hiver', 'count' => 3]));

        self::assertSame(AiQuota::CONSOMMATION, $ecrit['object'] ?? null);
        self::assertSame(350, $ecrit['object_id'] ?? null);
        self::assertSame('claude-haiku-5-5', $ecrit['action'] ?? null);
    }

    private function quota(Connection $connexion): AiQuota
    {
        return new AiQuota($connexion, $this->createMock(UserHelper::class), new RequestStack(), new NullLogger());
    }

    private function connexionQuiRepond(string $valeur): Connection
    {
        $resultat = $this->createMock(Result::class);
        $resultat->method('fetchOne')->willReturn($valeur);

        $connexion = $this->createMock(Connection::class);
        $connexion->method('executeQuery')->willReturn($resultat);

        return $connexion;
    }
}
