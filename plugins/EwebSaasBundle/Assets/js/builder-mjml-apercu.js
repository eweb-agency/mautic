/**
 * Canevas MJML fidèle à l'e-mail envoyé : trois rendus que la bibliothèque de
 * l'éditeur manque (constatés le 15/12/2026 en ouvrant les thèmes « sendly-* »).
 *
 * 1. FOND INTÉRIEUR DES COLONNES. `inner-background-color` et
 *    `inner-border-radius` partent bien dans l'e-mail, mais la vue de la
 *    colonne efface le tableau intérieur qui les porte : textes blancs sur
 *    fond clair dans l'éditeur, cartes sans fond.
 * 2. PHOTO AVEC TEXTE (mj-hero à hauteur proportionnelle). MJML écrit trois
 *    cellules (réserve, contenu, réserve) et la vue range les textes dans la
 *    première, large de 0,01 % : une lettre par ligne.
 * 3. STYLES DE L'E-MAIL (mj-style). La vue garde la première feuille compilée,
 *    celle de base, au lieu de celle de l'e-mail : en aperçu téléphone, les
 *    tailles et marges prévues pour 480 px et moins n'étaient pas appliquées.
 *    Les règles du mode sombre restent hors du canevas : on y travaille en clair.
 *
 * Affichage du canevas SEULEMENT : ni le MJML enregistré ni l'e-mail compilé
 * ne changent. Fichier agrégé dans app.js, aucun rebuild Parcel.
 */
(function () {
  'use strict';

  if (!window.MauticGrapesJsPlugins) {
    window.MauticGrapesJsPlugins = [];
  }

  /** Retire les blocs `@media (prefers-color-scheme: dark) { … }` et la règle `:root`. */
  function sansModeSombre(css) {
    var sortie = css.replace(/:root\s*\{[^}]*\}/g, '');
    var debut = sortie.search(/@media[^{]*prefers-color-scheme\s*:\s*dark/);
    while (-1 !== debut) {
      var i = sortie.indexOf('{', debut);
      var ouvertes = 1;
      while (ouvertes > 0 && ++i < sortie.length) {
        if ('{' === sortie[i]) { ouvertes++; }
        if ('}' === sortie[i]) { ouvertes--; }
      }
      sortie = sortie.slice(0, debut) + sortie.slice(i + 1);
      debut = sortie.search(/@media[^{]*prefers-color-scheme\s*:\s*dark/);
    }
    return sortie;
  }

  /** Le texte d'un mj-style : porté par le bloc lui-même ou par ses nœuds de texte. */
  function stylesEnClair(bloc) {
    var css = bloc.get('content') || '';
    bloc.components().forEach(function (noeud) { css += noeud.get('content') || ''; });
    return sansModeSombre(css.replace(/&gt;/g, '>').replace(/&amp;/g, '&'));
  }

  window.MauticGrapesJsPlugins.push({
    name: 'sendly-mjml-apercu',
    context: ['email-mjml'],
    plugin: function (editor) {
      var types = editor.DomComponents;
      var colonne = types.getType('mj-column');
      var photo = types.getType('mj-hero');
      var feuille = types.getType('mj-style');

      if (colonne && colonne.view) {
        var rendreColonne = colonne.view.prototype.renderStyle;
        colonne.view.prototype.renderStyle = function () {
          rendreColonne.apply(this, arguments);
          var attributs = this.model.getAttributes();
          var interieur = this.getChildrenContainer();
          if (!interieur || !interieur.style) { return; }
          var fond = attributs['inner-background-color'];
          var bordure = attributs['inner-border'];
          if (!fond && !bordure) { return; }
          interieur.style.backgroundColor = fond || '';
          interieur.style.border = bordure || '';
          interieur.style.borderRadius = attributs['inner-border-radius'] || '';
          interieur.style.borderCollapse = 'separate';
          interieur.style.width = '100%';
        };
      }

      if (photo && photo.view) {
        photo.view.prototype.getChildrenSelector = function () {
          var mode = this.model.getAttributes().mode || 'fixed-height';
          return 'fluid-height' === mode ? 'table tr > td:nth-child(2)' : 'table tr td';
        };
      }

      if (feuille && feuille.view) {
        feuille.view.prototype.getTemplateFromMjml = function () {
          return stylesEnClair(this.model);
        };
      }
    },
  });
})();
