<?php

declare(strict_types=1);

namespace MauticPlugin\GrapesJsBuilderBundle\Helper;

/**
 * Remise en ordre du HTML que l'éditeur MJML envoie à l'enregistrement.
 *
 * L'éditeur compile le MJML dans le navigateur, avec deux effets qui partent chez les destinataires :
 * - les combinateurs « > » des feuilles de style sortent en « &gt; » (le MJML est relu comme du HTML) : la règle est
 *   invalide et l'affichage au téléphone perd ses marges ;
 * - le code est indenté, ce qui ajoute une dizaine de kilo-octets alors que Gmail coupe un e-mail au-delà de 102 Ko.
 *
 * Seul le HTML issu de MJML est touché : un e-mail écrit à la main ressort tel quel.
 */
final class CompiledHtmlHelper
{
    private const MJML_MARKER = 'mj-outlook-group-fix';

    public static function clean(?string $html): ?string
    {
        if (null === $html || !str_contains($html, self::MJML_MARKER)) {
            return $html;
        }

        $withStyles = preg_replace_callback(
            '~<style\b[^>]*>.*?</style>~is',
            static fn (array $match): string => str_replace('&gt;', '>', $match[0]),
            $html
        ) ?? $html;

        // Un retour à la ligne suffit là où il y avait une indentation ; un bloc <pre> garde la sienne.
        if (1 === preg_match('~<(pre|textarea)\b~i', $withStyles)) {
            return $withStyles;
        }

        // Le drapeau « u » est indispensable : sans lui, \R reconnaît l'octet 0x85 au milieu d'un caractère
        // (« ★ », « ✅ », « Å ») et le coupe. Un HTML qui n'est pas en UTF-8 valide ressort tel quel.
        return preg_replace('/[ \t]*\R\s*/u', "\n", $withStyles) ?? $withStyles;
    }
}
