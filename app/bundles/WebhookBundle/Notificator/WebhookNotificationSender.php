<?php

declare(strict_types=1);

namespace Mautic\WebhookBundle\Notificator;

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Exception\MissingIdentifierField;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Model\NotificationModel;
use Mautic\EmailBundle\Helper\MailHelper;
use Mautic\EmailBundle\Helper\SystemEmail;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;
use Mautic\WebhookBundle\Entity\Webhook;
use Mautic\WebhookBundle\Event\WebhookNotificationEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * @phpstan-import-type SystemMessage from SystemEmail
 */
class WebhookNotificationSender
{
    public function __construct(
        private Environment $twig,
        private NotificationModel $notificationModel,
        private EntityManager $entityManager,
        private MailHelper $mailer,
        private CoreParametersHelper $coreParametersHelper,
        private UserRepository $userRepository,
        private EventDispatcherInterface $dispatcher,
        private SystemEmail $systemEmail,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $router,
    ) {
    }

    /**
     * @param array<mixed> $templateParameters
     */
    public function send(Webhook $webhook, string $subject, string $templateName, array $templateParameters, bool $stopped): void
    {
        $notificationEvent = $this->dispatcher->dispatch(new WebhookNotificationEvent($webhook));
        if (!$notificationEvent->canSend()) {
            return;
        }
        $users     = $this->getToAndCCUsers($webhook);
        $toUsers   = $users['toUsers'];
        $ccToUser  = $users['ccUser'];

        $details   =  $this->twig->render($templateName, $templateParameters);

        foreach ($toUsers as $user) {
            // Send notification
            $this->notificationModel->addNotification(
                $details,
                'error',
                false,
                $subject,
                null,
                null,
                $user
            );
        }

        $this->sendEmail($toUsers, $ccToUser, $subject, $this->getEmailContent($webhook, (string) ($templateParameters['reason'] ?? ''), $stopped));
    }

    /**
     * @return array<string,mixed>
     *
     * @throws \Doctrine\ORM\Exception\ORMException
     */
    private function getToAndCCUsers(Webhook $webhook): array
    {
        try {
            $owner = $toUser = $this->entityManager->getReference(User::class, $webhook->getCreatedBy());
        } catch (MissingIdentifierField) {
            $owner = $toUser = null;
        }

        $ccToUser = null;

        if (null !== $webhook->getModifiedBy() && $webhook->getCreatedBy() !== $webhook->getModifiedBy()) {
            $modifiedBy = $this->entityManager->getReference(User::class, $webhook->getModifiedBy());

            $toUser   = $modifiedBy; // Send notification to modifier
            $ccToUser = $owner; // And cc e-mail to owner
        }

        $toUsers = [$toUser];
        if (!$toUser) {
            $toUsers = $this->userRepository->getAllAdminUsers();
        }

        return [
            'toUsers' => $toUsers,
            'ccUser'  => $ccToUser,
        ];
    }

    /**
     * @param array<User|null>     $toUsers
     * @param array<string, mixed> $content
     *
     * @phpstan-param SystemMessage $content
     */
    private function sendEmail(array $toUsers, ?User $ccToUser, string $subject, array $content): void
    {
        $emailsArr = [];
        foreach ($toUsers as $user) {
            $emailsArr[] = $user->getEmail();
        }

        $sendToAuthor = $this->coreParametersHelper->get('webhook_send_notification_to_author', 1);
        if ($sendToAuthor) {
            $this->mailer->setTo($emailsArr);
            if ($ccToUser) {
                $this->mailer->setCc([$ccToUser->getEmail()]);
            }
        } else {
            $emailAddresses = array_map('trim', explode(',', $this->coreParametersHelper->get('webhook_notification_email_addresses')));
            $this->mailer->setTo($emailAddresses);
        }

        $this->mailer->setSubject($subject);
        $this->systemEmail->apply($this->mailer, $content);
        $this->mailer->send(true);
    }

    /**
     * @return array<string, mixed>
     *
     * @phpstan-return SystemMessage
     */
    private function getEmailContent(Webhook $webhook, string $reason, bool $stopped): array
    {
        $prefix = 'mautic.webhook.email.'.($stopped ? 'stopped' : 'failing').'.';
        $rows   = [];

        if (null !== $since = $webhook->getUnHealthySince()) {
            $rows[$this->translator->trans('mautic.webhook.email.since')] = $this->systemEmail->dateTime($since);
        }

        if (!str_starts_with($reason, 'http')) {
            $reason = mb_strtoupper(mb_substr($reason, 0, 1)).mb_substr($reason, 1);
        }

        $rows[$this->translator->trans('mautic.webhook.email.reason_label')] = $reason;

        return [
            'icon'   => 'plug',
            'pill'   => ['tone' => 'warning', 'label' => $this->translator->trans($prefix.'pill')],
            'title'  => $this->translator->trans($prefix.'title'),
            'intro'  => $this->translator->trans($prefix.'intro'),
            'fact'   => ['label' => $this->translator->trans('mautic.webhook.email.name'), 'value' => (string) $webhook->getName()],
            'rows'   => $rows,
            'button' => [
                'label' => $this->translator->trans('mautic.webhook.email.button'),
                'url'   => $this->router->generate(
                    'mautic_webhook_action',
                    ['objectAction' => 'view', 'objectId' => $webhook->getId()],
                    UrlGeneratorInterface::ABSOLUTE_URL
                ),
            ],
            'note'   => $this->translator->trans('mautic.webhook.email.note'),
            'reason' => $this->translator->trans('mautic.webhook.email.footer'),
        ];
    }
}
