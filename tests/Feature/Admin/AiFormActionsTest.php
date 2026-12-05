<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Filament\Resources\Prestations\Pages\CreatePrestation;
use App\Filament\Resources\Prestations\Pages\EditPrestation;
use App\Models\AiCall;
use App\Models\AiConnection;
use App\Models\Client;
use App\Models\Page;
use App\Models\Prestation;
use App\Services\Ai\AiAssistant;
use App\Services\Ai\ClaudeApiError;
use App\Services\Ai\ClaudeGateway;
use App\Services\Ai\ClaudeRequest;
use App\Services\Ai\ClaudeResponse;
use App\Services\Ai\TokenUsage;
use Database\Factories\AiCustomerFactory;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * "Proposer avec l’IA" buttons: they fill the form and never save it.
 */
class AiFormActionsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_seo_button_fills_the_form_without_saving(): void
    {
        AiConnection::factory()->create();
        AiCustomerFactory::readyInternal();
        $this->actingAsRole(Role::Editor);
        $prestation = Prestation::factory()->create(['meta_title' => 'Ancien titre', 'meta_description' => null]);

        $this->answerWith('{"fr":{"meta_title":"Création de sites web","meta_description":"Des sites rapides et accessibles."}}');

        Livewire::test(EditPrestation::class, ['record' => $prestation->getRouteKey()])
            ->callAction(TestAction::make('aiSeo')->schemaComponent('meta_title'))
            ->assertSchemaStateSet([
                'meta_title' => 'Création de sites web',
                'meta_description' => 'Des sites rapides et accessibles.',
            ])
            ->assertNotified('Proposition insérée');

        $prestation->refresh();
        $this->assertSame('Ancien titre', $prestation->meta_title);
        $this->assertNull($prestation->meta_description);
        $this->assertTrue(AiCall::query()->sole()->subject->is($prestation));
    }

    public function test_claude_is_called_outside_any_database_transaction(): void
    {
        AiConnection::factory()->create();
        AiCustomerFactory::readyInternal();
        $this->actingAsRole(Role::Editor);
        $prestation = Prestation::factory()->create();
        $testTransactionLevel = DB::transactionLevel();
        $levelDuringCall = null;

        $this->mock(ClaudeGateway::class, function (MockInterface $gateway) use (&$levelDuringCall): void {
            $gateway->shouldReceive('send')->once()->andReturnUsing(function () use (&$levelDuringCall): ClaudeResponse {
                $levelDuringCall = DB::transactionLevel();

                return $this->response('{"fr":{"excerpt":"Proposition."}}');
            });
        });

        Livewire::test(EditPrestation::class, ['record' => $prestation->getRouteKey()])
            ->callAction(TestAction::make('aiExcerpt')->schemaComponent('excerpt'));

        $this->assertSame($testTransactionLevel, $levelDuringCall);
    }

    public function test_saving_after_the_proposal_keeps_it(): void
    {
        AiConnection::factory()->create();
        AiCustomerFactory::readyInternal();
        $this->actingAsRole(Role::Editor);
        $prestation = Prestation::factory()->create();

        $this->answerWith('{"fr":{"excerpt":"Nous concevons des sites clairs et rapides."}}');

        Livewire::test(EditPrestation::class, ['record' => $prestation->getRouteKey()])
            ->callAction(TestAction::make('aiExcerpt')->schemaComponent('excerpt'))
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Nous concevons des sites clairs et rapides.', $prestation->fresh()->excerpt);
    }

    public function test_claude_receives_saved_data_without_amounts_nor_contact_details(): void
    {
        AiConnection::factory()->create();
        AiCustomerFactory::readyInternal();
        $this->actingAsRole(Role::Editor);
        $prestation = Prestation::factory()->create([
            'title' => 'Maintenance',
            'content' => '<p>Forfait à 1 500 € HT par an.</p><p>Contact : jean.dupont@example.com ou 06 12 34 56 78.</p>',
        ]);

        $this->mock(ClaudeGateway::class, function (MockInterface $gateway): void {
            $gateway->shouldReceive('send')->once()->withArgs(fn (string $key, ClaudeRequest $request): bool => str_contains($request->text, 'Maintenance')
                && ! str_contains($request->text, 'Titre non enregistré')
                && ! str_contains($request->text, '1 500')
                && ! str_contains($request->text, 'jean.dupont')
                && ! str_contains($request->text, '06 12')
                && str_contains($request->text, '[montant retiré]')
                && str_contains($request->text, '[e-mail retiré]')
                && str_contains($request->text, '[téléphone retiré]')
                && ! str_contains($request->text, '<p>'))
                ->andReturn($this->response('{"fr":{"meta_title":"Maintenance","meta_description":"Suivi annuel."}}'));
        });

        Livewire::test(EditPrestation::class, ['record' => $prestation->getRouteKey()])
            ->fillForm(['title' => 'Titre non enregistré'])
            ->callAction(TestAction::make('aiSeo')->schemaComponent('meta_title'));
    }

    public function test_alt_text_button_describes_the_saved_image(): void
    {
        Storage::fake('public');
        AiConnection::factory()->create();
        AiCustomerFactory::readyInternal();
        $this->actingAsRole(Role::Editor);
        $path = UploadedFile::fake()->image('photo.png', 640, 360)->store('prestations', 'public');
        $prestation = Prestation::factory()->create(['image' => $path]);

        $this->mock(ClaudeGateway::class, function (MockInterface $gateway): void {
            $gateway->shouldReceive('send')->once()->withArgs(fn (string $key, ClaudeRequest $request): bool => count($request->images) === 1
                && $request->images[0]->mediaType === 'image/png'
                && [$request->images[0]->width, $request->images[0]->height] === [640, 360])
                ->andReturn($this->response('{"fr":{"alt":"Écran d’ordinateur affichant un tableau de bord"}}'));
        });

        Livewire::test(EditPrestation::class, ['record' => $prestation->getRouteKey()])
            ->callAction(TestAction::make('aiAltText')->schemaComponent('image_alt'))
            ->assertSchemaStateSet(['image_alt' => 'Écran d’ordinateur affichant un tableau de bord']);

        $this->assertNull($prestation->fresh()->image_alt);
    }

    public function test_svg_logo_cannot_be_described(): void
    {
        Storage::fake('public');
        AiConnection::factory()->create();
        AiCustomerFactory::readyInternal();
        $this->actingAsRole(Role::Editor);
        Storage::disk('public')->put('clients/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"></svg>');
        $client = Client::factory()->create(['logo' => 'clients/logo.svg']);

        $this->mock(ClaudeGateway::class)->shouldNotReceive('send');

        Livewire::test(EditClient::class, ['record' => $client->getRouteKey()])
            ->callAction(TestAction::make('aiAltText')->schemaComponent('logo_alt'))
            ->assertNotified('Aucune proposition');

        $this->assertSame(0, AiCall::query()->count());
    }

    public function test_page_seo_button_works_too(): void
    {
        AiConnection::factory()->create();
        AiCustomerFactory::readyInternal();
        $this->actingAsRole(Role::Admin);
        $page = Page::factory()->create();

        $this->answerWith('{"fr":{"meta_title":"Mentions légales","meta_description":"Informations légales du site."}}');

        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
            ->callAction(TestAction::make('aiSeo')->schemaComponent('meta_title'))
            ->assertSchemaStateSet(['meta_title' => 'Mentions légales']);
    }

    public function test_api_failure_shows_a_french_message_and_leaves_the_form_unchanged(): void
    {
        AiConnection::factory()->create();
        AiCustomerFactory::readyInternal();
        $this->actingAsRole(Role::Editor);
        $prestation = Prestation::factory()->create(['excerpt' => 'Texte d’origine.']);

        $this->mock(ClaudeGateway::class)->shouldReceive('send')->once()->andThrow(new ClaudeApiError('Overloaded'));

        Livewire::test(EditPrestation::class, ['record' => $prestation->getRouteKey()])
            ->callAction(TestAction::make('aiExcerpt')->schemaComponent('excerpt'))
            ->assertSchemaStateSet(['excerpt' => 'Texte d’origine.'])
            ->assertNotified('Aucune proposition');
    }

    public function test_buttons_are_visible_to_editors_once_connected(): void
    {
        AiConnection::factory()->create();
        AiCustomerFactory::readyInternal();
        $this->actingAsRole(Role::Editor);
        $prestation = Prestation::factory()->create();

        Livewire::test(EditPrestation::class, ['record' => $prestation->getRouteKey()])
            ->assertActionVisible(TestAction::make('aiSeo')->schemaComponent('meta_title'))
            ->assertActionVisible(TestAction::make('aiExcerpt')->schemaComponent('excerpt'))
            ->assertActionVisible(TestAction::make('aiAltText')->schemaComponent('image_alt'));
    }

    public function test_buttons_are_hidden_while_the_site_is_not_connected(): void
    {
        AiConnection::factory()->withoutApiKey()->create();
        AiCustomerFactory::readyInternal();
        $this->actingAsRole(Role::Editor);
        $prestation = Prestation::factory()->create();

        Livewire::test(EditPrestation::class, ['record' => $prestation->getRouteKey()])
            ->assertDontSee('Proposer avec l’IA');
    }

    public function test_only_the_features_granted_to_the_site_get_a_button(): void
    {
        AiConnection::factory()->create();
        AiCustomerFactory::readyInternal(['features' => ['excerpt' => 'claude-haiku-5-5']]);
        $editor = $this->actingAsRole(Role::Editor);
        $prestation = Prestation::factory()->create();

        Livewire::test(EditPrestation::class, ['record' => $prestation->getRouteKey()])
            ->assertActionVisible(TestAction::make('aiExcerpt')->schemaComponent('excerpt'))
            ->assertSee('Proposer avec l’IA');

        $this->assertTrue(app(AiAssistant::class)->isAvailableFor($editor, 'excerpt'));
        $this->assertFalse(app(AiAssistant::class)->isAvailableFor($editor, 'seo'));
        $this->assertFalse(app(AiAssistant::class)->isAvailableFor($editor, 'alt_text'));
    }

    public function test_buttons_are_hidden_while_the_site_is_suspended(): void
    {
        AiConnection::factory()->create();
        AiCustomerFactory::readyInternal(['is_active' => false]);
        $this->actingAsRole(Role::Editor);
        $prestation = Prestation::factory()->create();

        Livewire::test(EditPrestation::class, ['record' => $prestation->getRouteKey()])
            ->assertDontSee('Proposer avec l’IA');
    }

    public function test_buttons_are_hidden_without_the_ai_permission(): void
    {
        AiConnection::factory()->create();
        AiCustomerFactory::readyInternal();
        $editor = $this->actingAsRole(Role::Editor);
        $editor->roles->first()->revokePermissionTo('ai.use');
        $prestation = Prestation::factory()->create();

        $this->mock(ClaudeGateway::class)->shouldNotReceive('send');

        Livewire::test(EditPrestation::class, ['record' => $prestation->getRouteKey()])
            ->assertDontSee('Proposer avec l’IA');
    }

    public function test_buttons_are_hidden_on_creation(): void
    {
        AiConnection::factory()->create();
        AiCustomerFactory::readyInternal();
        $this->actingAsRole(Role::Editor);

        Livewire::test(CreatePrestation::class)
            ->assertDontSee('Proposer avec l’IA');
    }

    public function test_public_pages_use_the_saved_alternative_texts(): void
    {
        Storage::fake('public');
        $path = UploadedFile::fake()->image('photo.png')->store('prestations', 'public');
        $prestation = Prestation::factory()->create(['image' => $path, 'image_alt' => 'Atelier de conception', 'is_published' => true]);
        $logo = UploadedFile::fake()->image('logo.png')->store('clients', 'public');
        Client::factory()->create(['logo' => $logo, 'logo_alt' => 'Logo de Boulangerie Martin', 'is_active' => true]);

        $this->get(route('prestations.show', $prestation))->assertSee('alt="Atelier de conception"', false);
        $this->get('/')->assertSee('alt="Logo de Boulangerie Martin"', false);
    }

    private function answerWith(string $json): void
    {
        $this->mock(ClaudeGateway::class)->shouldReceive('send')->once()->andReturn($this->response($json));
    }

    private function response(string $json): ClaudeResponse
    {
        return new ClaudeResponse('end_turn', $json, new TokenUsage(900, 60));
    }
}
