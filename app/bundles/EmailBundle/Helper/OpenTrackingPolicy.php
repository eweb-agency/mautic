<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Helper;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\InvalidFieldNameException;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\LeadBundle\Entity\Lead;

/**
 * Sendly : dit si les ouvertures d'un contact peuvent être mesurées.
 *
 * Un seul endroit décide, pour l'envoi (image de suivi dans l'e-mail) comme
 * pour la réception (ouverture, version navigateur, clic, réponse) : un choix
 * retiré après l'envoi vaut donc aussi pour les e-mails déjà partis.
 */
class OpenTrackingPolicy
{
    public const PARAMETER        = 'email_open_tracking';
    public const LEGACY_PARAMETER = 'mailer_append_tracking_pixel';

    public const MODE_ALL     = 'all';
    public const MODE_CONSENT = 'consent';
    public const MODE_NONE    = 'none';
    public const MODES        = [self::MODE_ALL, self::MODE_CONSENT, self::MODE_NONE];

    /** Champ de contact créé quand l'espace passe à « selon l'accord ». */
    public const FIELD_ALIAS    = 'suivi_ouvertures';
    public const FIELD_ACCEPTED = 'accepte';
    public const FIELD_REFUSED  = 'refuse';

    public function __construct(
        private CoreParametersHelper $coreParametersHelper,
        private Connection $connection,
    ) {
    }

    /**
     * Tant que le réglage n'a pas été enregistré, l'ancien (« ajouter l'image
     * de suivi ») garde son sens : un espace existant ne change pas.
     */
    public static function resolveMode(mixed $mode, mixed $legacyPixel): string
    {
        if (in_array($mode, self::MODES, true)) {
            return $mode;
        }

        return null === $legacyPixel || (bool) $legacyPixel ? self::MODE_ALL : self::MODE_NONE;
    }

    public function getMode(): string
    {
        return self::resolveMode(
            $this->coreParametersHelper->get(self::PARAMETER),
            $this->coreParametersHelper->get(self::LEGACY_PARAMETER)
        );
    }

    /**
     * @param Lead|array<string, mixed>|null $contact
     */
    public function isAllowed(Lead|array|null $contact): bool
    {
        return match ($this->getMode()) {
            self::MODE_ALL  => true,
            self::MODE_NONE => false,
            default         => self::FIELD_ACCEPTED === $this->getChoice($contact),
        };
    }

    /**
     * Le choix du contact, null s'il n'a pas répondu (ou s'il est inconnu).
     *
     * @param Lead|array<string, mixed>|null $contact
     */
    private function getChoice(Lead|array|null $contact): ?string
    {
        // Les envois transmettent la fiche complète : pas de requête de plus.
        if (is_array($contact) && array_key_exists(self::FIELD_ALIAS, $contact)) {
            return is_string($contact[self::FIELD_ALIAS]) ? $contact[self::FIELD_ALIAS] : null;
        }

        $id = $contact instanceof Lead ? $contact->getId() : ($contact['id'] ?? null);
        if (!$id) {
            return null;
        }

        try {
            $choice = $this->connection->createQueryBuilder()
                ->select('l.'.self::FIELD_ALIAS)
                ->from(MAUTIC_TABLE_PREFIX.'leads', 'l')
                ->where('l.id = :id')
                ->setParameter('id', (int) $id)
                ->executeQuery()
                ->fetchOne();
        } catch (InvalidFieldNameException) {
            // Le champ n'existe pas (encore) : personne n'a donné son accord.
            return null;
        }

        return is_string($choice) ? $choice : null;
    }
}
