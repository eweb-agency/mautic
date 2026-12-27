<?php

declare(strict_types=1);

namespace Mautic\WebhookBundle\Tests\Unit\Notificator;

use Mautic\WebhookBundle\Entity\Webhook;
use Mautic\WebhookBundle\Notificator\WebhookFailureNotificator;
use Mautic\WebhookBundle\Notificator\WebhookNotificationSender;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class WebhookFailureNotificatorTest extends TestCase
{
    public function testTheAlertLeavesTheSentDataOut(): void
    {
        $webhook    = new Webhook();
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $sender = $this->createMock(WebhookNotificationSender::class);
        $sender->expects($this->once())
            ->method('send')
            ->with(
                $webhook,
                'mautic.webhook.failing',
                '@MauticWebhook/Notifications/webhook-failing.html.twig',
                ['reason' => 'https://crm.example returned 500', 'webhook' => $webhook],
                false
            );

        (new WebhookFailureNotificator($sender, $translator))
            ->send($webhook, 'https://crm.example returned 500 with payload: {"email":"camille@example.com"}');
    }
}
