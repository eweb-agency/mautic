<?php

declare(strict_types=1);

namespace MauticPlugin\EwebSaasBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Pages d'erreur « Relevé », par la vraie route : la page d'un utilisateur connecté porte le relevé
 * (code, page, heure) et le lien vers le tableau de bord ; la page publique reste neutre. Le
 * paramètre `prod` demande les gabarits de production (Error) au lieu des gabarits de débogage.
 */
final class PagesErreurFunctionalTest extends MauticMysqlTestCase
{
    public function testLaPageIntrouvableDUnUtilisateurConnectePorteLeReleve(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/zz-page-inexistante?prod=1');

        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('.se-erreur'));
        self::assertSame($this->trans('sendly.erreur.404.titre'), trim($crawler->filter('.se-titre')->text()));
        self::assertCount(1, $crawler->filter('.se-releve'));
        self::assertStringContainsString('/s/zz-page-inexistante', $crawler->filter('.se-releve')->text());
        self::assertCount(1, $crawler->filter('.se-actions a[href$="/s/dashboard"]'));
        $this->assertSansRobot();
    }

    public function testLaPageIntrouvablePubliqueResteNeutre(): void
    {
        $this->logoutUser();

        $crawler = $this->client->request(Request::METHOD_GET, '/zz-page-inexistante?prod=1');

        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('.se-erreur'));
        self::assertSame($this->trans('sendly.erreur.404.public.titre'), trim($crawler->filter('.se-titre')->text()));
        self::assertCount(0, $crawler->filter('.se-releve'), 'aucun relevé pour un visiteur');
        self::assertCount(0, $crawler->filter('.se-actions a'), 'aucun lien vers le tableau de bord pour un visiteur');
        $this->assertSansRobot();
    }

    public function testLaNavigationInterneRecoitLaMemePage(): void
    {
        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/zz-page-inexistante?prod=1');

        $reponse = $this->client->getResponse();
        self::assertSame(404, $reponse->getStatusCode());
        $contenu = (string) $reponse->getContent();
        self::assertStringContainsString('se-erreur', $contenu);
        self::assertStringContainsString('se-releve', $contenu);
        self::assertStringNotContainsString('mautibot', strtolower($contenu));
    }

    private function assertSansRobot(): void
    {
        $html = strtolower((string) $this->client->getResponse()->getContent());

        self::assertStringNotContainsString('mautibot', $html);
        self::assertStringNotContainsString('data:image/png;base64', $html);
    }

    private function trans(string $cle): string
    {
        $traducteur = static::getContainer()->get('translator');
        \assert($traducteur instanceof TranslatorInterface);

        return $traducteur->trans($cle);
    }
}
