<?php

namespace Tests\Feature\Admin;

use App\Enums\AiConnectionChange;
use App\Enums\Role;
use App\Filament\Resources\AiCustomers\AiCustomerResource;
use App\Filament\Resources\AiCustomers\Pages\CreateAiCustomer;
use App\Filament\Resources\AiCustomers\Pages\EditAiCustomer;
use App\Filament\Resources\AiCustomers\Pages\ListAiCustomers;
use App\Models\AiCall;
use App\Models\AiConnectionLog;
use App\Models\AiCustomer;
use App\Services\Ai\AiCustomerService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

/**
 * Paramètres › Clients IA (App\Filament\Resources\AiCustomers).
 */
class AiCustomerResourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_agency_creates_a_customer_with_its_cap_and_features(): void
    {
        $agency = $this->actingAsRole(Role::SuperAdmin);

        Livewire::test(CreateAiCustomer::class)
            ->fillForm([
                'name' => 'Restaurant Le Lavoir',
                'business_type' => 'restaurant',
                'monthly_cap_eur' => 15,
                'alert_threshold' => 0.9,
                'features' => ['review_reply' => 'claude-haiku-5-5', 'translation' => 'claude-sonnet-5-5'],
                'tone_charter' => 'Ton convivial.',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $customer = AiCustomer::query()->external()->sole();
        $this->assertSame('Restaurant Le Lavoir', $customer->name);
        $this->assertSame('restaurant', $customer->business_type);
        $this->assertTrue($customer->is_active);
        $this->assertSame(['15.00', '0.90'], [$customer->monthly_cap_eur, $customer->alert_threshold]);
        $this->assertSame(['review_reply' => 'claude-haiku-5-5', 'translation' => 'claude-sonnet-5-5'], $customer->features);
        $this->assertSame('Ton convivial.', $customer->tone_charter);
        $this->assertFalse($customer->hasApiToken());

        $log = AiConnectionLog::query()->sole();
        $this->assertSame(AiConnectionChange::CustomerCreated, $log->change);
        $this->assertTrue($log->author->is($agency));
        $this->assertTrue($log->customer->is($customer));
    }

    public function test_gateway_customers_are_offered_gateway_features_only(): void
    {
        $this->actingAsRole(Role::SuperAdmin);

        Livewire::test(CreateAiCustomer::class)
            ->assertFormFieldExists('features.review_reply')
            ->assertFormFieldExists('features.seo_geo_analysis')
            ->assertFormFieldDoesNotExist('features.seo');

        Livewire::test(EditAiCustomer::class, ['record' => AiCustomer::internal()->getRouteKey()])
            ->assertFormFieldExists('features.seo')
            ->assertFormFieldDoesNotExist('features.review_reply');
    }

    public function test_service_refuses_a_foreign_feature_or_an_unpriced_model(): void
    {
        $agency = $this->actingAsRole(Role::SuperAdmin);
        $service = app(AiCustomerService::class);

        foreach ([['seo' => 'claude-haiku-5-5'], ['site_text' => 'gpt-imaginaire']] as $features) {
            try {
                $service->create($agency, ['name' => 'Client', 'business_type' => 'restaurant', 'monthly_cap_eur' => 5, 'alert_threshold' => 0.8, 'features' => $features]);
                $this->fail('These features should have been refused.');
            } catch (InvalidArgumentException) {
                $this->assertSame(0, AiCustomer::query()->external()->count());
            }
        }
    }

    public function test_agency_applies_the_functions_recommended_for_a_private_driver(): void
    {
        $this->actingAsRole(Role::SuperAdmin);
        $customer = AiCustomer::factory()->create(['business_type' => 'private_driver', 'monthly_cap_eur' => 5, 'features' => ['translation' => 'claude-haiku-5-5']]);

        Livewire::test(EditAiCustomer::class, ['record' => $customer->getRouteKey()])
            ->callAction(TestAction::make('applyRecommendedFeatures')->schemaComponent('fonctions-et-modeles::data::section'))
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEqualsCanonicalizing(
            ['translation', 'social_post', 'social_hooks', 'comment_reply', 'social_plan', 'social_review', 'image_alt_text', 'site_text'],
            array_keys($customer->refresh()->features),
        );
        $this->assertSame('claude-haiku-5-5', $customer->modelFor('image_alt_text'));
    }

    public function test_recommended_functions_are_offered_to_the_agency_only_and_for_types_that_have_some(): void
    {
        $label = 'Appliquer la formule recommandée';
        $driver = AiCustomer::factory()->create(['business_type' => 'private_driver']);
        $restaurant = AiCustomer::factory()->create(['business_type' => 'restaurant']);

        $this->actingAsRole(Role::SuperAdmin);
        Livewire::test(EditAiCustomer::class, ['record' => $driver->getRouteKey()])->assertSee($label);
        Livewire::test(EditAiCustomer::class, ['record' => $restaurant->getRouteKey()])->assertDontSee($label);

        $this->actingAsRole(Role::Admin);
        Livewire::test(EditAiCustomer::class, ['record' => $driver->getRouteKey()])->assertDontSee($label);
    }

    public function test_business_type_is_required_and_must_be_known(): void
    {
        $agency = $this->actingAsRole(Role::SuperAdmin);
        $service = app(AiCustomerService::class);

        Livewire::test(CreateAiCustomer::class)
            ->fillForm(['name' => 'Private VTC', 'monthly_cap_eur' => 5, 'alert_threshold' => 0.8])
            ->call('create')
            ->assertHasFormErrors(['business_type' => 'required']);

        foreach ([[], ['business_type' => 'taxi']] as $type) {
            try {
                $service->create($agency, ['name' => 'Private VTC', 'monthly_cap_eur' => 5, 'alert_threshold' => 0.8, ...$type]);
                $this->fail('This type should have been refused.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('Type de client inconnu', $exception->getMessage());
            }
        }

        $this->assertSame(0, AiCustomer::query()->external()->count());
    }

    public function test_agency_changes_the_business_type_and_the_change_is_logged(): void
    {
        $this->actingAsRole(Role::SuperAdmin);
        $customer = AiCustomer::factory()->create(['name' => 'Private VTC']);

        Livewire::test(EditAiCustomer::class, ['record' => $customer->getRouteKey()])
            ->assertFormSet(['business_type' => 'restaurant'])
            ->fillForm(['business_type' => 'private_driver'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('private_driver', $customer->refresh()->business_type);
        $this->assertSame(['business_type' => 'private_driver'], AiConnectionLog::query()->sole()->details);

        Livewire::test(ListAiCustomers::class)
            ->assertCanSeeTableRecords([$customer])
            ->assertTableColumnFormattedStateSet('business_type', 'Chauffeur privé (VTC)', $customer)
            ->filterTable('business_type', 'bakery')
            ->assertCanNotSeeTableRecords([$customer]);
    }

    public function test_form_shows_what_the_chosen_type_changes(): void
    {
        $this->actingAsRole(Role::SuperAdmin);

        Livewire::test(CreateAiCustomer::class)
            ->assertDontSee('Ce que change le type de client')
            ->fillForm(['business_type' => 'private_driver'])
            ->assertSee('Ce que change le type de client')
            ->assertSee('chauffeur privé (VTC) assurant transferts')
            ->assertSee('Ne jamais présenter l’activité comme un taxi')
            ->assertSee('destination : une destination desservie')
            ->assertSee('Google, Tripadvisor, Facebook, Autre')
            ->assertDontSee('TheFork')
            ->fillForm(['business_type' => 'restaurant'])
            ->assertSee('Aucune règle propre')
            ->assertSee('dish : un plat ou une boisson de la carte')
            ->assertSee('TheFork');
    }

    public function test_internal_customer_is_the_agency(): void
    {
        $this->assertSame('agency', AiCustomer::internal()->business_type);
    }

    public function test_token_is_shown_once_stored_hashed_and_replaced_on_renewal(): void
    {
        $this->actingAsRole(Role::SuperAdmin);
        $customer = AiCustomer::factory()->create();

        $page = Livewire::test(EditAiCustomer::class, ['record' => $customer->getRouteKey()])
            ->callAction('issueToken');
        $firstToken = $page->get('issuedToken');
        $page->assertSee($firstToken);

        $this->assertStringStartsWith('nmia_', $firstToken);
        $this->assertSame(53, strlen($firstToken));
        $stored = DB::table('ai_customers')->where('id', $customer->id)->value('api_token_hash');
        $this->assertSame(hash('sha256', $firstToken), $stored);
        $this->assertTrue(app(AiCustomerService::class)->findByToken($firstToken)->is($customer));

        Livewire::test(EditAiCustomer::class, ['record' => $customer->getRouteKey()])
            ->assertDontSee($firstToken)
            ->assertSee(substr($firstToken, 0, 9).'…');

        $secondToken = Livewire::test(EditAiCustomer::class, ['record' => $customer->getRouteKey()])
            ->callAction('issueToken')
            ->get('issuedToken');

        $this->assertNotSame($firstToken, $secondToken);
        $this->assertNull(app(AiCustomerService::class)->findByToken($firstToken));
        $this->assertTrue(app(AiCustomerService::class)->findByToken($secondToken)->is($customer));
        $this->assertStringNotContainsString($secondToken, AiConnectionLog::query()->get()->toJson());
    }

    public function test_revoked_token_no_longer_works(): void
    {
        $agency = $this->actingAsRole(Role::SuperAdmin);
        $customer = AiCustomer::factory()->create();
        $token = app(AiCustomerService::class)->issueToken($agency, $customer);

        Livewire::test(EditAiCustomer::class, ['record' => $customer->getRouteKey()])
            ->callAction('revokeToken');

        $this->assertNull(app(AiCustomerService::class)->findByToken($token));
        $this->assertFalse($customer->fresh()->hasApiToken());
        $this->assertSame(AiConnectionChange::TokenRevoked, AiConnectionLog::query()->latest('id')->first()->change);
    }

    public function test_internal_customer_gets_no_token(): void
    {
        $this->actingAsRole(Role::SuperAdmin);

        Livewire::test(EditAiCustomer::class, ['record' => AiCustomer::internal()->getRouteKey()])
            ->assertActionHidden('issueToken');

        $this->expectException(InvalidArgumentException::class);
        app(AiCustomerService::class)->issueToken(auth()->user(), AiCustomer::internal());
    }

    public function test_agency_suspends_and_reactivates_a_customer(): void
    {
        $this->actingAsRole(Role::SuperAdmin);
        $customer = AiCustomer::factory()->create();

        Livewire::test(EditAiCustomer::class, ['record' => $customer->getRouteKey()])
            ->callAction('suspend');
        $this->assertFalse($customer->fresh()->is_active);

        Livewire::test(EditAiCustomer::class, ['record' => $customer->getRouteKey()])
            ->callAction('reactivate');
        $this->assertTrue($customer->fresh()->is_active);

        $this->assertSame(
            [AiConnectionChange::CustomerSuspended, AiConnectionChange::CustomerReactivated],
            AiConnectionLog::query()->orderBy('id')->pluck('change')->all(),
        );
    }

    public function test_update_logs_only_the_changed_settings(): void
    {
        $this->actingAsRole(Role::SuperAdmin);
        $customer = AiCustomer::factory()->create(['monthly_cap_eur' => 5]);

        Livewire::test(EditAiCustomer::class, ['record' => $customer->getRouteKey()])
            ->fillForm(['monthly_cap_eur' => 8])
            ->call('save')
            ->assertHasNoFormErrors();

        $log = AiConnectionLog::query()->sole();
        $this->assertSame(AiConnectionChange::CustomerUpdated, $log->change);
        $this->assertEquals(['monthly_cap_eur' => 8], $log->details);

        Livewire::test(EditAiCustomer::class, ['record' => $customer->getRouteKey()])
            ->call('save');
        $this->assertSame(1, AiConnectionLog::query()->count());
    }

    public function test_admin_edits_the_editorial_settings_but_not_money_nor_access(): void
    {
        $this->actingAsRole(Role::Admin);
        $customer = AiCustomer::factory()->create(['monthly_cap_eur' => 5, 'features' => ['site_text' => 'claude-haiku-5-5']]);

        Livewire::test(EditAiCustomer::class, ['record' => $customer->getRouteKey()])
            ->assertFormFieldDisabled('monthly_cap_eur')
            ->assertFormFieldDisabled('features.site_text')
            ->assertActionHidden('issueToken')
            ->assertActionHidden('suspend')
            ->fillForm(['allowed_facts' => 'Ouvert depuis 1998'])
            ->set('data.monthly_cap_eur', 900)
            ->set('data.features', ['site_text' => 'claude-opus-5-5', 'translation' => 'claude-opus-5-5'])
            ->set('data.allowed_sources', ['0.0.0.0/0'])
            ->call('save')
            ->assertHasNoFormErrors();

        $customer->refresh();
        $this->assertSame('Ouvert depuis 1998', $customer->allowed_facts);
        $this->assertSame('5.00', $customer->monthly_cap_eur);
        $this->assertSame(['site_text' => 'claude-haiku-5-5'], $customer->features);
        $this->assertNull($customer->allowed_sources);
    }

    public function test_agency_limits_the_token_to_addresses_and_domains(): void
    {
        $this->actingAsRole(Role::SuperAdmin);
        $customer = AiCustomer::factory()->create(['name' => 'Private VTC']);

        Livewire::test(EditAiCustomer::class, ['record' => $customer->getRouteKey()])
            ->fillForm(['allowed_sources' => ['51.159.29.181', ' Private-VTC.com ', '2001:db8::/32', '51.159.29.181']])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['51.159.29.181', 'private-vtc.com', '2001:db8::/32'], $customer->refresh()->allowed_sources);
        $this->assertSame(['allowed_sources' => ['51.159.29.181', 'private-vtc.com', '2001:db8::/32']], AiConnectionLog::query()->sole()->details);

        Livewire::test(EditAiCustomer::class, ['record' => $customer->getRouteKey()])
            ->fillForm(['allowed_sources' => ['51.159.29.999']])
            ->call('save')
            ->assertHasFormErrors(['allowed_sources.0']);

        Livewire::test(EditAiCustomer::class, ['record' => $customer->getRouteKey()])
            ->fillForm(['allowed_sources' => []])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($customer->refresh()->allowed_sources);
    }

    public function test_service_refuses_an_invalid_source(): void
    {
        $agency = $this->actingAsRole(Role::SuperAdmin);
        $customer = AiCustomer::factory()->create();

        foreach (['51.159.29.181/33', 'localhost', 'http://private-vtc.com', '*.private-vtc.com'] as $source) {
            try {
                app(AiCustomerService::class)->update($agency, $customer, ['allowed_sources' => [$source]]);
                $this->fail("« {$source} » should have been refused.");
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('Adresse IP ou domaine invalide', $exception->getMessage());
            }
        }

        $this->assertNull($customer->refresh()->allowed_sources);
    }

    public function test_internal_customer_has_no_address_restriction_field(): void
    {
        $this->actingAsRole(Role::SuperAdmin);

        Livewire::test(EditAiCustomer::class, ['record' => AiCustomer::internal()->getRouteKey()])
            ->assertDontSee('Adresses IP et domaines autorisés');
    }

    public function test_admin_cannot_create_a_customer(): void
    {
        $this->actingAsRole(Role::Admin);

        $this->get(AiCustomerResource::getUrl('create'))->assertForbidden();
    }

    public function test_editor_cannot_see_the_customers(): void
    {
        $this->actingAsRole(Role::Editor);

        $this->get(AiCustomerResource::getUrl('index'))->assertForbidden();
    }

    public function test_list_shows_each_customer_spending_against_its_cap(): void
    {
        $this->actingAsRole(Role::Admin);
        $customer = AiCustomer::factory()->create(['name' => 'Brasserie du Port', 'monthly_cap_eur' => 4]);
        AiCall::factory()->forCustomer($customer)->costing(1.5)->create();

        Livewire::test(ListAiCustomers::class)
            ->assertCanSeeTableRecords([$customer, AiCustomer::internal()])
            ->assertSee('Brasserie du Port')
            ->assertSee('1,50 € / 4,00 €');
    }

    public function test_model_removed_from_the_price_grid_must_be_replaced_before_saving(): void
    {
        $this->actingAsRole(Role::SuperAdmin);
        $customer = AiCustomer::factory()->create(['features' => ['site_text' => 'claude-ancien-modele'], 'monthly_cap_eur' => 5]);

        Livewire::test(EditAiCustomer::class, ['record' => $customer->getRouteKey()])
            ->fillForm(['monthly_cap_eur' => 8])
            ->call('save')
            ->assertHasFormErrors(['features.site_text']);

        $this->assertSame('5.00', $customer->fresh()->monthly_cap_eur);
        $this->assertNull($customer->modelFor('site_text'));
    }

    public function test_customer_cannot_be_deleted(): void
    {
        $this->expectException(LogicException::class);

        AiCustomer::factory()->create()->delete();
    }
}
