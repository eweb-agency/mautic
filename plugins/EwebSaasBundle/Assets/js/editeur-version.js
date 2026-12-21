/**
 * Version d'un e-mail ou d'une page, après un enregistrement fait depuis l'éditeur.
 *
 * Le formulaire porte un champ caché « version » que le serveur compare à la sienne, pour qu'un
 * enregistrement n'écrase pas celui de quelqu'un d'autre. Un enregistrement fait depuis l'éditeur
 * ne recharge pas le formulaire : sa réponse donne la version à jour (EmailController et
 * PageController, `version`), recopiée ici dans le champ. Sans cela, le champ garde l'ancienne
 * valeur (vide pour un e-mail ou une page qui vient d'être créé) et l'enregistrement suivant,
 * fait depuis le formulaire, est refusé.
 *
 * `submit:success` est déclenché sur le formulaire par Mautic.postForm à chaque réponse, avant la
 * suite du traitement : quand le formulaire est ensuite remplacé, le nouveau porte la même valeur.
 */
(function () {
  'use strict';

  mQuery(document).on(
    'submit:success',
    'form[name="emailform"], form[name="page"]',
    function (event, action, reponse) {
      if (!reponse || reponse.version === undefined || reponse.version === null) {
        return;
      }

      var version = parseInt(reponse.version, 10);
      if (!(version > 0)) {
        return;
      }

      var nom = this.getAttribute('name');
      mQuery(this).find('input[name="' + nom + '[version]"]').val(version);
    }
  );
})();
