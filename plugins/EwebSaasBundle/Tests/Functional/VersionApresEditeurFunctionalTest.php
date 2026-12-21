<?php

declare(strict_types=1);

namespace MauticPlugin\EwebSaasBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;
use Mautic\PageBundle\Entity\Page;
use Symfony\Component\HttpFoundation\Request;

/**
 * Enregistrer depuis l'éditeur, puis depuis le formulaire.
 *
 * Le formulaire d'un e-mail ou d'une page porte un champ caché « version » : le serveur le compare à
 * la sienne pour qu'un enregistrement n'écrase pas celui d'un autre. Un enregistrement fait depuis
 * l'éditeur ne remplace pas le formulaire ; la réponse donne donc la version à jour, que la page
 * recopie dans ce champ (Assets/js/editeur-version.js). L'enregistrement suivant, fait depuis le
 * formulaire avec cette version, est accepté.
 */
final class VersionApresEditeurFunctionalTest extends MauticMysqlTestCase
{
    public function testUnEmailCreeDepuisLEditeurSEnregistreEnsuiteDepuisLeFormulaire(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails/new');
        $this->assertResponseIsSuccessful();

        $values                            = $crawler->filter('form[name=emailform]')->form()->getPhpValues();
        $values['emailform']['name']       = 'Version';
        $values['emailform']['subject']    = 'Version';
        $values['emailform']['template']   = 'blank';
        $values['emailform']['emailType']  = 'template';
        $values['emailform']['customHtml'] = '<p>Bonjour</p>';
        $values['emailform']['buttons']    = ['apply' => ''];

        $reponse = $this->enregistrerDepuisLEditeur('/s/emails/new', $values);
        $id      = $this->idEnregistre(Email::class, ['name' => 'Version']);
        self::assertSame(1, $reponse['version'] ?? null, 'la création depuis l\'éditeur donne la version de l\'e-mail');

        $values['emailform']['version'] = (string) $reponse['version'];
        $reponse                        = $this->enregistrerDepuisLEditeur('/s/emails/edit/'.$id, $values);
        self::assertNull($reponse['validationError'] ?? null);
        self::assertSame(2, $reponse['version'] ?? null, 'chaque enregistrement depuis l\'éditeur donne la nouvelle version');

        $values['emailform']['version'] = (string) $reponse['version'];
        $values['emailform']['buttons'] = ['save' => ''];
        $this->client->request(Request::METHOD_POST, '/s/emails/edit/'.$id, $values);
        self::assertLessThan(500, $this->client->getResponse()->getStatusCode());
        $this->assertVersion(Email::class, $id, 3);
    }

    public function testUnePageCreeeDepuisLEditeurSEnregistreEnsuiteDepuisLeFormulaire(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/pages/new');
        $this->assertResponseIsSuccessful();

        $values                       = $crawler->filter('form[name=page]')->form()->getPhpValues();
        $values['page']['title']      = 'Version';
        $values['page']['template']   = 'blank';
        $values['page']['customHtml'] = '<html><body><p>Bonjour</p></body></html>';
        $values['page']['buttons']    = ['apply' => ''];

        $reponse = $this->enregistrerDepuisLEditeur('/s/pages/new', $values);
        $id      = $this->idEnregistre(Page::class, ['title' => 'Version']);
        self::assertSame(1, $reponse['version'] ?? null, 'la création depuis l\'éditeur donne la version de la page');

        $values['page']['version'] = (string) $reponse['version'];
        $reponse                   = $this->enregistrerDepuisLEditeur('/s/pages/edit/'.$id, $values);
        self::assertNull($reponse['validationError'] ?? null);
        self::assertSame(2, $reponse['version'] ?? null, 'chaque enregistrement depuis l\'éditeur donne la nouvelle version');
        $this->assertVersion(Page::class, $id, 2);
    }

    /**
     * Comme l'éditeur : requête ajax, marquée « inBuilder ».
     *
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function enregistrerDepuisLEditeur(string $url, array $values): array
    {
        $values['inBuilder'] = '1';
        $this->client->request(Request::METHOD_POST, $url, $values, [], $this->createAjaxHeaders());

        $reponse = $this->client->getResponse();
        self::assertSame(200, $reponse->getStatusCode(), (string) $reponse->getContent());

        $donnees = json_decode((string) $reponse->getContent(), true);
        self::assertIsArray($donnees);

        return $donnees;
    }

    /**
     * @param class-string<Email|Page> $classe
     * @param array<string, string>    $critere
     */
    private function idEnregistre(string $classe, array $critere): int
    {
        $this->em->clear();
        $entite = $this->em->getRepository($classe)->findOneBy($critere);
        self::assertNotNull($entite);

        return (int) $entite->getId();
    }

    /**
     * @param class-string<Email|Page> $classe
     */
    private function assertVersion(string $classe, int $id, int $attendue): void
    {
        $this->em->clear();
        $entite = $this->em->find($classe, $id);
        self::assertNotNull($entite);
        self::assertSame($attendue, $entite->getVersion());
    }
}
