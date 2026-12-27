<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Unit\Helper;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\Helper\MailHelper;
use Mautic\EmailBundle\Helper\SystemEmail;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class SystemEmailTest extends TestCase
{
    private const MESSAGE = [
        'icon'   => 'file-down',
        'title'  => 'Titre',
        'intro'  => 'Une phrase.',
        'reason' => 'La raison.',
    ];

    public function testLeMessageLePlusCourtSAffiche(): void
    {
        $html = $this->systemEmail()->html(self::MESSAGE);

        self::assertStringContainsString('<html dir="ltr" lang="fr">', $html);
        self::assertStringContainsString('Titre</h1>', $html);
        self::assertStringContainsString('https://espace.test/app/bundles/EmailBundle/Assets/images/system/hero-file-down.png', $html);
        self::assertSame(substr_count($html, '<table'), substr_count($html, '</table>'));
    }

    public function testToutesLesPartiesSAffichent(): void
    {
        $html = $this->systemEmail()->html([
            ...self::MESSAGE,
            'icon'     => 'plug',
            'preview'  => 'Un aperçu.',
            'pill'     => ['tone' => 'warning', 'label' => 'Arrêté'],
            'fact'     => ['label' => 'Contacts', 'value' => '12'],
            'rows'     => ['Format' => 'CSV'],
            'sections' => ['Réponse' => ['Prénom' => 'Camille']],
            'content'  => '<strong>Gras</strong>',
            'button'   => ['label' => 'Ouvrir', 'url' => 'https://espace.test/s/contacts'],
            'note'     => 'Une note.',
        ]);

        foreach (['Un aperçu.', 'Arrêté', 'Contacts', '12', 'Format', 'CSV', 'Réponse', 'Prénom', 'Camille', '<strong>Gras</strong>', 'https://espace.test/s/contacts', 'Une note.', 'La raison.', 'https://app.getsendly.fr/emails/hero-plug.png'] as $part) {
            self::assertStringContainsString($part, $html);
        }

        self::assertSame(substr_count($html, '<table'), substr_count($html, '</table>'));
    }

    public function testLesValeursSontEchappees(): void
    {
        $value = '<a href="https://exemple.test">ici</a>';
        $html  = $this->systemEmail()->html([
            ...self::MESSAGE,
            'title'    => $value,
            'intro'    => $value,
            'fact'     => ['label' => $value, 'value' => $value],
            'rows'     => [$value => $value],
            'sections' => [$value => [$value => $value]],
            'button'   => ['label' => $value, 'url' => $value],
            'note'     => $value,
            'reason'   => $value,
        ]);

        self::assertStringNotContainsString('<a href="https://exemple.test"', $html);
    }

    public function testLaVersionTexteSuitLeMemeOrdre(): void
    {
        $mailer = $this->createMock(MailHelper::class);
        $mailer->expects(self::once())->method('setBody')->with(self::stringContains('Titre</h1>'));
        $mailer->expects(self::once())->method('setPlainText')->with(
            "Titre\n\nUne phrase.\n\nContacts\u{a0}: 12\nFormat\u{a0}: CSV\n\nRéponse\nPrénom\u{a0}: Camille\n\nOuvrir\u{a0}:\nhttps://espace.test/s/contacts\n\nLa raison."
        );

        $this->systemEmail()->apply($mailer, [
            ...self::MESSAGE,
            'fact'     => ['label' => 'Contacts', 'value' => '12'],
            'rows'     => ['Format' => 'CSV'],
            'sections' => ['Réponse' => ['Prénom' => 'Camille']],
            'button'   => ['label' => 'Ouvrir', 'url' => 'https://espace.test/s/contacts'],
        ]);
    }

    public function testLesDatesSuiventLaLangueEtLeFuseau(): void
    {
        $date  = new \DateTimeImmutable('2026-12-24 23:07:00', new \DateTimeZone('UTC'));
        $email = $this->systemEmail();

        self::assertSame('25 décembre 2026', $email->date($date));
        self::assertSame('24 décembre 2026', $email->date($date, 'UTC'));
        self::assertSame("25 décembre 2026 à 0\u{a0}h\u{a0}07", $email->dateTime($date));
        self::assertSame('December 25, 2026', $this->systemEmail('en_US')->date($date));
        self::assertMatchesRegularExpression('/^1\s248$/u', $email->number(1248));
    }

    private function systemEmail(string $locale = 'fr'): SystemEmail
    {
        $translator = new Translator($locale);
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', [
            'mautic.email.system.date_pattern'     => 'd MMMM y',
            'mautic.email.system.datetime_pattern' => "d MMMM y 'à' H\u{a0}'h'\u{a0}mm",
        ], 'fr');
        $translator->addResource('array', ['mautic.email.system.date_pattern' => 'MMMM d, y'], 'en_US');

        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__.'/../../../Resources/views', 'MauticEmail');
        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addFilter(new TwigFilter('trans', $translator->trans(...)));
        $twig->addFunction(new TwigFunction('getAssetUrl', static fn (string $path): string => 'https://espace.test/'.$path));

        $parameters = $this->createMock(CoreParametersHelper::class);
        $parameters->method('get')->with('default_timezone')->willReturn('Europe/Paris');

        return new SystemEmail($twig, $translator, $parameters);
    }
}
