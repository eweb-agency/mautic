<?php

declare(strict_types=1);

namespace MauticPlugin\EwebSaasBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use PHPUnit\Framework\Assert;

/**
 * Les huit modèles Sendly ouvrent la galerie « Nouvel e-mail », dans leur ordre,
 * et un clic dans la page Thèmes ne peut pas les supprimer : leurs images
 * servent aux e-mails déjà envoyés.
 */
final class ThemesSendlyFunctionalTest extends MauticMysqlTestCase
{
    private const THEMES = [
        'sendly-grande-offre',
        'sendly-vitrine',
        'sendly-la-lettre',
        'sendly-invitation',
        'sendly-fidelite',
        'sendly-notes-de-version',
        'sendly-note-officielle',
        'sendly-rapport-mensuel',
    ];

    public function testLaGalerieCommenceParLesModelesSendly(): void
    {
        $crawler = $this->client->request('GET', '/s/emails/new');
        $this->assertResponseIsSuccessful();

        $cles = $crawler->filter('a[data-theme], button[data-theme]')->extract(['data-theme']);

        Assert::assertSame(self::THEMES, array_slice($cles, 0, 8));
        Assert::assertContains('blank', $cles, 'les autres thèmes suivent');
    }

    public function testUnModeleSendlyNeSeSupprimePas(): void
    {
        $this->client->request('POST', '/s/themes/batchDelete?ids='.rawurlencode('["sendly-vitrine"]'));
        $this->assertResponseIsSuccessful();

        Assert::assertFileExists($this->getContainer()->getParameter('mautic.application_dir').'/themes/sendly-vitrine/config.json');
    }
}
