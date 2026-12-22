<?php

declare(strict_types=1);

namespace MauticPlugin\EwebAiBundle\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use Mautic\CoreBundle\Helper\UserHelper;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Les deux limites du Copilot dans un espace :
 *
 * - un BUDGET MENSUEL, en dollars calculés sur les jetons facturés par le
 *   fournisseur. Atteint, le Copilot s'arrête pour cet espace jusqu'au 1er du
 *   mois suivant (UTC) ; les autres espaces ne sont pas touchés.
 * - un nombre de DEMANDES PAR HEURE et par personne, sur une fenêtre
 *   glissante d'une heure.
 *
 * Réglages par variables d'environnement, que le portail pourra poser par
 * plan : SENDLY_AI_MONTHLY_BUDGET_USD (10 par défaut) et
 * SENDLY_AI_HOURLY_LIMIT (60 par défaut). Zéro coupe le Copilot.
 *
 * STOCKAGE : le journal d'audit du cœur, comme le temps gagné (aucune table
 * nouvelle). Une ligne `consommation` par réponse du fournisseur, coût en
 * micro-dollars dans object_id ; une ligne `demande` par appel d'une route
 * qui interroge le fournisseur. Écriture directe en DBAL : aucun flush de
 * l'ORM au milieu d'une requête qui prépare d'autres entités.
 */
final class AiQuota
{
    public const BUNDLE       = 'eweb_ai';
    public const CONSOMMATION = 'consommation';
    public const DEMANDE      = 'demande';

    public const BUDGET_PAR_DEFAUT = 10.0;
    public const LIMITE_PAR_DEFAUT = 60;

    private const FENETRE = 3600;

    /** Au-delà de ce nombre de jetons d'entrée, Haiku 5.5 passe au tarif long. */
    private const SEUIL_HAIKU = 100_000;

    /**
     * Tarifs publics, en dollars par million de jetons, relevés le 22/12/2026
     * sur la page des tarifs du fournisseur : entrée, écriture de cache à
     * 5 minutes, écriture de cache à 1 heure, lecture de cache, sortie.
     * Un dollar par million de jetons vaut un micro-dollar par jeton.
     */
    private const TARIFS = [
        'claude-haiku-5-5'       => [0.10, 0.125, 0.20, 0.01, 0.50],
        'claude-haiku-5-5:long'  => [0.50, 0.625, 1.00, 0.05, 2.50],
        'claude-sonnet-5-5'      => [2.00, 2.50, 4.00, 0.10, 10.00],
    ];

    /** Modèle inconnu : compté au tarif le plus élevé de la table. */
    private const TARIF_INCONNU = 'claude-sonnet-5-5';

    public function __construct(
        private readonly Connection $connection,
        private readonly UserHelper $userHelper,
        private readonly RequestStack $requestStack,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Coût d'une réponse, en micro-dollars, arrondi au micro-dollar supérieur.
     *
     * @param array<string, mixed> $usage le bloc `usage` de la réponse
     */
    public static function coutMicroDollars(string $modele, array $usage): int
    {
        $entree   = self::jetons($usage, 'input_tokens');
        $sortie   = self::jetons($usage, 'output_tokens');
        $lecture  = self::jetons($usage, 'cache_read_input_tokens');
        $ecriture = self::jetons($usage, 'cache_creation_input_tokens');

        // Détail des écritures de cache par durée, quand la réponse le donne ;
        // sinon tout est compté à 5 minutes, la durée que pose le moteur.
        $detail   = is_array($usage['cache_creation'] ?? null) ? $usage['cache_creation'] : [];
        $uneHeure = self::jetons($detail, 'ephemeral_1h_input_tokens');
        $cinqMin  = isset($detail['ephemeral_5m_input_tokens'])
            ? self::jetons($detail, 'ephemeral_5m_input_tokens')
            : max(0, $ecriture - $uneHeure);

        $tarif = self::tarif($modele, $entree + $lecture + $cinqMin + $uneHeure);

        $cout = $entree * $tarif[0]
            + $cinqMin * $tarif[1]
            + $uneHeure * $tarif[2]
            + $lecture * $tarif[3]
            + $sortie * $tarif[4];

        return (int) ceil($cout);
    }

    /**
     * Note la consommation d'une réponse du fournisseur. Ne lève jamais :
     * la réponse est déjà payée, l'utilisateur doit la recevoir.
     *
     * @param array<string, mixed> $usage
     */
    public function enregistrerConsommation(string $modele, array $usage): void
    {
        try {
            $this->ecrire(self::CONSOMMATION, self::coutMicroDollars($modele, $usage), $modele, [
                'entree'   => self::jetons($usage, 'input_tokens'),
                'sortie'   => self::jetons($usage, 'output_tokens'),
                'lecture'  => self::jetons($usage, 'cache_read_input_tokens'),
                'ecriture' => self::jetons($usage, 'cache_creation_input_tokens'),
            ], $this->utilisateurCourant());
        } catch (\Throwable $e) {
            $this->logger->warning('EwebAiBundle: AI usage could not be recorded: {msg}', ['msg' => $e->getMessage()]);
        }
    }

    /** Dépense du mois en cours (UTC), en micro-dollars. */
    public function depenseDuMois(): int
    {
        $debut = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('first day of this month midnight');

        return (int) $this->connection->createQueryBuilder()
            ->select('COALESCE(SUM(a.object_id), 0)')
            ->from(MAUTIC_TABLE_PREFIX.'audit_log', 'a')
            ->where('a.bundle = :bundle')
            ->andWhere('a.object = :objet')
            ->andWhere('a.date_added >= :debut')
            ->setParameter('bundle', self::BUNDLE)
            ->setParameter('objet', self::CONSOMMATION)
            ->setParameter('debut', $debut->format('Y-m-d H:i:s'))
            ->executeQuery()
            ->fetchOne();
    }

    public function budgetMicroDollars(): int
    {
        $valeur = $this->env('SENDLY_AI_MONTHLY_BUDGET_USD');
        if (null === $valeur || !is_numeric($valeur)) {
            return (int) round(self::BUDGET_PAR_DEFAUT * 1_000_000);
        }

        return max(0, (int) round((float) $valeur * 1_000_000));
    }

    public function budgetAtteint(): bool
    {
        $budget = $this->budgetMicroDollars();

        return 0 === $budget || $this->depenseDuMois() >= $budget;
    }

    public function limiteParHeure(): int
    {
        $valeur = $this->env('SENDLY_AI_HOURLY_LIMIT');
        if (null === $valeur || !ctype_digit($valeur)) {
            return self::LIMITE_PAR_DEFAUT;
        }

        return (int) $valeur;
    }

    public function demandesDeLHeure(int $utilisateur): int
    {
        return (int) $this->requeteFenetre($utilisateur)
            ->select('COUNT(a.id)')
            ->executeQuery()
            ->fetchOne();
    }

    /** Secondes avant qu'une demande de la fenêtre n'en sorte (au moins 60). */
    public function secondesAvantProchaineDemande(int $utilisateur): int
    {
        $plusAncienne = $this->requeteFenetre($utilisateur)
            ->select('MIN(a.date_added)')
            ->executeQuery()
            ->fetchOne();
        if (!is_string($plusAncienne) || '' === $plusAncienne) {
            return 60;
        }

        $sortie = (new \DateTimeImmutable($plusAncienne, new \DateTimeZone('UTC')))->getTimestamp() + self::FENETRE;

        return max(60, $sortie - time());
    }

    public static function secondesAvantMoisProchain(\DateTimeImmutable $maintenant): int
    {
        $utc     = $maintenant->setTimezone(new \DateTimeZone('UTC'));
        $suivant = $utc->modify('first day of next month midnight');

        return max(1, $suivant->getTimestamp() - $utc->getTimestamp());
    }

    public function enregistrerDemande(int $utilisateur, string $nom): void
    {
        $this->ecrire(self::DEMANDE, 0, 'demande', null, [$utilisateur, $nom]);
    }

    private function requeteFenetre(int $utilisateur): QueryBuilder
    {
        $depuis = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-'.self::FENETRE.' seconds');

        return $this->connection->createQueryBuilder()
            ->from(MAUTIC_TABLE_PREFIX.'audit_log', 'a')
            ->where('a.bundle = :bundle')
            ->andWhere('a.object = :objet')
            ->andWhere('a.user_id = :utilisateur')
            ->andWhere('a.date_added > :depuis')
            ->setParameter('bundle', self::BUNDLE)
            ->setParameter('objet', self::DEMANDE)
            ->setParameter('utilisateur', $utilisateur)
            ->setParameter('depuis', $depuis->format('Y-m-d H:i:s'));
    }

    /**
     * @param array<string, int>|null  $details
     * @param array{0: int, 1: string} $utilisateur
     */
    private function ecrire(string $objet, int $valeur, string $action, ?array $details, array $utilisateur): void
    {
        $this->connection->insert(MAUTIC_TABLE_PREFIX.'audit_log', [
            'user_id'    => $utilisateur[0],
            'user_name'  => mb_substr($utilisateur[1], 0, 255),
            'bundle'     => self::BUNDLE,
            'object'     => $objet,
            'object_id'  => $valeur,
            'action'     => mb_substr($action, 0, 50),
            'details'    => $details,
            'date_added' => new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            'ip_address' => mb_substr((string) $this->requestStack->getCurrentRequest()?->getClientIp(), 0, 45),
        ], [
            // Le type de la colonne dans l'entité AuditLog du cœur.
            'details'    => 'array',
            'date_added' => Types::DATETIME_IMMUTABLE,
        ]);
    }

    /** @return array{0: int, 1: string} */
    private function utilisateurCourant(): array
    {
        $utilisateur = $this->userHelper->getUser(true);
        if (null === $utilisateur || (int) $utilisateur->getId() <= 0) {
            return [0, 'Sendly Copilot'];
        }

        return [(int) $utilisateur->getId(), (string) $utilisateur->getName()];
    }

    /** @return array{0: float, 1: float, 2: float, 3: float, 4: float} */
    private static function tarif(string $modele, int $jetonsDEntree): array
    {
        if (str_starts_with($modele, 'claude-haiku-5-5')) {
            return self::TARIFS[$jetonsDEntree > self::SEUIL_HAIKU ? 'claude-haiku-5-5:long' : 'claude-haiku-5-5'];
        }
        if (str_starts_with($modele, 'claude-sonnet-5-5')) {
            return self::TARIFS['claude-sonnet-5-5'];
        }

        return self::TARIFS[self::TARIF_INCONNU];
    }

    /** @param array<string, mixed> $tableau */
    private static function jetons(array $tableau, string $cle): int
    {
        $valeur = $tableau[$cle] ?? 0;

        return is_numeric($valeur) ? max(0, (int) $valeur) : 0;
    }

    private function env(string $cle): ?string
    {
        $valeur = $_ENV[$cle] ?? $_SERVER[$cle] ?? getenv($cle);

        return is_string($valeur) && '' !== trim($valeur) ? trim($valeur) : null;
    }
}
