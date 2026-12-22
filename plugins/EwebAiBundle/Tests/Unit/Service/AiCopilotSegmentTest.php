<?php

declare(strict_types=1);

namespace MauticPlugin\EwebAiBundle\Tests\Unit\Service;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use MauticPlugin\EwebAiBundle\Service\AiCopilotService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Ce que ces tests protègent, c'est la CONTRAINTE de sortie.
 *
 * Le modèle ne doit pas pouvoir répondre en prose : on lui impose un outil, ce
 * qui élimine d'un coup le texte libre, le JSON malformé et les clés
 * fantaisistes. Si `tools` ou `tool_choice` disparaissaient de la requête — un
 * refactoring distrait suffit — la fonctionnalité continuerait de « marcher »
 * la plupart du temps, puis échouerait au hasard sur une réponse bavarde. Un
 * défaut intermittent en production, invisible en développement.
 *
 * On vérifie aussi que le prompt embarque bien le catalogue de l'instance et
 * les jetons de date : sans eux, le modèle invente des champs plausibles, et
 * c'est le validateur qui devrait tout jeter.
 */
final class AiCopilotSegmentTest extends TestCase
{
    /** @var array<string, mixed> corps JSON réellement envoyé */
    private array $sent = [];

    private ?string $previousKey   = null;
    private ?string $previousModel = null;

    protected function setUp(): void
    {
        $this->previousKey   = $_ENV['SENDLY_ANTHROPIC_KEY'] ?? null;
        $this->previousModel = $_ENV['SENDLY_ANTHROPIC_MODEL_SEGMENT'] ?? null;

        $_ENV['SENDLY_ANTHROPIC_KEY'] = 'test-key';

        $_ENV['SENDLY_AI_ENTITLED']   = '1';
        unset($_ENV['SENDLY_ANTHROPIC_MODEL_SEGMENT']);
    }

    protected function tearDown(): void
    {
        unset($_ENV['SENDLY_AI_ENTITLED']);
        foreach (['SENDLY_ANTHROPIC_KEY' => $this->previousKey, 'SENDLY_ANTHROPIC_MODEL_SEGMENT' => $this->previousModel] as $key => $value) {
            if (null === $value) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }
    }

    private function service(string $body, int $status = 200): AiCopilotService
    {
        $this->sent = [];

        $client = $this->createMock(Client::class);
        $client->method('request')->willReturnCallback(
            function (string $method, string $uri, array $options) use ($body, $status): Response {
                $this->sent = $options['json'] ?? [];

                return new Response($status, [], $body);
            }
        );

        return new AiCopilotService($client, new NullLogger());
    }

    /** Réponse Anthropic normale : un bloc d'usage d'outil. */
    private function toolResponse(array $filters): string
    {
        return json_encode([
            'content' => [[
                'type'  => 'tool_use',
                'name'  => 'emit_segment_filters',
                'input' => ['filters' => $filters],
            ]],
        ], JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function params(): array
    {
        return [
            'description' => 'les clients VIP inactifs',
            'catalog'     => "lead.city|text|=,!=\nlead.tags|tags|in,!in|VALUES:12=VIP",
            'date_tokens' => ['today', 'month_last'],
            'lang'        => 'French',
        ];
    }

    public function testForcesTheModelToAnswerThroughTheTool(): void
    {
        $this->service($this->toolResponse([['field' => 'city']]))
            ->suggestSegmentFilters($this->params());

        self::assertArrayHasKey('tools', $this->sent, 'aucun outil imposé : le modèle peut répondre en prose');
        self::assertSame('emit_segment_filters', $this->sent['tools'][0]['name']);
        self::assertSame(
            ['type' => 'tool', 'name' => 'emit_segment_filters'],
            $this->sent['tool_choice'] ?? null,
            'sans tool_choice, l’outil est optionnel pour le modèle'
        );
    }

    public function testTheSchemaForbidsUnknownKeysAndCapsTheFilterCount(): void
    {
        $this->service($this->toolResponse([]))->suggestSegmentFilters($this->params());

        $schema = $this->sent['tools'][0]['input_schema'];
        $items  = $schema['properties']['filters']['items'];

        self::assertFalse($items['additionalProperties']);
        self::assertSame(10, $schema['properties']['filters']['maxItems']);
        self::assertSame(['and', 'or'], $items['properties']['glue']['enum']);

        // PAS d'énumération sur `object` : les objets sont les groupes du
        // catalogue de l'instance, dont certains sont créés dynamiquement (un
        // par groupe de points). Une liste en dur exclurait des champs réels —
        // c'est exactement le raccourci qui avait cassé les champs de
        // comportement en production.
        self::assertArrayNotHasKey('enum', $items['properties']['object']);
    }

    public function testSendsTheInstanceCatalogAndDateTokensInThePrompt(): void
    {
        $this->service($this->toolResponse([]))->suggestSegmentFilters($this->params());

        $system = $this->sent['system'][0]['text'];

        self::assertStringContainsString('lead.tags|tags|in,!in|VALUES:12=VIP', $system, 'le catalogue réel doit être transmis');
        self::assertStringContainsString('today, month_last', $system, 'les jetons de date doivent être transmis');
        self::assertStringContainsString('French', $system);
    }

    public function testTeachesTheNegativeAndEverFormsWithTheEngineFieldsThatCarryThem(): void
    {
        // Constat du 11/11 : « n'ont jamais cliqué » sortait en date de clic
        // « égal à (valeur à choisir) ». Le prompt doit nommer les critères qui
        // portent « jamais » / « déjà », et interdire la date pour cela.
        $this->service($this->toolResponse([]))->suggestSegmentFilters($this->params());

        $system = $this->sent['system'][0]['text'];

        self::assertStringContainsString('never clicked / no click in any email -> behaviors.email_id "=" value "0"', $system);
        self::assertStringContainsString('-> behaviors.email_id "=" value "1"', $system);
        self::assertStringContainsString('never opened / never read any email -> behaviors.lead_email_read_count "=" value 0', $system);
        self::assertStringContainsString('behaviors.lead_email_read_count "gt" value 0', $system);
        self::assertStringContainsString('behaviors.lead_email_sent_date "empty" (value null)', $system);
        self::assertStringContainsString('behaviors.lead_email_sent_date "!empty" (value null)', $system);
        self::assertStringContainsString('a date field only answers WHEN something happened; it can NEVER express "never"', $system);
        self::assertStringContainsString('lead_email_read_date "gte" month_last AND email_id "=" "0"', $system);
    }

    public function testPutsTheClientDescriptionInTheUserMessageNotTheSystemPrompt(): void
    {
        // La description est une donnée client, pas une consigne système. La
        // placer dans le prompt système lui donnerait autorité sur les règles.
        $this->service($this->toolResponse([]))->suggestSegmentFilters($this->params());

        self::assertStringNotContainsString('les clients VIP inactifs', $this->sent['system'][0]['text']);
        self::assertStringContainsString('les clients VIP inactifs', $this->sent['messages'][0]['content']);
    }

    public function testCollapsesAndBoundsTheDescription(): void
    {
        $this->service($this->toolResponse([]))->suggestSegmentFilters(
            ['description' => "trop\n\n  d'espaces   ".str_repeat('x', 3000)] + $this->params()
        );

        $content = $this->sent['messages'][0]['content'];

        self::assertStringContainsString("trop d'espaces", $content);
        self::assertLessThan(1100, mb_strlen($content), 'la description doit être bornée');
    }

    public function testUsesTheSegmentSpecificModelWhenConfigured(): void
    {
        $_ENV['SENDLY_ANTHROPIC_MODEL_SEGMENT'] = 'claude-opus-5';

        $this->service($this->toolResponse([]))->suggestSegmentFilters($this->params());

        self::assertSame('claude-opus-5', $this->sent['model']);
    }

    public function testReturnsTheFiltersFromTheToolBlock(): void
    {
        $out = $this->service($this->toolResponse([
            ['glue' => 'and', 'object' => 'lead', 'field' => 'city', 'operator' => '=', 'value' => 'Paris'],
        ]))->suggestSegmentFilters($this->params());

        self::assertCount(1, $out['filters']);
        self::assertSame('city', $out['filters'][0]['field']);
    }

    public function testFallsBackToFencedTextWhenTheModelIgnoresTheTool(): void
    {
        $body = json_encode([
            'content' => [['type' => 'text', 'text' => "```json\n{\"filters\":[{\"field\":\"city\"}]}\n```"]],
        ], JSON_THROW_ON_ERROR);

        $out = $this->service($body)->suggestSegmentFilters($this->params());

        self::assertCount(1, $out['filters']);
    }

    public function testDropsNonObjectEntriesAndCapsAtTenFilters(): void
    {
        $noise   = array_fill(0, 15, ['field' => 'city']);
        $noise[] = 'du texte';

        $out = $this->service($this->toolResponse($noise))->suggestSegmentFilters($this->params());

        self::assertCount(10, $out['filters']);
    }

    public function testRefusesAPayloadWithoutFilters(): void
    {
        $body = json_encode([
            'content' => [['type' => 'tool_use', 'name' => 'emit_segment_filters', 'input' => ['autre' => 1]]],
        ], JSON_THROW_ON_ERROR);

        $this->expectException(\RuntimeException::class);

        $this->service($body)->suggestSegmentFilters($this->params());
    }

    public function testRefusesToCallTheApiWithoutAKey(): void
    {
        unset($_ENV['SENDLY_ANTHROPIC_KEY'], $_SERVER['SENDLY_ANTHROPIC_KEY']);

        if (false !== getenv('SENDLY_ANTHROPIC_KEY')) {
            self::markTestSkipped('clé présente dans l’environnement du processus');
        }

        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('request');

        $service = new AiCopilotService($client, new NullLogger());

        $this->expectException(\RuntimeException::class);
        $service->suggestSegmentFilters($this->params());
    }

    public function testLesDemandesPrecedentesBorneesEntrentDansLePrompt(): void
    {
        // L'assistant est CONVERSATIONNEL : « et qui n'ont pas cliqué » n'a de
        // sens qu'avec la demande d'avant. Mais l'historique n'est plus que du
        // CONTEXTE : la vérité sur ce qui est appliqué, c'est l'écran (constat
        // proprio 27/08 — après « Annuler les modifications », redemander la
        // même audience ne redonnait rien).
        $params            = $this->params();
        $params['history'] = ['tour-0', 'tour-1', 'tour-2', 'tour-3', 'tour-4', 'tour-5', 'tour-6'];

        $this->service($this->toolResponse([]))->suggestSegmentFilters($params);

        $user = (string) $this->sent['messages'][0]['content'];
        self::assertStringContainsString('context only', $user);
        self::assertStringNotContainsString('(already applied)', $user, "l'historique ne doit plus etre presente comme applique");
        self::assertStringContainsString('- tour-2', $user, 'les 5 dernieres demandes doivent etre presentes');
        self::assertStringContainsString('- tour-6', $user);
        self::assertStringNotContainsString('- tour-0', $user, 'les demandes au-dela de la borne doivent sortir');
        self::assertStringNotContainsString('- tour-1', $user);
        self::assertStringContainsString('New audience request: les clients VIP inactifs', $user);
    }

    public function testSansHistoriqueLePromptResteAuTourUnique(): void
    {
        $this->service($this->toolResponse([]))->suggestSegmentFilters($this->params());

        $user = (string) $this->sent['messages'][0]['content'];
        self::assertStringNotContainsString('context only', $user);
        self::assertStringContainsString('New audience request:', $user);
    }

    public function testLEtatDeLEcranEstLaSourceDeVerite(): void
    {
        // Les lignes réellement posées dans le formulaire partent au modèle
        // comme DONNÉES, et la consigne désigne cette liste comme seule vérité
        // — jamais l'historique de conversation.
        $params            = $this->params();
        $params['current'] = ['company.companyname like mairie', 'company.companycountry in France'];

        $this->service($this->toolResponse([]))->suggestSegmentFilters($params);

        $user = (string) $this->sent['messages'][0]['content'];
        self::assertStringContainsString('Filters currently on the screen', $user);
        // Numérotées (lot 2) : le modèle désigne une ligne à retirer par son numéro.
        self::assertStringContainsString("1. company.companyname like mairie\n2. company.companycountry in France", $user);

        $system = (string) $this->sent['system'][0]['text'];
        self::assertStringContainsString('ONLY source of truth', $system);
        self::assertStringContainsString('If the screen shows no filters, propose the complete set', $system);
    }

    public function testEcranVideAnnonceAucunFiltre(): void
    {
        $this->service($this->toolResponse([]))->suggestSegmentFilters($this->params());

        $user = (string) $this->sent['messages'][0]['content'];
        self::assertStringContainsString('Filters currently on the screen: (none)', $user);
    }

    public function testLeNomEtLaDescriptionProposesSontRenvoyesBornes(): void
    {
        $body = json_encode([
            'content' => [['type' => 'tool_use', 'name' => 'emit_segment_filters', 'input' => [
                'filters'     => [['glue' => 'and', 'object' => 'company', 'field' => 'companyname', 'operator' => 'like', 'value' => 'mairie']],
                'name'        => '  Mairies  de   France  ',
                'description' => str_repeat('x', 300),
            ]]],
        ], JSON_THROW_ON_ERROR);

        $out = $this->service($body)->suggestSegmentFilters($this->params());

        self::assertSame('Mairies de France', $out['name']);
        self::assertSame(240, mb_strlen((string) $out['description']));
    }

    public function testSansNomNiDescriptionLeRetourPorteDesNulls(): void
    {
        $out = $this->service($this->toolResponse([
            ['glue' => 'and', 'object' => 'lead', 'field' => 'city', 'operator' => '=', 'value' => 'Paris'],
        ]))->suggestSegmentFilters($this->params());

        self::assertNull($out['name']);
        self::assertNull($out['description']);
    }

    // ── Modifier un segment existant (lot 2, 12/11/2026) ──────────────────

    public function testLeModelePeutRetirerDesLignesParLeurNumero(): void
    {
        $body = json_encode(['content' => [[
            'type'  => 'tool_use',
            'name'  => 'emit_segment_filters',
            'input' => ['filters' => [], 'remove' => [2, '1', 2, 0, -3, 'x', 99], 'name' => 'x'],
        ]]], JSON_THROW_ON_ERROR);

        $out = $this->service($body)->suggestSegmentFilters($this->params());

        // Entiers positifs, uniques, triés ; 99 dépasse le plafond de lignes.
        self::assertSame([1, 2], $out['remove']);
    }

    public function testSansRetraitLaListeEstVide(): void
    {
        $out = $this->service($this->toolResponse([]))->suggestSegmentFilters($this->params());

        self::assertSame([], $out['remove']);
    }

    public function testLaConsigneExpliqueRetirerEtRemplacer(): void
    {
        $this->service($this->toolResponse([]))->suggestSegmentFilters($this->params());

        $system = (string) $this->sent['system'][0]['text'];
        self::assertStringContainsString('put its NUMBER in `remove`', $system);
        self::assertStringContainsString('Never remove a filter the user did not ask to change', $system);
        self::assertArrayHasKey('remove', $this->sent['tools'][0]['input_schema']['properties']);
    }
}
