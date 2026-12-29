<?php

declare(strict_types=1);

namespace MauticPlugin\EwebSaasBundle\EventListener;

use Mautic\ConfigBundle\ConfigEvents;
use Mautic\ConfigBundle\Event\ConfigEvent;
use Mautic\EmailBundle\Helper\OpenTrackingPolicy;
use MauticPlugin\EwebSaasBundle\Service\OpenTrackingField;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Crée le champ de contact avant d'enregistrer « selon l'accord ». Si le champ
 * ne peut pas être créé, le réglage n'est pas enregistré : sans lui, plus
 * personne ne pourrait donner son accord.
 */
final class OpenTrackingConfigSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly OpenTrackingField $field,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ConfigEvents::CONFIG_PRE_SAVE => ['onConfigPreSave', 0],
        ];
    }

    public function onConfigPreSave(ConfigEvent $event): void
    {
        $config = $event->getConfig('emailconfig');

        if (OpenTrackingPolicy::MODE_CONSENT !== ($config[OpenTrackingPolicy::PARAMETER] ?? null)) {
            return;
        }

        try {
            $this->field->ensureExists();
        } catch (\Throwable $exception) {
            $this->logger->error('Champ « suivi des ouvertures » non créé : '.$exception->getMessage(), ['exception' => $exception]);
            $event->setError('sendly.suivi.champ.erreur', [], 'emailconfig', OpenTrackingPolicy::PARAMETER);
        }
    }
}
