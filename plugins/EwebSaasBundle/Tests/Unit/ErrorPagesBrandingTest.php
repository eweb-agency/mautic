<?php

declare(strict_types=1);

namespace MauticPlugin\EwebSaasBundle\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Marque des pages d'erreur (relevé 02/11) : toute page d'erreur des
 * espaces, y compris la 404 publique vue par n'importe quel visiteur,
 * signait « Mautibot » et proposait « Signaler une anomalie » vers
 * mau.tc, le lien court de Mautic. Contrat verrouillé au niveau des
 * SOURCES, pour qu'une fusion de l'amont ne les réintroduise pas en
 * silence.
 */
final class ErrorPagesBrandingTest extends TestCase
{
    private const VUES = __DIR__.'/../../../../app/bundles/CoreBundle/Resources/views';

    /** Production (Error) et mode débogage (Exception). */
    private const GABARITS = ['Error/base.html.twig', 'Exception/base.html.twig'];

    public function testLesPagesDErreurAffichentToujoursLeCodeDErreur(): void
    {
        foreach (self::GABARITS as $gabarit) {
            // Garde-fou : un fichier absent rendrait les autres tests vides de sens.
            self::assertStringContainsString('{{ status_code }}', $this->lire($gabarit), $gabarit);
        }
    }

    public function testLesPagesDErreurNeSignentPasMautibot(): void
    {
        foreach (self::GABARITS as $gabarit) {
            self::assertStringNotContainsString('>Mautibot<', $this->lire($gabarit), $gabarit);
        }
    }

    public function testLesPagesDErreurNeRenvoientPasVersMautic(): void
    {
        foreach (self::GABARITS as $gabarit) {
            $twig = $this->lire($gabarit);

            self::assertStringNotContainsString('mau.tc', $twig, $gabarit);
            self::assertStringNotContainsString('mautic.core.report_issue', $twig, $gabarit);
        }
    }

    /**
     * Direction « Relevé » : plus de robot (la mascotte de l'éditeur) sur les pages d'erreur de
     * production, et chaque code a ses textes, pour l'espace et pour la page publique.
     */
    public function testLesPagesDErreurDeProductionNAffichentPlusLeRobot(): void
    {
        foreach (['Error/base.html.twig', 'Error/403.html.twig', 'Error/404.html.twig', 'Error/500.html.twig'] as $gabarit) {
            self::assertStringNotContainsString('mautibotGetImage', $this->lire($gabarit), $gabarit);
        }
    }

    public function testChaqueCodeASesTextesEnFrancaisEtEnAnglais(): void
    {
        foreach (['fr', 'en_US'] as $langue) {
            $textes = parse_ini_file(__DIR__.'/../../Translations/'.$langue.'/messages.ini');
            self::assertIsArray($textes, $langue);

            foreach (['403', '404', '500', 'generique'] as $code) {
                foreach (['titre', 'texte', 'public.titre', 'public.texte'] as $partie) {
                    $cle = 'sendly.erreur.'.$code.'.'.$partie;
                    self::assertNotEmpty($textes[$cle] ?? '', $langue.' : '.$cle);
                }
            }

            foreach (['403', '404', '500'] as $code) {
                self::assertStringContainsString("'sendly.erreur.".$code."'", $this->lire('Error/'.$code.'.html.twig'));
            }
        }
    }

    private function lire(string $gabarit): string
    {
        $chemin = self::VUES.'/'.$gabarit;
        self::assertFileExists($chemin);

        return (string) file_get_contents($chemin);
    }
}
