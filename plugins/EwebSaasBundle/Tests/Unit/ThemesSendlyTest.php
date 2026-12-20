<?php

declare(strict_types=1);

namespace MauticPlugin\EwebSaasBundle\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Les huit modèles d'e-mails Sendly livrés comme thèmes. Les adresses de leurs
 * images sont figées dans chaque e-mail créé : ne jamais renommer ni retirer un
 * dossier ou un fichier déjà livré, les e-mails envoyés perdraient leurs images.
 */
final class ThemesSendlyTest extends TestCase
{
    private const THEMES = __DIR__.'/../../../../themes/';

    private const NOMS = [
        'sendly-grande-offre'     => 'Grande offre',
        'sendly-vitrine'          => 'Vitrine',
        'sendly-la-lettre'        => 'La lettre',
        'sendly-invitation'       => 'Invitation',
        'sendly-fidelite'         => 'Fidélité',
        'sendly-notes-de-version' => 'Notes de version',
        'sendly-note-officielle'  => 'Note officielle',
        'sendly-rapport-mensuel'  => 'Rapport mensuel',
    ];

    /** Seuls champs présents dans tout espace : les autres textes sont des exemples à remplacer. */
    private const CHAMPS = ['firstname', 'lastname', 'companyname'];

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function themes(): iterable
    {
        $rang = 0;
        foreach (self::NOMS as $dossier => $nom) {
            yield $nom => [$dossier, $nom, ++$rang];
        }
    }

    #[DataProvider('themes')]
    public function testLeThemeEstCompletEtRange(string $dossier, string $nom, int $rang): void
    {
        $racine = self::THEMES.$dossier;
        $config = json_decode((string) file_get_contents($racine.'/config.json'), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame($nom, $config['name']);
        self::assertSame(['grapesjsbuilder'], $config['builder']);
        self::assertSame(['email'], $config['features']);
        self::assertSame($rang, $config['order'], 'le rang décide de la place dans la galerie');
        self::assertStringContainsString('générées par IA', $config['credits'], 'l\'origine des images reste écrite dans le thème');
        self::assertSame('Images générées par IA', $config['mention'], 'la mention courte s\'affiche sur la vignette de la galerie');
        self::assertFileExists($racine.'/thumbnail.png');
        self::assertFileExists($racine.'/html/email.html.twig');
    }

    #[DataProvider('themes')]
    public function testChaqueImageExisteEtPasseParLeMoteur(string $dossier): void
    {
        $mjml = $this->mjml($dossier);

        preg_match_all("~getAssetUrl\\('themes/'\\~template\\~'/(assets/[^']+)', null, null, true\\)~", $mjml, $trouvees);
        self::assertNotEmpty($trouvees[1]);
        foreach (array_unique($trouvees[1]) as $image) {
            self::assertFileExists(self::THEMES.$dossier.'/'.$image);
            self::assertMatchesRegularExpression('/\.(jpe?g|png|gif)$/', $image, 'format refusé par des messageries');
        }
        self::assertDoesNotMatchRegularExpression('~src="(?!\{\{ getAssetUrl)~', $mjml, 'image hors du thème');
    }

    #[DataProvider('themes')]
    public function testLesContenusPersonnalisesExistentDansToutEspace(string $dossier): void
    {
        $mjml = $this->mjml($dossier);

        preg_match_all('/\{contactfield=([a-z0-9_]+)(\|[^}]*)?\}/', $mjml, $champs);
        foreach ($champs[1] as $champ) {
            self::assertContains($champ, self::CHAMPS);
        }
        self::assertStringNotContainsString('{ownerfield', $mjml, 'vide quand le contact n\'a pas de propriétaire');
        self::assertStringContainsString('{unsubscribe_url}', $mjml);
        self::assertStringContainsString('{webview_url}', $mjml);
        self::assertStringNotContainsString('href="#"', $mjml);
        self::assertDoesNotMatchRegularExpression('/[—–]/u', $mjml);
    }

    #[DataProvider('themes')]
    public function testLeCanevasNAfficheNiTitreNiMargeParDefaut(string $dossier): void
    {
        $mjml = $this->mjml($dossier);

        // L'éditeur écrit ces deux balises en clair au-dessus de l'e-mail.
        self::assertStringNotContainsString('<mj-title>', $mjml);
        self::assertStringNotContainsString('<mj-preview>', $mjml);
        // Et il ajoute ses marges d'office à côté d'un raccourci « padding ».
        self::assertDoesNotMatchRegularExpression('/<mj-(section|text|image|button|divider)\b[^>]* padding="/', $mjml);
    }

    private function mjml(string $dossier): string
    {
        return (string) file_get_contents(self::THEMES.$dossier.'/html/email.html.twig');
    }
}
