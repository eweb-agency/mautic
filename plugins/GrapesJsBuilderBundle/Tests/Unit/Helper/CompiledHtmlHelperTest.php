<?php

declare(strict_types=1);

namespace MauticPlugin\GrapesJsBuilderBundle\Tests\Unit\Helper;

use MauticPlugin\GrapesJsBuilderBundle\Helper\CompiledHtmlHelper;
use PHPUnit\Framework\TestCase;

final class CompiledHtmlHelperTest extends TestCase
{
    /** Marque laissée par le compilateur MJML dans chaque e-mail. */
    private const MJML = '<style type="text/css">.mj-outlook-group-fix { width:100% !important; }</style>';

    public function testLesCombinateursRedeviennentValidesDansLesStylesSeulement(): void
    {
        $html = self::MJML.'<style>.px &gt; table &gt; tbody { padding: 0 }</style><p>3 &gt; 2</p>';

        $clean = CompiledHtmlHelper::clean($html);

        self::assertStringContainsString('.px > table > tbody { padding: 0 }', (string) $clean);
        self::assertStringContainsString('<p>3 &gt; 2</p>', (string) $clean);
    }

    public function testLIndentationDisparaitEtLesMotsRestentSepares(): void
    {
        $html = self::MJML."\n    <table>\r\n\t\t<tr>\n\n        <td>un mot\n            et un autre</td></tr>\n    </table>";

        self::assertSame(self::MJML."\n<table>\n<tr>\n<td>un mot\net un autre</td></tr>\n</table>", CompiledHtmlHelper::clean($html));
    }

    public function testUnTextePreformateGardeSonIndentation(): void
    {
        $html = self::MJML."<style>.a &gt; b {}</style><pre>  a\n    b</pre>";

        self::assertSame(self::MJML."<style>.a > b {}</style><pre>  a\n    b</pre>", CompiledHtmlHelper::clean($html));
    }

    public function testUnEmailEcritALaMainRessortTelQuel(): void
    {
        $html = "<style>.a &gt; b {}</style>\n    <p>Bonjour</p>";

        self::assertSame($html, CompiledHtmlHelper::clean($html));
        self::assertSame('', CompiledHtmlHelper::clean(''));
        self::assertNull(CompiledHtmlHelper::clean(null));
    }

    public function testLesCaracteresHorsAsciiRestentEntiers(): void
    {
        // Chacun de ces caractères contient l'octet 0x85, qu'une expression sans drapeau « u » prend pour un saut de ligne.
        $html = self::MJML."\n    <p>★ Avis ✅ Ångström\u{00A0}: ąх</p>\n      <p>\u{00A0}Fin</p>";

        $clean = CompiledHtmlHelper::clean($html);

        self::assertTrue(mb_check_encoding((string) $clean, 'UTF-8'));
        self::assertSame(self::MJML."\n<p>★ Avis ✅ Ångström\u{00A0}: ąх</p>\n<p>\u{00A0}Fin</p>", $clean);
    }

    public function testUnHtmlQuiNEstPasEnUtf8RessortTelQuel(): void
    {
        $html = self::MJML."\n    <p>caf\xE9</p>";

        self::assertSame($html, CompiledHtmlHelper::clean($html));
    }

    public function testNettoyerDeuxFoisNeChangeRien(): void
    {
        $html = self::MJML."<style>.px &gt; td {}</style>\n    <p>Bonjour</p>\n";
        $once = CompiledHtmlHelper::clean($html);

        self::assertSame($once, CompiledHtmlHelper::clean($once));
    }
}
