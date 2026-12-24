<?php

namespace Mautic\ReportBundle\Scheduler\Model;

use Mautic\EmailBundle\Helper\SystemEmail;
use Mautic\ReportBundle\Entity\Report;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @phpstan-import-type SystemMessage from SystemEmail
 */
class MessageSchedule
{
    public function __construct(
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $router,
        private SystemEmail $systemEmail,
    ) {
    }

    /**
     * @return array<string, mixed>
     *
     * @phpstan-return SystemMessage
     */
    public function getMessageForAttachedFile(Report $report, bool $zipped = false): array
    {
        return $this->getMessage(
            $report,
            'mautic.report.schedule.email.intro_attached',
            $zipped ? 'mautic.report.schedule.email.format_zip' : 'mautic.report.schedule.email.format_csv',
            'mautic.report.schedule.email.button_view',
            $this->router->generate('mautic_report_view', ['objectId' => $report->getId()], UrlGeneratorInterface::ABSOLUTE_URL)
        );
    }

    /**
     * @return array<string, mixed>
     *
     * @phpstan-return SystemMessage
     */
    public function getMessageForLinkedFile(Report $report): array
    {
        return $this->getMessage(
            $report,
            'mautic.report.schedule.email.intro_linked',
            'mautic.report.schedule.email.format_zip',
            'mautic.report.schedule.email.button_download',
            $this->router->generate('mautic_report_download', ['reportId' => $report->getId()], UrlGeneratorInterface::ABSOLUTE_URL)
        );
    }

    public function getSubject(Report $report): string
    {
        return $this->translator->trans(
            'mautic.report.schedule.email.subject',
            ['%report_name%' => $report->getName(), '%date%' => $this->systemEmail->date(new \DateTime())]
        );
    }

    /**
     * @return array<string, mixed>
     *
     * @phpstan-return SystemMessage
     */
    private function getMessage(Report $report, string $intro, string $format, string $button, string $url): array
    {
        return [
            'icon'  => 'file-chart',
            'pill'  => ['tone' => 'ok', 'label' => $this->translator->trans('mautic.report.schedule.email.pill')],
            'title' => $this->translator->trans('mautic.report.schedule.email.title'),
            'intro' => $this->translator->trans($intro),
            'fact'  => ['label' => $this->translator->trans('mautic.report.schedule.email.report'), 'value' => (string) $report->getName()],
            'rows'  => [
                $this->translator->trans('mautic.report.schedule.email.generated') => $this->systemEmail->dateTime(new \DateTime()),
                $this->translator->trans('mautic.report.schedule.email.format')    => $this->translator->trans($format),
            ],
            'button' => ['label' => $this->translator->trans($button), 'url' => $url],
            'note'   => $this->translator->trans('mautic.report.schedule.email.note'),
            'reason' => $this->translator->trans('mautic.report.schedule.email.reason'),
        ];
    }
}
