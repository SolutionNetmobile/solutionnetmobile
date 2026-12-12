<?php

namespace Tests\Feature\Api;

use App\Enums\Role;
use App\Models\AiCall;
use App\Models\AiConnection;
use App\Models\AiCustomer;
use App\Models\User;
use App\Services\Ai\AiCustomerService;
use App\Services\Ai\ClaudeGateway;
use App\Services\Ai\ClaudeRequest;
use App\Services\Ai\ClaudeResponse;
use App\Services\Ai\TokenUsage;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The gateway functions: what is sent to Claude (data rules per
 * function) and what the customer's application receives.
 */
class AiGatewayFeaturesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private ?ClaudeRequest $sent = null;

    public function test_site_text_writes_every_language_without_prices_nor_contact_details(): void
    {
        $this->claudeAnswers('{"fr":{"title":"Tarte Tatin","text":"Une tarte"},"en":{"title":"Tatin tart","text":"A tart"}}');

        $this->callFeature('site_text', [
            'kind' => 'dish',
            'name' => 'Tarte Tatin',
            'notes' => 'Pommes du verger, 8,50 €, commande au 04 78 12 34 56 ou chef@lavoir.fr',
            'length' => 'short',
            'locales' => ['fr', 'en'],
        ])
            ->assertOk()
            ->assertJsonPath('data.texts', ['fr' => ['title' => 'Tarte Tatin', 'text' => 'Une tarte'], 'en' => ['title' => 'Tatin tart', 'text' => 'A tart']]);

        $this->assertStringContainsString('un plat ou une boisson de la carte', $this->sent->text);
        $this->assertStringContainsString('300 caractères au plus', $this->sent->text);
        $this->assertStringContainsString('Pommes du verger, [montant retiré], commande au [téléphone retiré] ou [e-mail retiré]', $this->sent->text);
        $this->assertStringNotContainsString('8,50', $this->sent->text);
        $this->assertStringContainsString('Ne jamais mentionner de prix.', $this->sent->system);
        $this->assertStringContainsString('Tu assistes « Restaurant Le Lavoir », restaurant, client de l’agence Netmobile', $this->sent->system);
        $this->assertStringNotContainsString('taxi', $this->sent->system);
        $this->assertStringContainsString('ce n’est ni une anomalie ni une information manquante', $this->sent->system);
        $this->assertSame(['fr', 'en'], $this->sent->schema['required']);
        $this->assertSame(config('ai.features.site_text.max_tokens'), $this->sent->maxTokens);
    }

    public function test_private_driver_writes_its_own_site_elements_under_its_rules(): void
    {
        $this->customer = ['name' => 'Private VTC', 'business_type' => 'private_driver'];
        $this->claudeAnswers('{"fr":{"title":"Megève – Genève","text":"Un transfert"}}');

        $this->callFeature('site_text', ['kind' => 'destination', 'name' => 'Aéroport de Genève', 'notes' => 'Transfert depuis Megève, accueil en zone arrivée.'])
            ->assertOk()
            ->assertJsonPath('data.texts.fr.title', 'Megève – Genève');

        $this->assertStringContainsString('Rédige le texte de une destination desservie', $this->sent->text);
        $this->assertStringContainsString('Tu assistes « Private VTC », chauffeur privé (VTC) assurant transferts et mises à disposition sur réservation, client de l’agence', $this->sent->system);
        $this->assertStringContainsString('- Ne jamais présenter l’activité comme un taxi', $this->sent->system);
        $this->assertStringContainsString('- N’annoncer aucune durée de trajet', $this->sent->system);
    }

    public function test_values_outside_the_customer_business_type_are_refused(): void
    {
        $this->customer = ['name' => 'Private VTC', 'business_type' => 'private_driver'];
        $this->claudeIsNotCalled();

        $this->callFeature('site_text', ['kind' => 'dish', 'notes' => 'Tarte'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid_request')
            ->assertJsonStructure(['error' => ['details' => ['kind']]]);
        $this->callFeature('review_reply', ['review' => 'Très ponctuel', 'platform' => 'thefork'], 'cle-numero-2')
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['platform']]]);
    }

    public function test_site_text_needs_notes_or_a_current_text(): void
    {
        $this->claudeIsNotCalled();

        $this->callFeature('site_text', ['kind' => 'dish'])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['notes']]]);
        $this->callFeature('site_text', ['kind' => 'voiture', 'notes' => 'x', 'locales' => ['fr', 'fr']], 'cle-numero-2')
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['kind', 'locales.0']]]);
    }

    public function test_site_text_writes_the_fields_of_a_record_in_one_request(): void
    {
        $this->customer = ['name' => 'Private VTC', 'business_type' => 'private_driver'];
        $this->claudeAnswers(json_encode(['fr' => [
            'excerpt' => 'Transferts vers Megève.',
            'body' => '<h2 class="x">Accès</h2><p onclick="a()">Par <a href="[[1]]" target="_blank">la route</a> <a href="javascript:x">ici</a></p><script>x()</script>',
        ]]));

        $this->callFeature('site_text', [
            'kind' => 'destination',
            'name' => 'Megève',
            'notes' => 'Altitude : 1113 m',
            'tone' => 'Sobre et précis.',
            'facts' => 'Accueil avec pancarte.',
            'fields' => [
                ['key' => 'excerpt', 'label' => 'Résumé', 'max' => 300],
                ['key' => 'body', 'label' => 'Texte', 'format' => 'html', 'text' => '<h2 style="a">Accès</h2><div>Dès 90 € au 04&nbsp;78 12 34 56, <a class="b" href="[[1]]">la route</a></div>'],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data', ['fields' => ['fr' => [
                'excerpt' => 'Transferts vers Megève.',
                'body' => '<h2>Accès</h2><p>Par <a href="[[1]]">la route</a> <a>ici</a></p>',
            ]]]);

        $this->assertStringContainsString("Champ excerpt — Résumé (texte brut, 300 caractères au plus) :\n(vide)", $this->sent->text);
        $this->assertStringContainsString("Champ body — Texte (HTML simple) :\n<h2>Accès</h2>Dès [montant retiré] au [téléphone retiré], <a href=\"[[1]]\">la route</a>", $this->sent->text);
        $this->assertStringContainsString('Altitude : 1113 m', $this->sent->text);
        $this->assertStringContainsString('Sobre et précis.', $this->sent->text);
        $this->assertStringContainsString('Accueil avec pancarte.', $this->sent->text);
        $this->assertSame(['excerpt', 'body'], $this->sent->schema['properties']['fr']['required']);
    }

    public function test_translation_translates_the_fields_of_a_record_in_one_request(): void
    {
        $this->claudeAnswers('{"en":{"title":"Set menu","body":"<p>From <strong>€24</strong></p>"}}');

        $this->callFeature('translation', [
            'source_locale' => 'fr',
            'target_locales' => ['en'],
            'fields' => [
                ['key' => 'title', 'label' => 'Titre', 'text' => 'Menu du jour', 'max' => 150],
                ['key' => 'body', 'label' => 'Texte', 'text' => '<p>Dès <strong>24 €</strong></p>', 'format' => 'html'],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data', ['fields' => ['en' => ['title' => 'Set menu', 'body' => '<p>From <strong>€24</strong></p>']]]);

        $this->assertStringContainsString('<p>Dès <strong>24 €</strong></p>', $this->sent->text);
        $this->assertStringNotContainsString('Texte à traduire', $this->sent->text);
    }

    public function test_invalid_fields_are_refused_before_calling_claude(): void
    {
        $this->claudeIsNotCalled();
        $title = ['key' => 'title', 'label' => 'Titre', 'text' => 'Bonjour'];
        $refused = [
            'fields.0.key' => ['fields' => [[...$title, 'key' => 'Titre FR']]],
            'fields.1.key' => ['fields' => [$title, $title]],
            'fields.0.text' => ['fields' => [['key' => 'title', 'label' => 'Titre']]],
            'fields' => ['fields' => [[...$title, 'text' => str_repeat('a', 8001)]]],
            'target_locales' => ['fields' => [$title], 'target_locales' => ['en', 'de']],
            'text' => [],
        ];

        foreach ($refused as $error => $body) {
            $response = $this->callFeature('translation', ['target_locales' => ['en'], ...$body], 'cle-'.md5($error))->assertStatus(422);
            $this->assertArrayHasKey($error, $response->json('error.details'));
        }

        $response = $this->callFeature('site_text', ['kind' => 'dish', 'fields' => [['key' => 'title', 'label' => 'Titre']]], 'cle-site-text')->assertStatus(422);
        $this->assertArrayHasKey('name', $response->json('error.details'));
    }

    public function test_social_post_keeps_prices_and_returns_the_variants_asked_for(): void
    {
        $this->claudeAnswers('{"fr":{"posts":["Premier #menu","Second","Troisième en trop"]}}');

        $this->callFeature('social_post', [
            'platform' => 'instagram',
            'subject' => 'Menu de Noël à 45 € le 24 décembre',
            'details' => 'Réservation au 06 12 34 56 78',
            'variants' => 2,
        ])
            ->assertOk()
            ->assertJsonPath('data.posts', ['fr' => ['Premier #menu', 'Second']]);

        $this->assertStringContainsString('Menu de Noël à 45 € le 24 décembre', $this->sent->text);
        $this->assertStringContainsString('Réservation au [téléphone retiré]', $this->sent->text);
        $this->assertStringContainsString('Reprendre à l’identique les prix', $this->sent->system);
        $this->assertStringNotContainsString('Ne jamais mentionner de prix.', $this->sent->system);
        $this->assertStringContainsString('2 proposition(s)', $this->sent->text);
        $this->assertStringContainsString('Instagram', $this->sent->text);
    }

    public function test_social_post_without_any_post_is_an_unreadable_answer(): void
    {
        $this->claudeAnswers('{"fr":{"posts":["  "]}}');

        $this->callFeature('social_post', ['platform' => 'facebook', 'subject' => 'Ouverture'])
            ->assertStatus(502)
            ->assertJsonPath('error.code', 'unreadable');
    }

    public function test_review_reply_never_sends_the_author_name(): void
    {
        $this->claudeAnswers('{"fr":{"reply":"Merci pour votre visite."}}');

        $this->callFeature('review_reply', [
            'review' => 'Repas à 32 € décevant. Marie Lambert, joignable à marie@exemple.fr. Signé Marie.',
            'rating' => 2,
            'author_name' => 'Marie Lambert',
            'platform' => 'google',
            'signature' => 'L’équipe du Lavoir',
        ])
            ->assertOk()
            ->assertExactJson(['data' => ['reply' => 'Merci pour votre visite.'], 'meta' => ['model' => 'claude-haiku-5-5', 'cost_eur' => (float) AiCall::query()->sole()->cost_eur]]);

        $this->assertStringNotContainsStringIgnoringCase('Marie', $this->sent->text.$this->sent->system);
        $this->assertStringNotContainsString('Lambert', $this->sent->text.$this->sent->system);
        $this->assertStringContainsString('Repas à [montant retiré] décevant. [nom retiré], joignable à [e-mail retiré]. Signé [nom retiré].', $this->sent->text);
        $this->assertStringContainsString("Note :\n2/5", $this->sent->text);
        $this->assertStringContainsString('Termine par la signature fournie.', $this->sent->text);
    }

    public function test_review_reply_answers_in_a_single_language(): void
    {
        $this->claudeIsNotCalled();

        $this->callFeature('review_reply', ['review' => 'Super', 'locales' => ['fr', 'en']])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['locales']]]);
    }

    public function test_translation_keeps_prices_and_returns_one_text_per_target_language(): void
    {
        $this->claudeAnswers('{"en":{"text":"Set menu €24, call [téléphone retiré]"},"de":{"text":"Menü 24 €"}}');

        $this->callFeature('translation', [
            'text' => 'Menu du jour à 24 €, appelez le 04 78 12 34 56',
            'source_locale' => 'fr',
            'target_locales' => ['en', 'de'],
            'context' => 'Carte d’un restaurant',
        ])
            ->assertOk()
            ->assertJsonPath('data.translations', ['en' => 'Set menu €24, call [téléphone retiré]', 'de' => 'Menü 24 €']);

        $this->assertStringContainsString('Menu du jour à 24 €, appelez le [téléphone retiré]', $this->sent->text);
        $this->assertStringContainsString('(rédigé en Français)', $this->sent->text);
        $this->assertSame(['en', 'de'], $this->sent->schema['required']);
        $this->assertStringContainsString('en (Anglais), de (Allemand)', $this->sent->system);
    }

    public function test_translation_is_limited_to_three_target_languages(): void
    {
        $this->claudeIsNotCalled();

        $this->callFeature('translation', ['text' => 'Bonjour', 'target_locales' => ['en', 'de', 'es', 'it']])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['target_locales']]]);
        $this->callFeature('translation', ['text' => 'Bonjour'], 'cle-numero-2')
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['target_locales']]]);
    }

    public function test_seo_geo_analysis_returns_a_structured_report(): void
    {
        $report = [
            'summary' => 'Page claire.',
            'seo_score' => 72,
            'geo_score' => 130,
            'strengths' => [],
            'recommendations' => [['priority' => 'high', 'area' => 'geo', 'title' => 'Horaires', 'detail' => 'Ajoutez les horaires.']],
            'suggested_title' => 'Le Lavoir, restaurant à Lyon',
            'suggested_meta_description' => 'Cuisine de saison.',
        ];
        $this->claudeAnswers(json_encode(['fr' => $report]));

        $this->callFeature('seo_geo_analysis', [
            'url' => 'https://le-lavoir.fr/carte',
            'title' => 'Carte',
            'content' => 'Notre carte. Plat du jour 14 €.',
            'business' => ['name' => 'Le Lavoir', 'city' => 'Lyon'],
            'target_queries' => ['restaurant lyon 7'],
        ])
            ->assertOk()
            ->assertJsonPath('data.analysis', [...$report, 'geo_score' => 100]);

        $this->assertStringContainsString("Recherches visées :\nrestaurant lyon 7", $this->sent->text);
        $this->assertStringContainsString('Plat du jour [montant retiré]', $this->sent->text);
        $this->assertSame('medium', $this->sent->effort);
        $this->assertSame('integer', $this->sent->schema['properties']['fr']['properties']['seo_score']['type']);
    }

    public function test_seo_geo_analysis_without_any_recommendation_is_unreadable(): void
    {
        $this->claudeAnswers('{"fr":{"summary":"x","seo_score":50,"geo_score":50,"strengths":[],"recommendations":[],"suggested_title":"t","suggested_meta_description":"d"}}');

        $this->callFeature('seo_geo_analysis', ['content' => 'Page'])
            ->assertStatus(502)
            ->assertJsonPath('error.code', 'unreadable');
    }

    public function test_social_post_without_prices_follows_the_tone_facts_and_call_to_action_sent(): void
    {
        $this->claudeAnswers('{"fr":{"posts":["Megève, porte à porte."]}}');

        $this->callFeature('social_post', [
            'platform' => 'instagram',
            'subject' => 'Transfert vers Megève à 250 €',
            'prices' => false,
            'hashtags' => false,
            'call_to_action' => 'Réservation : lien en bio.',
            'tone' => 'Vouvoiement, sobre.',
            'facts' => 'Genève → Megève : 1h10.',
        ])->assertOk();

        $this->assertStringContainsString('Transfert vers Megève à [montant retiré]', $this->sent->text);
        $this->assertStringContainsString('Ne mentionne aucun prix.', $this->sent->text);
        $this->assertStringContainsString("Appel à l’action :\nRéservation : lien en bio.", $this->sent->text);
        $this->assertStringContainsString("Ton souhaité :\nVouvoiement, sobre.", $this->sent->text);
        $this->assertStringContainsString("Faits autorisés :\nGenève → Megève : 1h10.", $this->sent->text);
        $this->assertStringContainsString('pour le style uniquement', $this->sent->text);
    }

    public function test_social_hooks_returns_three_opening_lines_at_most(): void
    {
        $this->claudeAnswers('{"en":{"hooks":["One","Two","Three","Four"]}}');

        $this->callFeature('social_hooks', ['subject' => 'Megève, dès 250 €', 'locales' => ['en']])
            ->assertOk()
            ->assertJsonPath('data', ['hooks' => ['One', 'Two', 'Three']]);

        $this->assertStringContainsString('Megève, dès [montant retiré]', $this->sent->text);
    }

    public function test_comment_reply_answers_in_the_language_of_the_comment_without_the_accounts_mentioned(): void
    {
        $this->claudeAnswers('{"reply":{"text":"Yes, we do."}}');

        $this->callFeature('comment_reply', ['comment' => '@marie.lambert do you go to Verbier? me@example.com', 'post_text' => 'Courchevel'])
            ->assertOk()
            ->assertJsonPath('data', ['reply' => 'Yes, we do.']);

        $this->assertStringContainsString('[nom retiré] do you go to Verbier? [e-mail retiré]', $this->sent->text);
        $this->assertStringContainsString('reply (langue du commentaire reçu)', $this->sent->system);
    }

    public function test_social_plan_returns_dated_posts_for_the_week(): void
    {
        $post = ['date' => '2026-12-15', 'format' => 'carousel', 'subject' => 'Courchevel', 'hook' => 'Skis en soute.', 'why' => 'Très demandé.'];
        $this->claudeAnswers((string) json_encode(['fr' => ['posts' => [$post]]]));

        $this->callFeature('social_plan', ['week_start' => '2026-12-14', 'scheduled' => ['2026-12-16 · Image · Megève'], 'unused_subjects' => []])
            ->assertOk()
            ->assertJsonPath('data', ['posts' => [$post]]);

        $this->assertStringContainsString('du 2026-12-14 au 2026-12-20', $this->sent->text);
        $this->assertStringContainsString("Déjà prévu :\n- 2026-12-16 · Image · Megève", $this->sent->text);
        $this->assertStringContainsString("Sujets jamais publiés :\n(rien)", $this->sent->text);
    }

    public function test_social_review_reads_the_figures_of_the_posts(): void
    {
        $this->claudeAnswers('{"fr":{"findings":["A","B","C","D"],"ideas":["E"]}}');

        $this->callFeature('social_review', ['posts' => [['published' => '01/12/2026', 'format' => 'Image', 'first_line' => 'Courchevel de nuit.', 'reach' => 900, 'saved' => 12, 'multiple' => 1.5]]])
            ->assertOk()
            ->assertJsonPath('data', ['findings' => ['A', 'B', 'C'], 'ideas' => ['E']]);

        $this->assertStringContainsString('« Courchevel de nuit. » · portée 900 · enregistrements 12 · partages ? · abonnements ? · ×1,5 la médiane', $this->sent->text);
    }

    public function test_image_alt_text_sends_the_image_and_returns_one_text_per_language(): void
    {
        $this->claudeAnswers('{"fr":{"text":"Un van noir."},"en":{"text":"A black van."}}');
        $image = UploadedFile::fake()->image('van.jpg', 40, 30)->getContent();

        $this->callFeature('image_alt_text', ['image' => base64_encode($image), 'context' => 'Megève', 'locales' => ['fr', 'en']])
            ->assertOk()
            ->assertJsonPath('data', ['texts' => ['fr' => 'Un van noir.', 'en' => 'A black van.']]);

        $sentImage = $this->sent->images[0];
        $this->assertSame([$image, 'image/jpeg', 40, 30], [$sentImage->data, $sentImage->mediaType, $sentImage->width, $sentImage->height]);
    }

    public function test_image_alt_text_refuses_unreadable_and_oversized_images(): void
    {
        $this->claudeIsNotCalled();
        $images = [base64_encode('pas une image'), 'pas du base64 !', base64_encode(UploadedFile::fake()->image('large.jpg', 2001, 10)->getContent())];

        foreach ($images as $index => $image) {
            $this->callFeature('image_alt_text', ['image' => $image], "cle-numero-{$index}")
                ->assertStatus(422)
                ->assertJsonStructure(['error' => ['details' => ['image']]]);
        }
    }

    public function test_every_gateway_function_is_listed_on_the_account(): void
    {
        $this->getJson('/api/v1/ia/compte', ['X-Netmobile-Token' => $this->token()])
            ->assertOk()
            ->assertJsonPath('data.features.*.key', ['site_text', 'social_post', 'review_reply', 'translation', 'seo_geo_analysis', 'social_hooks', 'comment_reply', 'social_plan', 'social_review', 'image_alt_text']);
    }

    private function claudeAnswers(string $json): void
    {
        $this->mock(ClaudeGateway::class)->shouldReceive('send')->once()
            ->withArgs(function (string $apiKey, ClaudeRequest $request): bool {
                $this->sent = $request;

                return true;
            })
            ->andReturn(new ClaudeResponse('end_turn', $json, new TokenUsage(500, 200)));
    }

    private function claudeIsNotCalled(): void
    {
        $this->mock(ClaudeGateway::class)->shouldNotReceive('send');
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function callFeature(string $feature, array $body, string $key = 'cle-numero-1'): TestResponse
    {
        return $this->postJson("/api/v1/ia/{$feature}", $body, ['X-Netmobile-Token' => $this->token(), 'Idempotency-Key' => $key]);
    }

    private ?string $token = null;

    /**
     * @var array<string, string> name and business type of the customer
     */
    private array $customer = ['name' => 'Restaurant Le Lavoir', 'business_type' => 'restaurant'];

    /**
     * A customer granted every gateway function on Haiku, with its profile.
     */
    private function token(): string
    {
        if ($this->token === null) {
            AiConnection::factory()->create();
            $this->seed(RolesAndPermissionsSeeder::class);
            $customer = AiCustomer::factory()->create([...$this->customer, 'anthropic_profile_id' => 'uprof_test', 'monthly_cap_eur' => 50]);
            $this->token = app(AiCustomerService::class)->issueToken(User::factory()->withRole(Role::SuperAdmin)->create(), $customer);
        }

        return $this->token;
    }
}
