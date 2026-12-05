<?php

namespace Tests\Feature\Admin;

use App\Enums\AiConnectionChange;
use App\Enums\Role;
use App\Filament\Pages\ManageAi;
use App\Models\AiCall;
use App\Models\AiConnection;
use App\Models\AiConnectionLog;
use App\Models\AiCustomer;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Paramètres › IA (App\Filament\Pages\ManageAi): the Netmobile account.
 */
class AiSettingsPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_agency_sets_both_encrypted_keys_the_rate_and_the_global_cap(): void
    {
        $agency = $this->actingAsRole(Role::SuperAdmin);

        Livewire::test(ManageAi::class)
            ->fillForm([
                'api_key' => self::fakeKey('a'),
                'clients_api_key' => self::fakeKey('c'),
                'usd_to_eur' => 0.9,
                'monthly_cap_eur' => 150,
                'alert_threshold' => 0.75,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $account = AiConnection::query()->sole();
        $this->assertSame(['0.9000', '150.00', '0.75'], [$account->usd_to_eur, $account->monthly_cap_eur, $account->alert_threshold]);

        foreach (['api_key' => 'a', 'clients_api_key' => 'c'] as $column => $filler) {
            $stored = DB::table('ai_connections')->value($column);
            $this->assertNotSame(self::fakeKey($filler), $stored);
            $this->assertSame(self::fakeKey($filler), Crypt::decryptString($stored));
        }

        $this->assertSame(
            [AiConnectionChange::AccountUpdated, AiConnectionChange::ApiKeyReplaced, AiConnectionChange::ClientsApiKeyReplaced],
            AiConnectionLog::query()->orderBy('id')->get()->pluck('change')->all(),
        );
        $this->assertSame(3, AiConnectionLog::query()->where('user_id', $agency->id)->count());
        $logs = AiConnectionLog::query()->get()->toJson();
        $this->assertStringNotContainsString(self::fakeKey('a'), $logs);
        $this->assertStringNotContainsString(self::fakeKey('c'), $logs);
    }

    public function test_api_keys_are_never_shown_again(): void
    {
        AiConnection::factory()->create(['api_key' => self::fakeKey('a'), 'clients_api_key' => self::fakeKey('c')]);
        $this->actingAsRole(Role::SuperAdmin);

        $this->get(ManageAi::getUrl())
            ->assertOk()
            ->assertSee('Clé enregistrée — laisser vide pour la conserver')
            ->assertDontSee(self::fakeKey('a'))
            ->assertDontSee(self::fakeKey('c'));

        Livewire::test(ManageAi::class)->assertSchemaStateSet(['api_key' => null, 'clients_api_key' => null]);
    }

    public function test_empty_key_fields_and_unchanged_values_change_nothing(): void
    {
        AiConnection::factory()->create(['api_key' => self::fakeKey('a'), 'clients_api_key' => self::fakeKey('c')]);
        $this->actingAsRole(Role::SuperAdmin);

        Livewire::test(ManageAi::class)
            ->call('save')
            ->assertHasNoFormErrors();

        $account = AiConnection::query()->sole();
        $this->assertSame([self::fakeKey('a'), self::fakeKey('c')], [$account->api_key, $account->clients_api_key]);
        $this->assertSame(0, AiConnectionLog::query()->count());
    }

    public function test_key_with_a_wrong_format_is_refused(): void
    {
        $this->actingAsRole(Role::SuperAdmin);

        Livewire::test(ManageAi::class)
            ->fillForm([
                'api_key' => implode('-', ['sk', 'ant', 'admin']).'-'.str_repeat('b', 30),
                'clients_api_key' => 'cle-inconnue',
            ])
            ->call('save')
            ->assertHasFormErrors(['api_key', 'clients_api_key']);

        $this->assertSame(0, AiConnectionLog::query()->count());
    }

    public function test_out_of_range_rate_is_refused(): void
    {
        $this->actingAsRole(Role::SuperAdmin);

        Livewire::test(ManageAi::class)
            ->fillForm(['usd_to_eur' => 25, 'alert_threshold' => 1.5])
            ->call('save')
            ->assertHasFormErrors(['usd_to_eur', 'alert_threshold']);

        $this->assertSame(0, AiConnection::query()->count());
    }

    public function test_admin_sees_the_account_read_only_and_cannot_change_it(): void
    {
        AiConnection::factory()->create(['api_key' => self::fakeKey('a')]);
        $this->actingAsRole(Role::Admin);

        Livewire::test(ManageAi::class)
            ->assertFormFieldDisabled('api_key')
            ->assertFormFieldDisabled('clients_api_key')
            ->assertFormFieldDisabled('monthly_cap_eur')
            ->set('data.api_key', self::fakeKey('z'))
            ->set('data.monthly_cap_eur', 9000)
            ->call('save')
            ->assertForbidden();

        $account = AiConnection::query()->sole();
        $this->assertSame(self::fakeKey('a'), $account->api_key);
        $this->assertSame('100.00', $account->monthly_cap_eur);
        $this->assertSame(0, AiConnectionLog::query()->count());
    }

    public function test_editor_cannot_open_the_ai_settings(): void
    {
        $this->actingAsRole(Role::Editor);

        $this->get(ManageAi::getUrl())->assertForbidden();
    }

    public function test_summary_shows_spending_against_the_global_cap(): void
    {
        AiConnection::factory()->create();
        AiCustomer::factory()->count(2)->create();
        AiCustomer::factory()->suspended()->create();
        AiCall::factory()->costing(1.25)->create();
        $this->actingAsRole(Role::Admin);

        $this->get(ManageAi::getUrl())
            ->assertOk()
            ->assertSee('1,25 € / 100,00 €', false)
            ->assertSee('Clients de la passerelle actifs')
            ->assertSee('05/12/2026');
    }

    /**
     * Fake key built at runtime: no key-shaped literal in the code.
     */
    private static function fakeKey(string $filler): string
    {
        return implode('-', ['sk', 'ant', 'test']).'-'.str_repeat($filler, 32);
    }
}
