<?php

declare(strict_types=1);

namespace MauticPlugin\EwebAiBundle\Tests\Functional;

use Doctrine\DBAL\Types\Types;
use Mautic\CoreBundle\Entity\AuditLog;
use Mautic\CoreBundle\Entity\AuditLogRepository;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\EwebAiBundle\Service\AiCopilotService;
use MauticPlugin\EwebAiBundle\Service\AiQuota;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Les limites du Copilot devant les routes qui interrogent le fournisseur :
 * budget du mois de l'espace, puis demandes de la personne dans l'heure.
 *
 * Les demandes envoyées ici portent un mode inconnu : le contrôleur les
 * refuse en 400 sans jamais appeler le fournisseur. Elles passent donc la
 * garde, sont comptées, et aucun appel réseau n'a lieu.
 */
final class AiQuotaFunctionalTest extends MauticMysqlTestCase
{
    private const VARIABLES = ['SENDLY_ANTHROPIC_KEY', 'SENDLY_AI_ENTITLED', 'SENDLY_AI_HOURLY_LIMIT', 'SENDLY_AI_MONTHLY_BUDGET_USD'];

    /** @var array<string, string|null> */
    private array $sauvegarde = [];

    protected function setUp(): void
    {
        foreach (self::VARIABLES as $cle) {
            $this->sauvegarde[$cle] = $_ENV[$cle] ?? null;
            unset($_ENV[$cle], $_SERVER[$cle]);
            putenv($cle);
        }
        $_ENV['SENDLY_ANTHROPIC_KEY']   = 'cle-de-test';
        $_ENV['SENDLY_AI_ENTITLED']     = '1';
        $_ENV['SENDLY_AI_HOURLY_LIMIT'] = '2';

        parent::setUp();
    }

    protected function beforeTearDown(): void
    {
        foreach ($this->sauvegarde as $cle => $valeur) {
            unset($_ENV[$cle], $_SERVER[$cle]);
            putenv($cle);
            if (null !== $valeur) {
                $_ENV[$cle] = $valeur;
            }
        }
    }

    public function testLaLimiteHoraireRefuseLaDemandeDeTrop(): void
    {
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->demander()['statut']);
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->demander()['statut']);

        $refus = $this->demander();
        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $refus['statut']);
        self::assertSame('limite', $refus['corps']['error'] ?? null);
        self::assertNotSame('', trim((string) ($refus['corps']['message'] ?? '')));
        self::assertGreaterThanOrEqual(60, (int) $this->client->getResponse()->headers->get('Retry-After'));

        self::assertSame(2, $this->lignes(AiQuota::DEMANDE), 'une demande refusée n\'est pas comptée');
    }

    public function testUneDemandeDeLHeureEcouleeNeComptePlus(): void
    {
        $this->ecrireLigne(AiQuota::DEMANDE, 0, new \DateTimeImmutable('-61 minutes', new \DateTimeZone('UTC')), 1);
        $this->ecrireLigne(AiQuota::DEMANDE, 0, new \DateTimeImmutable('-62 minutes', new \DateTimeZone('UTC')), 1);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->demander()['statut']);
    }

    public function testLeBudgetDuMoisAtteintArreteLeCopilot(): void
    {
        $this->ecrireLigne(AiQuota::CONSOMMATION, 10_000_000, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

        $refus = $this->demander();
        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $refus['statut']);
        self::assertSame('quota', $refus['corps']['error'] ?? null);
        self::assertSame(0, $this->lignes(AiQuota::DEMANDE));
    }

    public function testLaDepenseDuMoisPasseNeComptePlus(): void
    {
        $this->ecrireLigne(
            AiQuota::CONSOMMATION,
            10_000_000,
            new \DateTimeImmutable('first day of last month noon', new \DateTimeZone('UTC')),
        );

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->demander()['statut']);
    }

    public function testLeBudgetSeRegleParEspace(): void
    {
        $_ENV['SENDLY_AI_MONTHLY_BUDGET_USD'] = '20';
        $this->ecrireLigne(AiQuota::CONSOMMATION, 10_000_000, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->demander()['statut']);
    }

    public function testSansDroitLeControleurRepondEtRienNEstCompte(): void
    {
        unset($_ENV['SENDLY_AI_ENTITLED']);

        $reponse = $this->demander();
        self::assertSame(Response::HTTP_FORBIDDEN, $reponse['statut']);
        self::assertSame('entitlement', $reponse['corps']['error'] ?? null);
        self::assertSame(0, $this->lignes(AiQuota::DEMANDE));
    }

    public function testLesRoutesSansAppelAuFournisseurNeSontPasComptees(): void
    {
        $this->client->request(Request::METHOD_POST, '/s/ai/credit', ['type' => 'inconnu'], [], $this->createAjaxHeaders());

        self::assertSame(0, $this->lignes(AiQuota::DEMANDE));
    }

    public function testLaConsommationDUneReponseEstNoteeAuTarifDuModele(): void
    {
        $quota = static::getContainer()->get(AiQuota::class);
        \assert($quota instanceof AiQuota);

        $quota->enregistrerConsommation('claude-haiku-5-5', ['input_tokens' => 1000, 'output_tokens' => 500]);

        self::assertSame(350, $quota->depenseDuMois());
    }

    public function testLeServiceDuCopilotRecoitLeCompteur(): void
    {
        $service = static::getContainer()->get(AiCopilotService::class);
        \assert($service instanceof AiCopilotService);

        self::assertInstanceOf(
            AiQuota::class,
            (new \ReflectionProperty(AiCopilotService::class, 'quota'))->getValue($service),
            'sans compteur, ni budget ni consommation dans les vrais appels'
        );
    }

    public function testLesCompteursNePrennentPasLaPlaceDeLActiviteRecente(): void
    {
        $this->connection->insert(MAUTIC_TABLE_PREFIX.'audit_log', [
            'user_id'    => 1,
            'user_name'  => 'Test',
            'bundle'     => 'email',
            'object'     => 'email',
            'object_id'  => 987654,
            'action'     => 'create',
            'date_added' => new \DateTimeImmutable('+1 minute', new \DateTimeZone('UTC')),
            'ip_address' => '',
        ], ['date_added' => Types::DATETIME_IMMUTABLE]);
        for ($i = 0; $i < 5; ++$i) {
            $this->ecrireLigne(AiQuota::DEMANDE, 0, new \DateTimeImmutable('+2 minutes', new \DateTimeZone('UTC')), 1);
        }

        $journal = $this->em->getRepository(AuditLog::class);
        \assert($journal instanceof AuditLogRepository);

        $fil = $journal->getLogForObject(null, null, 3);
        self::assertSame(987654, (int) ($fil[0]['objectId'] ?? 0));
        self::assertNotContains(AiQuota::BUNDLE, array_column($fil, 'bundle'));

        // Demandés par leur nom, les compteurs restent lisibles.
        self::assertCount(3, $journal->getLogForObject(null, null, 3, null, AiQuota::BUNDLE));
    }

    /**
     * @return array{statut: int, corps: array<string, mixed>}
     */
    private function demander(): array
    {
        $this->client->request(Request::METHOD_POST, '/s/ai/generate', ['mode' => 'inconnu'], [], $this->createAjaxHeaders());
        $reponse = $this->client->getResponse();
        $corps   = json_decode((string) $reponse->getContent(), true);

        return ['statut' => $reponse->getStatusCode(), 'corps' => is_array($corps) ? $corps : []];
    }

    private function lignes(string $objet): int
    {
        return (int) $this->connection->createQueryBuilder()
            ->select('COUNT(a.id)')
            ->from(MAUTIC_TABLE_PREFIX.'audit_log', 'a')
            ->where('a.bundle = :bundle')
            ->andWhere('a.object = :objet')
            ->setParameter('bundle', AiQuota::BUNDLE)
            ->setParameter('objet', $objet)
            ->executeQuery()
            ->fetchOne();
    }

    private function ecrireLigne(string $objet, int $valeur, \DateTimeImmutable $date, int $utilisateur = 0): void
    {
        $this->connection->insert(MAUTIC_TABLE_PREFIX.'audit_log', [
            'user_id'    => $utilisateur,
            'user_name'  => 'Test',
            'bundle'     => AiQuota::BUNDLE,
            'object'     => $objet,
            'object_id'  => $valeur,
            'action'     => 'test',
            'date_added' => $date,
            'ip_address' => '',
        ], ['date_added' => Types::DATETIME_IMMUTABLE]);
    }
}
