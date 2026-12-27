<?php

declare(strict_types=1);

namespace Mautic\WebhookBundle\Notificator;

use Mautic\WebhookBundle\Entity\Webhook;
use Symfony\Contracts\Translation\TranslatorInterface;

class WebhookKillNotificator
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
        $subject = $this->translator->trans('mautic.webhook.stopped');
        $reason  = $this->translator->trans($reason);
        $details = ['reason' => $reason, 'webhook' => $webhook];

        $this->sender->send($webhook, $subject, '@MauticWebhook/Notifications/webhook-killed.html.twig', $details, true);
    }
}
