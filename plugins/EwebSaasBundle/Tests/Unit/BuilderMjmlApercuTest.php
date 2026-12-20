<?php

declare(strict_types=1);

namespace MauticPlugin\EwebSaasBundle\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Le canevas MJML doit montrer l'e-mail envoyé. Contrat gravé au niveau des
 * SOURCES : chaque assertion correspond à un écart CONSTATÉ le 15/12 en
 * ouvrant les huit thèmes « sendly-* » dans l'éditeur livré.
 */
final class BuilderMjmlApercuTest extends TestCase
{
    private const APERCU = __DIR__.'/../../Assets/js/builder-mjml-apercu.js';

    public function testNeConcerneQueLesEmailsMjml(): void
    {
        $js = (string) file_get_contents(self::APERCU);

        self::assertStringContainsString("context: ['email-mjml']", $js);
        // Affichage seulement : le modèle n'est jamais écrit d'ici.
        self::assertStringNotContainsString('.set(', $js);
        self::assertStringNotContainsString('addAttributes', $js);
        self::assertStringNotContainsString('addStyle', $js);
    }

    public function testLeFondInterieurDesColonnesEstDessine(): void
    {
        // La vue efface le style du tableau qui porte le fond : textes blancs
        // sur fond clair dans l'éditeur, alors que l'e-mail est juste.
        $js = (string) file_get_contents(self::APERCU);

        self::assertStringContainsString("attributs['inner-background-color']", $js);
        self::assertStringContainsString("attributs['inner-border-radius']", $js);
    }

    public function testLeTexteDUnePhotoVaDansLaCelluleDeContenu(): void
    {
        // En hauteur proportionnelle, MJML écrit trois cellules : la première
        // ne fait que 0,01 % de large, le texte y tombait lettre par lettre.
        $js = (string) file_get_contents(self::APERCU);

        self::assertStringContainsString("'fluid-height' === mode ? 'table tr > td:nth-child(2)' : 'table tr td'", $js);
    }

    public function testLesStylesDeLEmailSontLusSansLeModeSombre(): void
    {
        $js = (string) file_get_contents(self::APERCU);

        self::assertStringContainsString("types.getType('mj-style')", $js);
        self::assertStringContainsString("replace(/&gt;/g, '>')", $js);
        self::assertStringContainsString('prefers-color-scheme', $js);
    }
}
