<?php

declare(strict_types=1);

namespace MauticPlugin\EwebSaasBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\PluginBundle\Entity\Integration;
use Mautic\PluginBundle\Entity\Plugin;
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
        // Comme dans un espace Sendly : sans éditeur actif, le moteur ne propose
        // que les anciens thèmes et aucun modèle MJML.
        $this->activerEditeur();

        $crawler = $this->client->request('GET', '/s/emails/new');
        $this->assertResponseIsSuccessful();

        $cles = $crawler->filter('a[data-theme], button[data-theme]')->extract(['data-theme']);

        Assert::assertSame(self::THEMES, array_slice($cles, 0, 8));
        Assert::assertContains('blank', $cles, 'les autres thèmes suivent');
    }

    public function testLaGalerieDitQueLesImagesSontGenereesParIa(): void
    {
        $this->activerEditeur();

        $crawler = $this->client->request('GET', '/s/emails/new');
        $this->assertResponseIsSuccessful();

        $mentions = $crawler->filter('.theme-mention');
        Assert::assertCount(8, $mentions, 'une mention sur la vignette de chaque modèle Sendly, et seulement là');
        foreach ($mentions as $mention) {
            Assert::assertSame('Images générées par IA', trim($mention->textContent));
        }

        $phrases = $crawler->filter('.theme-credits');
        Assert::assertCount(8, $phrases, 'la phrase complète dans chaque aperçu agrandi');
        Assert::assertStringContainsString('personnes, objets et scènes fictifs', $phrases->first()->text());
    }

    public function testUnModeleSendlyNeSeSupprimePas(): void
    {
        $this->client->request('POST', '/s/themes/batchDelete?ids='.rawurlencode('["sendly-vitrine"]'));
        $this->assertResponseIsSuccessful();

        Assert::assertFileExists($this->getContainer()->getParameter('mautic.application_dir').'/themes/sendly-vitrine/config.json');
    }

    private function activerEditeur(): void
    {
        $plugin = new Plugin();
        $plugin->setName('GrapesJS Builder');
        $plugin->setBundle('GrapesJsBuilderBundle');
        $this->em->persist($plugin);

        $integration = new Integration();
        $integration->setPlugin($plugin);
        $integration->setIsPublished(true);
        $integration->setName('grapesjsbuilder');
        $this->em->persist($integration);
        $this->em->flush();
    }
}
