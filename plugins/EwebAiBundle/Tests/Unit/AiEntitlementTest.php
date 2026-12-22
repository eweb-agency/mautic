<?php

declare(strict_types=1);

namespace MauticPlugin\EwebAiBundle\Tests\Unit;

use GuzzleHttp\Client;
use MauticPlugin\EwebAiBundle\Service\AiCopilotService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * L'IA est un droit du PLAN — décision produit 13/08 : plans payants
 * uniquement, teaser + upsell côté gratuit. Matrice d'entitlement pilotée
 * par SENDLY_AI_ENTITLED, que le provisionneur écrit sur chaque espace.
 * Sans variable, ou avec une valeur inattendue, le droit est FERMÉ.
 */
final class AiEntitlementTest extends TestCase
{
    private array $sauvegarde = [];

    protected function setUp(): void
    {
        foreach (['SENDLY_ANTHROPIC_KEY', 'SENDLY_AI_ENTITLED'] as $cle) {
            $this->sauvegarde[$cle] = $_ENV[$cle] ?? null;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->sauvegarde as $cle => $valeur) {
            if (null === $valeur) {
                unset($_ENV[$cle], $_SERVER[$cle]);
                putenv($cle);
            } else {
                $_ENV[$cle] = $valeur;
            }
        }
    }

    private function service(): AiCopilotService
    {
        // Poste local sans vendor : l'autoload peut charger la classe d'un
        // AUTRE clone (worktree) — la CI, elle, exécute la vraie classe.
        if (!method_exists(AiCopilotService::class, 'isEntitled')) {
            self::markTestSkipped('classe chargée depuis un autre clone — la CI exécute ce test sur la vraie classe');
        }

        return new AiCopilotService(new Client(), new NullLogger());
    }

    public function testLaMatriceEstDansLaSource(): void
    {
        // Verrou de SOURCE (toujours exécuté, même sur poste local) : le
        // droit n'est ouvert que par une valeur explicite ; isEnabled exige
        // clé ET droit.
        $service = (string) file_get_contents(__DIR__.'/../../Service/AiCopilotService.php');

        self::assertStringContainsString("\$valeur = strtolower((string) \$this->env('SENDLY_AI_ENTITLED'));", $service);
        self::assertStringContainsString("return in_array(\$valeur, ['1', 'true', 'yes', 'on'], true);", $service);
        self::assertStringContainsString('null !== $this->apiKey && $this->isEntitled()', $service);
        self::assertStringContainsString('return !$this->isEnabled();', $service);
    }

    public function testSansVariableLeDroitEstFerme(): void
    {
        unset($_ENV['SENDLY_AI_ENTITLED'], $_SERVER['SENDLY_AI_ENTITLED']);
        putenv('SENDLY_AI_ENTITLED');
        $_ENV['SENDLY_ANTHROPIC_KEY'] = 'cle-de-test';

        $service = $this->service();
        self::assertFalse($service->isEntitled());
        self::assertTrue($service->isTeaser());
        self::assertFalse($service->isEnabled(), 'un espace sans droit écrit propose le Copilot sans l ouvrir');
    }

    public function testUneValeurInattendueNOuvrePasLeDroit(): void
    {
        $_ENV['SENDLY_ANTHROPIC_KEY'] = 'cle-de-test';

        foreach (['', ' ', 'non', '2', 'oui'] as $valeur) {
            $_ENV['SENDLY_AI_ENTITLED'] = $valeur;
            self::assertFalse($this->service()->isEntitled(), sprintf('« %s » ne doit pas ouvrir le droit', $valeur));
        }

        foreach (['1', 'true', 'TRUE', ' yes ', 'on'] as $valeur) {
            $_ENV['SENDLY_AI_ENTITLED'] = $valeur;
            self::assertTrue($this->service()->isEntitled(), sprintf('« %s » doit ouvrir le droit', $valeur));
        }
    }

    public function testPlanGratuitTeaserMemeAvecUneCle(): void
    {
        $_ENV['SENDLY_AI_ENTITLED']   = '0';
        $_ENV['SENDLY_ANTHROPIC_KEY'] = 'cle-de-test';

        $service = $this->service();
        self::assertFalse($service->isEntitled());
        self::assertTrue($service->isTeaser());
        self::assertFalse($service->isEnabled(), 'une clé qui traîne ne doit JAMAIS ouvrir l IA à un plan gratuit');
    }

    public function testSansCleLeTeaserSAffiche(): void
    {
        // Décision proprio 16/08 : plus JAMAIS « aucune surface » — l'IA
        // non active (clé absente, droit acquis ou non) affiche le teaser
        // et l'écran Sendly Copilot. L'ancien état masqué disparaît.
        unset($_ENV['SENDLY_AI_ENTITLED'], $_SERVER['SENDLY_AI_ENTITLED'], $_ENV['SENDLY_ANTHROPIC_KEY'], $_SERVER['SENDLY_ANTHROPIC_KEY']);
        putenv('SENDLY_AI_ENTITLED');
        putenv('SENDLY_ANTHROPIC_KEY');

        $service = $this->service();
        self::assertFalse($service->isEnabled());
        self::assertTrue($service->isTeaser(), 'IA non active = teaser, jamais une absence');
    }

    public function testDroitAcquisSansCleAfficheAussiLeTeaser(): void
    {
        $_ENV['SENDLY_AI_ENTITLED'] = '1';
        unset($_ENV['SENDLY_ANTHROPIC_KEY'], $_SERVER['SENDLY_ANTHROPIC_KEY']);
        putenv('SENDLY_ANTHROPIC_KEY');

        $service = $this->service();
        self::assertFalse($service->isEnabled());
        self::assertTrue($service->isTeaser(), 'payant sans clé : proposer, pas cacher');
    }

    public function testLeControleurRefuseLeTeaserEn403(): void
    {
        $controller = (string) file_get_contents(__DIR__.'/../../Controller/AiController.php');

        // 403 entitlement ≠ 503 disabled : le front distingue « à
        // débloquer » de « pas configuré ». La garde teaser passe AVANT.
        self::assertSame(2, substr_count($controller, "return new JsonResponse(['error' => 'entitlement'], Response::HTTP_FORBIDDEN);"));
    }

    public function testLeSubscriberSertLaConfigTeaserSansAucunEndpoint(): void
    {
        $subscriber = (string) file_get_contents(__DIR__.'/../../EventSubscriber/AiConfigAssetsSubscriber.php');

        self::assertStringContainsString('isTeaser()', $subscriber);
        self::assertStringContainsString("'teaser'     => true", $subscriber);
        self::assertStringContainsString("'upgradeUrl'", $subscriber);
        self::assertStringContainsString('saas_portal_url', $subscriber);
        // La branche teaser NE transmet AUCUN endpoint IA (fenêtre bornée
        // au `return;` qui clôt la branche).
        $debut  = (int) strpos($subscriber, 'isTeaser()');
        $fin    = (int) strpos($subscriber, 'return;', $debut);
        $teaser = substr($subscriber, $debut, $fin - $debut);
        self::assertStringNotContainsString('eweb_ai_generate', $teaser);
    }

    public function testLesQuatreSurfacesOuvrentLUpsellEnTeaser(): void
    {
        $upsell = (string) file_get_contents(__DIR__.'/../../Assets/js/ai-upsell.js');
        self::assertStringContainsString('window.SendlyAiUpsell = { ouvrir: ouvrir, fermer: fermer };', $upsell);
        self::assertStringContainsString('upgradeUrl', $upsell);
        // Le design DA validé le 14/08 : héros vague + pilule verre dépoli,
        // typo Helvena servie même-origine, CTA « Essayez Pro » — des assets
        // du plugin, jamais du portail (pas de CORS côté portail).
        self::assertStringContainsString('Passez à la vitesse', $upsell);
        self::assertStringContainsString('Essayez Pro pendant 14 jours', $upsell);
        // Raffinements validés le 14/08 : titres contextuels par porte
        // d'entrée, réassurance sous le CTA, marque déposée sur la pilule.
        foreach (['email:', 'page:', 'segment:', 'aide:'] as $contexte) {
            self::assertStringContainsString($contexte, $upsell, 'titre contextuel manquant : '.$contexte);
        }
        self::assertStringContainsString("14 jours d\\'essai, sans engagement.", $upsell);
        // Prix du plan Pro — boussole tarifaire validée le 17/08/2026 :
        // 290 €/mois (le 29 € historique est mort, il rendait la grille
        // agence 199-129 € absurde).
        // Format français (12/11/2026) : le montant, puis l'unité.
        self::assertStringContainsString('<b>290</b>&nbsp;€/mois', $upsell);
        self::assertStringContainsString('marque-r', $upsell);
        // Marquage de conversion par porte d'entrée (validé 14/08).
        self::assertStringContainsString("'utm_source', 'copilot-upsell'", $upsell);
        self::assertStringContainsString("'utm_content', contexte || 'defaut'", $upsell);
        self::assertStringContainsString('/plugins/EwebAiBundle/Assets', $upsell);
        self::assertStringContainsString('Helvena', $upsell);
        self::assertStringContainsString('copilot-vague.jpg', $upsell);
        // Les fichiers de la police Helvena ne sont pas dans ce dépôt public (sa
        // licence en interdit la diffusion) : la construction de l'image les pose
        // (docker-mautic, Dockerfile.eweb). Seules les images sont vérifiées ici.
        foreach (['img/copilot-vague.jpg', 'img/copilot-grain.jpg'] as $asset) {
            self::assertFileExists(__DIR__.'/../../Assets/'.$asset, 'asset du design manquant : '.$asset);
        }

        // Tuile du builder : visible en teaser, clic ET dépôt → upsell.
        $tuile = (string) file_get_contents(__DIR__.'/../../../EwebSaasBundle/Assets/js/builder-composants.js');
        self::assertStringContainsString('window.SendlyAiConfig.enabled || window.SendlyAiConfig.teaser', $tuile);
        $page = (string) file_get_contents(__DIR__.'/../../Assets/js/ai-page-builder.js');
        // Lot E5 : le contexte suit l'éditeur (page sur le webpage, email
        // dans l'éditeur d'e-mails). Trois portes depuis le 27/11 : le clic
        // sur la tuile, son dépôt, et la barre Copilot du canevas.
        self::assertSame(3, substr_count($page, 'window.SendlyAiUpsell.ouvrir(contexteUpsell())'));
        self::assertStringContainsString('function contexteUpsell()', $page);
        self::assertStringContainsString("'page' === MODE ? 'page' : 'email'", $page);

        // E-mails : bouton visible, action verrouillée, contexte e-mail.
        $copilot = (string) file_get_contents(__DIR__.'/../../Assets/js/ai-copilot.js');
        self::assertStringContainsString('window.SendlyAiConfig.teaser', $copilot);
        self::assertStringContainsString("window.SendlyAiUpsell.ouvrir('email')", $copilot);

        // Lanceur de l'aide (couvre aussi les segments) : visible, verrouillé.
        $assistant = (string) file_get_contents(__DIR__.'/../../Assets/js/ai-assistant.js');
        self::assertStringContainsString('teaserActif()', $assistant);
        self::assertStringContainsString("window.SendlyAiUpsell.ouvrir('aide')", $assistant);
    }
}
