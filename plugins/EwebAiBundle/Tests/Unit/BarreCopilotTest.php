<?php

declare(strict_types=1);

namespace MauticPlugin\EwebAiBundle\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * La barre Copilot ancrée en bas du canevas de l'éditeur (27/11/2026).
 *
 * Retour du propriétaire : la tuile « Sendly Copilot » est trop enfouie
 * parmi les composants. La barre devient l'entrée principale : elle se pose
 * au chargement de l'éditeur, dit où la section arrivera, génère sur place
 * avec le contexte de la page, et mène à l'offre sans le droit Copilot.
 *
 * Le test EXÉCUTE ai-page-builder.js dans Node, sur un petit DOM factice
 * (la barre est construite élément par élément pour cela), puis tape,
 * clique et répond à la place du serveur.
 */
final class BarreCopilotTest extends TestCase
{
    private const HARNAIS = <<<'JS'
        const fs = require('fs');
        const vm = require('vm');
        const [fichier, brut] = process.argv.slice(-2);
        const sc = JSON.parse(brut);

        // ── Un DOM factice, juste ce qu'il faut ─────────────────────────────
        function Doc(nom) { this.nom = nom; this.activeElement = null; this.head = new El(this, 'head'); this.body = new El(this, 'body'); this.documentElement = { lang: 'fr' }; }
        Doc.prototype.createElement = function (tag) { return new El(this, tag); };
        Doc.prototype.getElementById = function (id) { return trouver(this.head, function (e) { return e.attrs.id === id; }) || trouver(this.body, function (e) { return e.attrs.id === id; }); };
        function El(doc, tag) {
          this.ownerDocument = doc; this.tagName = tag; this.attrs = {}; this.children = []; this.ecoutes = {}; this.style = {};
          this.textContent = ''; this.innerHTML = ''; this.value = ''; this.disabled = false; this.nodeType = 1; this.parentNode = null;
          var soi = this;
          this.classList = {
            add: function (c) { soi.classes().indexOf(c) < 0 && soi.setAttribute('class', (soi.classes().concat([c])).join(' ')); },
            remove: function (c) { soi.setAttribute('class', soi.classes().filter(function (x) { return x !== c; }).join(' ')); },
            toggle: function (c, oui) { (undefined === oui ? soi.classes().indexOf(c) < 0 : oui) ? this.add(c) : this.remove(c); },
            contains: function (c) { return soi.classes().indexOf(c) >= 0; },
          };
        }
        El.prototype.classes = function () { return String(this.attrs['class'] || '').split(/\s+/).filter(Boolean); };
        El.prototype.setAttribute = function (k, v) { this.attrs[k] = String(v); };
        El.prototype.getAttribute = function (k) { return undefined === this.attrs[k] ? null : this.attrs[k]; };
        El.prototype.appendChild = function (e) { e.parentNode = this; this.children.push(e); return e; };
        El.prototype.addEventListener = function (t, f) { (this.ecoutes[t] = this.ecoutes[t] || []).push(f); };
        El.prototype.declencher = function (t, ev) { ev = ev || {}; ev.target = ev.target || this; ev.preventDefault = function () {}; ev.stopPropagation = function () {}; (this.ecoutes[t] || []).forEach(function (f) { f(ev); }); };
        El.prototype.focus = function () { this.ownerDocument.activeElement = this; this.declencher('focus'); };
        El.prototype.blur = function () { if (this.ownerDocument.activeElement === this) { this.ownerDocument.activeElement = null; } this.declencher('blur'); };
        El.prototype.scrollIntoView = function () {};
        El.prototype.contains = function (e) { for (var c = e; c; c = c.parentNode) { if (c === this) { return true; } } return false; };
        El.prototype.scrollTo = function (o) { this.defilements = (this.defilements || []).concat([o.left]); this.scrollLeft = o.left; this.declencher('scroll'); };
        El.prototype.remove = function () {};
        El.prototype.closest = function () { return null; };
        Object.defineProperty(El.prototype, 'lastChild', { get: function () { return this.children[this.children.length - 1] || new El(this.ownerDocument, 'span'); } });
        Object.defineProperty(El.prototype, 'firstElementChild', { get: function () { return this.children[0] || null; } });
        El.prototype.querySelector = function (sel) {
          var m = sel.match(/^\.([\w-]+)$/);
          var t = m && trouver(this, function (e) { return e.classes().indexOf(m[1]) >= 0; });
          // Ce que l'innerHTML aurait créé : un élément muet, pour ne pas casser.
          return t || new El(this.ownerDocument, 'span');
        };
        El.prototype.querySelectorAll = function () { return []; };
        function trouver(racine, test) {
          for (var i = 0; i < racine.children.length; i++) { var e = racine.children[i]; if (test(e)) { return e; } var r = trouver(e, test); if (r) { return r; } }
          return null;
        }

        const document = new Doc('page');
        const gestesPage = {};
        document.addEventListener = function (t, f) { (gestesPage[t] = gestesPage[t] || []).push(f); };
        document.defaultView = { addEventListener: function () {} };
        const toile = new Doc('toile');
        toile.querySelector = function (s) {
          if ('[data-sx-accent]' === s && sc.jetons) { return { getAttribute: function (k) { return { 'data-sx-accent': '#B4532A', 'data-sx-display': 'Georgia, serif' }[k] || null; } }; }
          return null;
        };
        toile.body.querySelectorAll = function () { return []; };
        toile.addEventListener = function () {};
        const fenetreToile = { getComputedStyle: function (el) { return { backgroundColor: el.getAttribute('data-fond') || 'rgba(0, 0, 0, 0)' }; } };
        const cadre = { contentDocument: toile, contentWindow: fenetreToile };
        document.querySelector = function (s) {
          if ('textarea.builder-mjml' === s) { return /^mjml/.test(sc.email || '') ? { value: '<mjml></mjml>' } : null; }
          return '.builder-panel .gjs-frame' === s ? cadre : null;
        };

        // ── L'éditeur factice : un wrapper et des composants ────────────────
        function Comp(html, parent) {
          var soi = this;
          this.html = html; this._parent = parent; this._enfants = [];
          var el = new El(toile, 'div');
          var m = String(html).match(/data-sendly-(invite|barre)="1"/);
          if (m) { el.setAttribute('data-sendly-' + m[1], '1'); }
          if (/data-fond/.test(html)) { el.setAttribute('data-fond', 'rgb(247, 243, 236)'); }
          this.view = { el: el };
        }
        Comp.prototype.parent = function () { return this._parent; };
        Comp.prototype.index = function () { return this._parent ? this._parent._enfants.indexOf(this) : 0; };
        Comp.prototype.set = function () {};
        Comp.prototype.get = function () { return ''; };
        Comp.prototype.toHTML = function () {
          var dedans = this._enfants.map(function (c) { return c.toHTML(); }).join('');
          var m = String(this.html).match(/^<([\w-]+)[^>]*>$/);
          return m ? this.html + dedans + '</' + m[1] + '>' : this.html;
        };
        Comp.prototype.findType = function (t) { return 'mj-section' === t ? this._enfants.filter(function (c) { return /^<mj-section/.test(c.html); }) : []; };
        Comp.prototype.remove = function () { var p = this._parent; if (p) { p._enfants.splice(p._enfants.indexOf(this), 1); } };
        Comp.prototype.components = function () { var l = this._enfants; return { length: l.length, at: function (i) { return l[i]; }, map: function (f) { return l.map(f); } }; };
        Comp.prototype.append = function (html, opts) { var c = new Comp(html, this); var at = opts && undefined !== opts.at ? opts.at : this._enfants.length; this._enfants.splice(at, 0, c); return [c]; };
        const wrapper = new Comp('wrapper', null);
        let titreDansS1 = null;
        let colonneVierge = null;
        if ('mjml-vierge' === sc.email) {
          // Le gabarit vierge « Hello World » : UNE rangée, une colonne, le
          // contenu puis le pied de page et ses espaces dans la même colonne.
          const sec = wrapper.append('<mj-section background-color="#ffffff" id="ix1">')[0];
          colonneVierge = sec.append('<mj-column width="550px">')[0];
          ['<mj-text font-size="28px">Hello World!</mj-text>', '<mj-spacer></mj-spacer>', '<mj-text>{unsubscribe_text} | {webview_text}</mj-text>', '<mj-spacer></mj-spacer>'].forEach(function (h) { colonneVierge.append(h); });
        } else if (sc.email) {
          // Un e-mail : du contenu, le pied de page (désinscription, version
          // en ligne), puis une rangée vide comme en laissent les thèmes.
          const balise = 'mjml' === sc.email ? 'mj-section' : 'table';
          wrapper.append('<' + balise + '>Accueil</' + balise + '>');
          wrapper.append('<' + balise + '>{unsubscribe_text} | {webview_text}</' + balise + '>');
          wrapper.append('<' + balise + '></' + balise + '>');
        } else {
          wrapper.append('<section>Accueil</section>');
          const s1 = wrapper.append('<section data-fond>Avantages</section>')[0];
          titreDansS1 = s1.append('<h2>Titre</h2>')[0];
        }

        const conteneur = new El(document, 'div');
        const ecoutes = {};
        const editor = {
          on: function (evs, f) { evs.split(' ').forEach(function (e) { (ecoutes[e] = ecoutes[e] || []).push(f); }); },
          Commands: { add: function () {} },
          getSelected: function () { return sc.selection ? titreDansS1 : null; },
          getWrapper: function () { return wrapper; },
          getHtml: function () { return ''; },
          Canvas: { getElement: function () { return conteneur; } },
          DomComponents: { clear: function () {} },
        };

        // ── Le serveur factice ──────────────────────────────────────────────
        const appels = [];
        const mQuery = function (x) {
          if ('function' === typeof x) { return; }
          if ('form[name="page"]' === x) { return { length: sc.email ? 0 : 1 }; }
          if ('#page_title' === x) { return { val: function () { return 'Atelier Terre'; }, length: 1 }; }
          return { length: 0, val: function () { return ''; } };
        };
        mQuery.ajax = function (o) {
          var appel = { corps: JSON.parse(o.data) };
          appels.push(appel);
          var d = { done: function (f) { appel.ok = f; return d; }, fail: function (f) { appel.ko = f; return d; } };
          return d;
        };
        const offres = [];
        const window = {
          MauticGrapesJsPlugins: [],
          SendlyAiConfig: sc.offre ? { teaser: true } : { enabled: true, endpoint: '/s/ai/generate' },
          SendlyAiUpsell: { ouvrir: function (c) { offres.push(c); } },
        };
        const sessionStorage = { getItem: function () { return null; }, removeItem: function () {} };
        vm.runInNewContext(fs.readFileSync(fichier, 'utf8'), { window: window, document: document, mQuery: mQuery, console: console, setTimeout: setTimeout, sessionStorage: sessionStorage, Promise: Promise, JSON: JSON });

        window.MauticGrapesJsPlugins.filter(function (g) { return 'sendly-ai-page' === g.name; })[0].plugin(editor);
        (ecoutes.load || []).forEach(function (f) { f(); });

        const dock = conteneur.children[0];
        const r = { dock: !!dock && dock.classList.contains('sendly-dock'), style: !!document.getElementById('sendly-dock-css') };
        const champ = dock.querySelector('.sendly-dock-champ');
        r.indication = champ.getAttribute('placeholder');
        const sections = function () { return wrapper._enfants.map(function (c) { return c.view.el.getAttribute('data-sendly-invite') ? 'invite' : (c.view.el.getAttribute('data-sendly-barre') ? 'barre' : c.html); }); };

        (async function () {
          if (sc.carrousel) {
            var liste = trouver(dock, function (e) { return e.classes().indexOf('sendly-dock-idees') >= 0; });
            var rangee = liste.parentNode;
            liste.clientWidth = 300; liste.scrollWidth = 900; liste.scrollLeft = 0;
          }
          champ.focus();
          r.ouvert = dock.classList.contains('ouvert');
          r.eclat = dock.querySelector('.sendly-dock-eclat').innerHTML;
          if (sc.carrousel) {
            var fleche = trouver(dock, function (e) { return e.classes().indexOf('sendly-dock-suite') >= 0; });
            r.carrousel = { rangee: rangee.classes().indexOf('sendly-dock-rangee') >= 0, avecSuite: !rangee.classList.contains('sans-suite'), debut: rangee.classList.contains('debut') };
            fleche.declencher('click'); fleche.declencher('click'); fleche.declencher('click');
            r.carrousel.positions = liste.defilements;
            r.carrousel.fin = rangee.classList.contains('fin');
            r.carrousel.libelleFin = fleche.getAttribute('aria-label');
            fleche.declencher('click');
            r.carrousel.retour = liste.defilements[liste.defilements.length - 1];
            // Un clic DANS la barre ne la replie pas ; un clic ailleurs, si.
            (gestesPage.pointerdown || []).forEach(function (f) { f({ target: fleche }); });
            r.carrousel.ouvertApresClicDedans = dock.classList.contains('ouvert');
            (gestesPage.pointerdown || []).forEach(function (f) { f({ target: new El(document, 'div') }); });
            r.carrousel.ouvertApresClicDehors = dock.classList.contains('ouvert');
            process.stdout.write(JSON.stringify(r));
            return;
          }
          r.lieu = dock.querySelector('.sendly-dock-lieu-txt').textContent;
          if (sc.idee) {
            var idees = []; (function tous(e) { e.children.forEach(function (x) { if (x.classes().indexOf('sendly-dock-idee') >= 0) { idees.push(x); } tous(x); }); })(dock);
            r.idees = idees.length;
            idees[0].declencher('click');
          } else {
            champ.value = 'Une section de témoignages';
            champ.declencher('keydown', { key: 'Enter' });
          }
          r.appels = appels.length;
          r.offres = offres;
          if (appels.length) {
            r.corps = appels[0].corps;
            r.contexte = appels[0].corps.context ? JSON.parse(appels[0].corps.context) : null;
            r.pendant = { sections: sections(), enCours: dock.classList.contains('en-cours'), desactive: champ.disabled };
            if (colonneVierge) { r.pendant.colonne = colonneVierge._enfants.map(function (c) { return c.html; }); }
            if (sc.echec) { appels[0].ko({ status: 500 }); } else { appels[0].ok({ text: '<section class="sab12-section">Témoignages</section>' }); }
            await new Promise(function (ok) { setTimeout(ok, 20); });
            r.apres = { sections: sections(), enCours: dock.classList.contains('en-cours'), valeur: champ.value, erreur: dock.querySelector('.sendly-dock-erreur').textContent };
            var compBarre = wrapper._enfants.filter(function (c) { return c.view.el.getAttribute('data-sendly-barre'); })[0];
            var elBarre = compBarre ? trouver(compBarre.view.el, function (e) { return 'sendly-ia-barre' === e.className || e.classes().indexOf('sendly-ia-barre') >= 0; }) : null;
            r.apres.barre = elBarre ? elBarre.innerHTML : null;
            r.apres.stylesToile = toile.head.children.map(function (e) { return e.textContent || e.innerHTML || ''; }).join('');
          }
          process.stdout.write(JSON.stringify(r));
        })().catch(function (e) { console.error(e); process.exit(1); });
        JS;

    /**
     * @param array<string, mixed> $scenario
     *
     * @return array<string, mixed>
     */
    private function executer(array $scenario): array
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ('' === $node) {
            if ('true' === getenv('GITHUB_ACTIONS')) {
                self::fail('Node est introuvable dans le job PHPUnit : ce test doit tourner en CI.');
            }
            self::markTestSkipped('Node absent sur ce poste.');
        }

        $proc = proc_open(
            [$node, '-e', self::HARNAIS, '--', __DIR__.'/../../Assets/js/ai-page-builder.js', json_encode($scenario, JSON_THROW_ON_ERROR)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($proc);
        $sortie = (string) stream_get_contents($pipes[1]);
        $erreur = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), 'le harnais Node a échoué : '.$erreur);

        $r = json_decode($sortie, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($r);

        return $r;
    }

    public function testLaBarreSePoseAuChargementEtDitOuLaSectionArrivera(): void
    {
        $r = $this->executer(['selection' => false]);

        self::assertTrue($r['dock'], 'la barre est posée dans le canevas');
        self::assertTrue($r['style']);
        self::assertSame('Décrivez une section à ajouter…', $r['indication']);
        self::assertTrue($r['ouvert'], 'au focus, la barre déplie ses idées');
        self::assertSame('À la fin de la page', $r['lieu']);
    }

    public function testLaSectionArriveApresLaSectionSelectionneeAvecLeContexteDeLaPage(): void
    {
        $r = $this->executer(['selection' => true, 'jetons' => true]);

        self::assertSame('Après la section sélectionnée', $r['lieu']);
        self::assertSame(1, $r['appels']);
        self::assertSame('generate', $r['corps']['mode']);
        self::assertSame('page', $r['corps']['surface']);
        self::assertSame('Une section de témoignages', $r['corps']['instruction']);
        self::assertSame('French', $r['corps']['uiLang']);
        // Le contexte : les jetons de la page, le fond de la section du dessus, le nom de la page.
        self::assertSame('#B4532A', $r['contexte']['tokens']['accent']);
        self::assertSame('#F7F3EC', $r['contexte']['previous']);
        self::assertSame('Atelier Terre', $r['contexte']['title']);
        // Pendant la génération : la place est réservée APRÈS la section qui
        // contient la sélection (pas dans son titre), la barre attend.
        self::assertSame(['<section>Accueil</section>', '<section data-fond>Avantages</section>', 'invite'], $r['pendant']['sections']);
        self::assertTrue($r['pendant']['enCours']);
        self::assertTrue($r['pendant']['desactive']);
        // Après : la section est là, coiffée de sa barre Garder / Annuler, la barre Copilot est libre.
        self::assertSame(['<section>Accueil</section>', '<section data-fond>Avantages</section>', 'barre', '<section class="sab12-section">Témoignages</section>'], $r['apres']['sections']);
        self::assertFalse($r['apres']['enCours']);
        self::assertSame('', $r['apres']['valeur']);
        self::assertSame('', $r['apres']['erreur']);
    }

    public function testLesIdeesDefilentEnCarrouselSurUneRangee(): void
    {
        $r = $this->executer(['selection' => false, 'carrousel' => true]);

        self::assertTrue($r['carrousel']['rangee']);
        self::assertTrue($r['carrousel']['avecSuite'], 'les idées débordent : la flèche est là');
        self::assertTrue($r['carrousel']['debut']);
        // La flèche avance de 70 % de la vue, puis s'arrête au bout…
        self::assertSame([210, 420, 630], $r['carrousel']['positions']);
        self::assertTrue($r['carrousel']['fin']);
        self::assertSame('Revenir aux premières idées', $r['carrousel']['libelleFin']);
        // … et, au bout, revient au début.
        self::assertSame(0, $r['carrousel']['retour']);
        self::assertTrue($r['carrousel']['ouvertApresClicDedans']);
        self::assertFalse($r['carrousel']['ouvertApresClicDehors']);
    }

    public function testLaBarrePorteLEclatOfficielDuCopilot(): void
    {
        $r         = $this->executer(['selection' => false, 'carrousel' => true]);
        $assistant = (string) file_get_contents(__DIR__.'/../../Assets/js/ai-assistant.js');
        self::assertSame(1, preg_match("/var ECLAT = '([^']+)';/", $assistant, $m));

        // La grande ET la petite étoile du bouton rond, pas l'ancienne étincelle seule.
        self::assertStringContainsString($m[1], $r['eclat']);
        self::assertStringContainsString('M19.0001 2C19.1872', $r['eclat']);
        self::assertStringContainsString('sendly-dock-vivant', $r['eclat']);
        $tuile = (string) file_get_contents(__DIR__.'/../../../EwebSaasBundle/Assets/js/builder-composants.js');
        self::assertStringContainsString($m[1], $tuile, 'la tuile porte le même éclat');
    }

    public function testUneIdeeLanceLaGeneration(): void
    {
        $r = $this->executer(['selection' => false, 'idee' => true]);

        self::assertSame(6, $r['idees']);
        self::assertSame(1, $r['appels']);
        self::assertStringContainsString('titre fort', $r['corps']['instruction']);
    }

    public function testUnEchecLeDitEtGardeLaConsigne(): void
    {
        $r = $this->executer(['selection' => false, 'echec' => true]);

        self::assertFalse($r['apres']['enCours']);
        self::assertSame('Une section de témoignages', $r['apres']['valeur']);
        self::assertSame('La génération a échoué. Réessayez dans un instant.', $r['apres']['erreur']);
    }

    public function testSansLeDroitLaBarreMeneALOffre(): void
    {
        $r = $this->executer(['selection' => false, 'offre' => true]);

        self::assertSame(0, $r['appels'], 'aucune génération sans le droit');
        self::assertContains('page', $r['offres']);
        self::assertFalse($r['ouvert']);
    }

    /**
     * Recette du 30/11 : sans sélection, un bloc généré dans un e-mail se
     * posait SOUS le lien de désinscription. Il arrive avant le pied de page,
     * en enjambant la rangée vide du bas.
     *
     * @return iterable<string, array{string}>
     */
    public static function formatsEmail(): iterable
    {
        yield 'e-mail HTML' => ['html'];
        yield 'e-mail MJML' => ['mjml'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('formatsEmail')]
    public function testDansUnEMailLeBlocArriveAvantLePiedDePage(string $format): void
    {
        $r      = $this->executer(['selection' => false, 'email' => $format]);
        $balise = 'mjml' === $format ? 'mj-section' : 'table';

        self::assertSame('Avant le pied de page', $r['lieu']);
        self::assertSame(1, $r['appels']);
        self::assertSame('email-section', $r['corps']['surface']);
        self::assertSame(
            ['<'.$balise.'>Accueil</'.$balise.'>', 'invite', '<'.$balise.'>{unsubscribe_text} | {webview_text}</'.$balise.'>', '<'.$balise.'></'.$balise.'>'],
            $r['pendant']['sections']
        );
    }

    /**
     * Le gabarit vierge d'un nouvel e-mail (« Hello World ») met contenu et
     * pied de page dans la MÊME rangée (vu en direct le 30/11 après #132 :
     * la barre disait encore « À la fin de l'e-mail »). Au moment de
     * générer, le pied de page est détaché dans sa propre rangée, aux mêmes
     * réglages, et le bloc se pose entre les deux.
     */
    public function testDansLeGabaritViergeLePiedDePageEstDetache(): void
    {
        $r = $this->executer(['selection' => false, 'email' => 'mjml-vierge']);

        self::assertSame('Avant le pied de page', $r['lieu']);
        self::assertSame(1, $r['appels']);
        self::assertSame(
            [
                '<mj-section background-color="#ffffff" id="ix1">',
                'invite',
                '<mj-section background-color="#ffffff"><mj-column width="550px"><mj-text>{unsubscribe_text} | {webview_text}</mj-text><mj-spacer></mj-spacer></mj-column></mj-section>',
            ],
            $r['pendant']['sections'],
            'le pied de page passe dans sa propre rangée, sans reprendre l’identifiant'
        );
        self::assertSame(['<mj-text font-size="28px">Hello World!</mj-text>', '<mj-spacer></mj-spacer>'], $r['pendant']['colonne'], 'le contenu reste en place');
    }

    /**
     * Recette du 30/11 : en aperçu téléphone, la barre Régénérer / Ajuster /
     * Annuler / Garder passait sur deux lignes. Elle reste sur une seule :
     * Régénérer et Ajuster en icône seule, leur nom toujours donné.
     */
    public function testLaBarreDeLaSectionTientSurUneLigneAuTelephone(): void
    {
        $r = $this->executer(['selection' => false]);

        self::assertNotNull($r['apres']['barre'], 'la barre Garder / Annuler coiffe la section générée');
        self::assertStringContainsString('class="regenerer" aria-label="Régénérer" title="Régénérer"', $r['apres']['barre']);
        self::assertStringContainsString('class="ajuster" aria-label="Ajuster" title="Ajuster"', $r['apres']['barre']);
        self::assertStringContainsString('<span>Garder</span>', $r['apres']['barre'], 'Garder garde son libellé');
        self::assertStringContainsString('.sendly-ia-barre { display: inline-flex; flex-wrap: nowrap;', $r['apres']['stylesToile']);
        self::assertMatchesRegularExpression('/@media \(max-width: 480px\) \{[^@]*\.sendly-ia-barre \.regenerer span, \.sendly-ia-barre \.ajuster span \{ display: none; \}/', $r['apres']['stylesToile']);
    }
}
