<?php

declare(strict_types=1);

namespace MauticPlugin\EwebSaasBundle\Service;

use Mautic\EmailBundle\Helper\OpenTrackingPolicy;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Field\Exception\AbortColumnCreateException;
use Mautic\LeadBundle\Model\FieldModel;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Le champ de contact « Suivi des ouvertures » : accepté, refusé ou vide.
 *
 * Il est créé quand l'espace choisit de suivre selon l'accord, et pas avant :
 * les espaces qui n'utilisent pas ce réglage ne voient aucun champ de plus.
 */
final class OpenTrackingField
{
    public function __construct(
        private readonly FieldModel $fieldModel,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /** Sans effet si le champ est déjà là et publié. */
    public function ensureExists(): void
    {
        $field = $this->fieldModel->getEntityByAlias(OpenTrackingPolicy::FIELD_ALIAS);

        if ($field instanceof LeadField) {
            if (!$field->isPublished()) {
                $field->setIsPublished(true);
                $this->fieldModel->saveEntity($field);
            }

            return;
        }

        $field = new LeadField();
        $field->setObject('lead');
        $field->setGroup('core');
        $field->setAlias(OpenTrackingPolicy::FIELD_ALIAS);
        $field->setLabel($this->translator->trans('sendly.suivi.champ'));
        $field->setType('select');
        $field->setProperties([
            'list' => [
                ['label' => $this->translator->trans('sendly.suivi.champ.accepte'), 'value' => OpenTrackingPolicy::FIELD_ACCEPTED],
                ['label' => $this->translator->trans('sendly.suivi.champ.refuse'), 'value' => OpenTrackingPolicy::FIELD_REFUSED],
            ],
        ]);
        $field->setIsPublished(true);
        $field->setIsListable(true);
        // Fixe : on ne le supprime pas par mégarde, l'envoi en dépend.
        $field->setIsFixed(true);
        // Jamais modifiable depuis une adresse de page : c'est un accord.
        $field->setIsPubliclyUpdatable(false);

        try {
            $this->fieldModel->saveEntity($field);
        } catch (AbortColumnCreateException) {
            // Espace réglé pour créer les colonnes en tâche de fond : le champ
            // est enregistré, et personne n'est suivi d'ici là.
        }
    }
}
