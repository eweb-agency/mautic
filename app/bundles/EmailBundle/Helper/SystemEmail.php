<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Helper;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * L'habillage des e-mails que l'espace envoie de lui-même à ses utilisateurs :
 * export prêt, rapport programmé, réponse à un formulaire, alerte technique.
 *
 * Tout est échappé par le gabarit, sauf `content`, qui est du HTML.
 *
 * @phpstan-type SystemMessage array{
 *     icon: string,
 *     title: string,
 *     intro: string,
 *     reason: string,
 *     preview?: string,
 *     pill?: array{tone: string, label: string},
 *     fact?: array{label: string, value: string},
 *     rows?: array<string, string>,
 *     sections?: array<string, array<string, string>>,
 *     content?: string,
 *     button?: array{label: string, url: string},
 *     note?: string,
 * }
 */
class SystemEmail
{
    public function __construct(
        private Environment $twig,
        private TranslatorInterface $translator,
        private CoreParametersHelper $coreParametersHelper,
    ) {
    }

    /**
     * @param SystemMessage $message
     */
    public function apply(MailHelper $mailer, array $message): void
    {
        $mailer->setBody($this->html($message));
        $mailer->setPlainText($this->text($message));
    }

    /**
     * @param SystemMessage $message
     */
    public function html(array $message): string
    {
        return $this->twig->render('@MauticEmail/System/message.html.twig', [
            'message'  => $message,
            'language' => $this->language(),
        ]);
    }

    /**
     * La version texte, écrite et non déduite du HTML : la conversion d'un
     * gabarit en tableaux est illisible.
     *
     * @param SystemMessage $message
     */
    public function text(array $message): string
    {
        $blocks = [$message['title'], $message['intro']];
        $facts  = isset($message['fact']) ? [$message['fact']['label'] => $message['fact']['value']] : [];

        $blocks[] = $this->lines($facts + ($message['rows'] ?? []));

        foreach ($message['sections'] ?? [] as $title => $rows) {
            $blocks[] = $title."\n".$this->lines($rows);
        }

        if (isset($message['button'])) {
            $blocks[] = $message['button']['label'].rtrim($this->colon())."\n".$message['button']['url'];
        }

        $blocks[] = $message['note'] ?? '';
        $blocks[] = $message['reason'];

        return implode("\n\n", array_filter($blocks, static fn (string $block): bool => '' !== $block));
    }

    public function date(\DateTimeInterface $date, ?string $timezone = null): string
    {
        return $this->format($date, 'mautic.email.system.date_pattern', $timezone);
    }

    public function dateTime(\DateTimeInterface $date, ?string $timezone = null): string
    {
        return $this->format($date, 'mautic.email.system.datetime_pattern', $timezone);
    }

    public function number(int $number): string
    {
        return (string) (new \NumberFormatter($this->translator->getLocale(), \NumberFormatter::DECIMAL))->format($number);
    }

    private function format(\DateTimeInterface $date, string $pattern, ?string $timezone): string
    {
        $formatter = new \IntlDateFormatter(
            $this->translator->getLocale(),
            \IntlDateFormatter::NONE,
            \IntlDateFormatter::NONE,
            $timezone ?: ($this->coreParametersHelper->get('default_timezone') ?: 'UTC'),
            null,
            $this->translator->trans($pattern)
        );

        return (string) $formatter->format($date);
    }

    /**
     * @param array<string, string> $rows
     */
    private function lines(array $rows): string
    {
        return implode("\n", array_map(
            fn (string $label, string $value): string => $label.$this->colon().$value,
            array_map(strval(...), array_keys($rows)),
            $rows
        ));
    }

    private function colon(): string
    {
        return 'fr' === $this->language() ? "\u{a0}: " : ': ';
    }

    private function language(): string
    {
        return str_starts_with($this->translator->getLocale(), 'fr') ? 'fr' : 'en';
    }
}
