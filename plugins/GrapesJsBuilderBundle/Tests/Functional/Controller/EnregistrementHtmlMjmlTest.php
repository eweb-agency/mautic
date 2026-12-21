<?php

declare(strict_types=1);

namespace MauticPlugin\GrapesJsBuilderBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;
use Mautic\PluginBundle\Entity\Integration;
use Mautic\PluginBundle\Entity\Plugin;

/**
 * Enregistrer un nouvel e-mail tel que l'éditeur l'envoie à sa fermeture : HTML compilé depuis MJML, indenté,
 * avec des symboles et des lettres accentuées. L'e-mail s'enregistre et garde chaque caractère entier.
 */
final class EnregistrementHtmlMjmlTest extends MauticMysqlTestCase
{
    public function testUnEmailMjmlAvecSymbolesSEnregistreSansPerte(): void
    {
        $this->activerEditeur();

        $crawler = $this->client->request('GET', '/s/emails/new');
        $this->assertResponseIsSuccessful();

        $values = $crawler->filter('form[name=emailform]')->form()->getPhpValues();

        $html = "<!doctype html>\n<html>\n  <head>\n    <style type=\"text/css\">\n      .mj-outlook-group-fix { width:100% !important; }\n    </style>\n  </head>\n  <body>\n    <div class=\"mj-outlook-group-fix\">\n      <p>★ Avis clients ✅ Ångström\u{00A0}: ąх</p>\n    </div>\n  </body>\n</html>";

        $values['emailform']['name']       = 'Symboles';
        $values['emailform']['subject']    = 'Symboles';
        $values['emailform']['template']   = 'blank';
        $values['emailform']['emailType']  = 'template';
        $values['emailform']['customHtml'] = $html;
        $values['emailform']['buttons']    = ['apply' => ''];
        $values['grapesjsbuilder']         = ['customMjml' => '<mjml><mj-body><mj-section><mj-column><mj-text>★ Avis clients ✅ Ångström</mj-text></mj-column></mj-section></mj-body></mjml>'];

        $this->client->request('POST', '/s/emails/new', $values);
        $this->assertLessThan(500, $this->client->getResponse()->getStatusCode(), 'l\'enregistrement ne doit pas échouer');

        $this->em->clear();
        $email = $this->em->getRepository(Email::class)->findOneBy(['name' => 'Symboles']);

        $this->assertInstanceOf(Email::class, $email);
        $this->assertStringContainsString("<p>★ Avis clients ✅ Ångström\u{00A0}: ąх</p>", (string) $email->getCustomHtml());
        $this->assertStringNotContainsString("\n    ", (string) $email->getCustomHtml(), 'l\'indentation est retirée');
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
