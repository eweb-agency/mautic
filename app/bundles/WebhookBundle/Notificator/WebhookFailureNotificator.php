<?php

declare(strict_types=1);

namespace Mautic\WebhookBundle\Notificator;

use Mautic\WebhookBundle\Entity\Webhook;
use Symfony\Contracts\Translation\TranslatorInterface;

class WebhookFailureNotificator
{
    public function __construct(
        private WebhookNotificationSender $sender,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param string $reason Translatable key
     */
    public function send(Webhook $webhook, string $reason): void
    {
        $subject = $this->translator->trans('mautic.webhook.failing', [
            '%webhook%' => $webhook->getName(),
        ]);
        // L'erreur cite les données envoyées : elles n'ont rien à faire dans une alerte.
        $reason  = $this->translator->trans(explode(' with payload: ', $reason, 2)[0]);
        $details = ['reason' => $reason, 'webhook' => $webhook];

        $this->sender->send($webhook, $subject, '@MauticWebhook/Notifications/webhook-failing.html.twig', $details, false);
    }
}
