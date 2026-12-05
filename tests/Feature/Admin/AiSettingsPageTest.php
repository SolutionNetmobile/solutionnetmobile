<?php

namespace Tests\Feature\Admin;

use App\Enums\AiConnectionChange;
use App\Enums\Role;
use App\Filament\Pages\ManageAi;
use App\Models\AiConnection;
use App\Models\AiConnectionLog;
use Database\Factories\AiConnectionFactory;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Paramètres › IA (App\Filament\Pages\ManageAi).
 */
class AiSettingsPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_agency_connects_the_site_with_a_sheet_and_an_encrypted_key(): void
    {
        $agency = $this->actingAsRole(Role::SuperAdmin);

        Livewire::test(ManageAi::class)
            ->fillForm([
                'sheet' => json_encode(AiConnectionFactory::validSheet()),
                'api_key' => self::fakeKey('a'),
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $connection = AiConnection::query()->sole();
        $this->assertTrue($connection->isConnected());
        $this->assertSame(2.0, $connection->connectionSheet()->monthlyCapEur);

        $storedKey = DB::table('ai_connections')->value('api_key');
        $this->assertNotSame(self::fakeKey('a'), $storedKey);
        $this->assertSame(self::fakeKey('a'), Crypt::decryptString($storedKey));

        $this->assertSame(
            [AiConnectionChange::SheetUpdated, AiConnectionChange::ApiKeyReplaced],
            AiConnectionLog::query()->orderBy('id')->get()->pluck('change')->all(),
        );
        $this->assertSame(2, AiConnectionLog::query()->where('user_id', $agency->id)->count());
        $this->assertStringNotContainsString(self::fakeKey('a'), AiConnectionLog::query()->get()->toJson());
    }

    public function test_api_key_is_never_shown_again(): void
    {
        AiConnection::factory()->create(['api_key' => self::fakeKey('a')]);
        $this->actingAsRole(Role::SuperAdmin);

        $this->get(ManageAi::getUrl())
            ->assertOk()
            ->assertSee('Clé enregistrée — laisser vide pour la conserver')
            ->assertDontSee(self::fakeKey('a'));

        Livewire::test(ManageAi::class)->assertSchemaStateSet(['api_key' => null]);
    }

    public function test_empty_key_field_keeps_the_current_key(): void
    {
        AiConnection::factory()->create(['api_key' => self::fakeKey('a')]);
        $this->actingAsRole(Role::SuperAdmin);

        Livewire::test(ManageAi::class)
            ->fillForm(['api_key' => null, 'tone_charter' => 'Ton chaleureux.'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(self::fakeKey('a'), AiConnection::query()->sole()->api_key);
        $this->assertSame(0, AiConnectionLog::query()->count());
    }

    public function test_unchanged_sheet_is_not_logged_again(): void
    {
        AiConnection::factory()->create();
        $this->actingAsRole(Role::SuperAdmin);

        Livewire::test(ManageAi::class)->call('save')->assertHasNoFormErrors();

        $this->assertSame(0, AiConnectionLog::query()->count());
    }

    public function test_invalid_sheet_is_refused_as_a_whole_with_a_french_message(): void
    {
        $this->actingAsRole(Role::SuperAdmin);

        Livewire::test(ManageAi::class)
            ->fillForm([
                'sheet' => json_encode(AiConnectionFactory::validSheet(['workspace_id' => 'ws_123'])),
                'api_key' => self::fakeKey('a'),
            ])
            ->call('save')
            ->assertHasFormErrors(['sheet'])
            ->assertSee('Fiche refusée : Le champ « workspace_id » doit commencer par « wrkspc_ ».');

        $this->assertSame(0, AiConnection::query()->count());
        $this->assertSame(0, AiConnectionLog::query()->count());
    }

    public function test_key_with_a_wrong_format_is_refused(): void
    {
        $this->actingAsRole(Role::SuperAdmin);

        Livewire::test(ManageAi::class)
            ->fillForm(['api_key' => implode('-', ['sk', 'ant', 'admin']).'-'.str_repeat('b', 30)])
            ->call('save')
            ->assertHasFormErrors(['api_key']);

        $this->assertSame(0, AiConnectionLog::query()->count());
    }

    public function test_cleared_sheet_disconnects_the_site(): void
    {
        AiConnection::factory()->create();
        $this->actingAsRole(Role::SuperAdmin);

        Livewire::test(ManageAi::class)
            ->fillForm(['sheet' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse(AiConnection::query()->sole()->isConnected());
        $this->assertSame(AiConnectionChange::SheetRemoved, AiConnectionLog::query()->sole()->change);
    }

    public function test_admin_sees_the_connection_read_only_and_cannot_change_it(): void
    {
        AiConnection::factory()->create(['api_key' => self::fakeKey('a')]);
        $this->actingAsRole(Role::Admin);

        Livewire::test(ManageAi::class)
            ->assertFormFieldDisabled('sheet')
            ->assertFormFieldDisabled('api_key')
            ->set('data.sheet', json_encode(AiConnectionFactory::validSheet(['monthly_cap_eur' => 900])))
            ->set('data.api_key', self::fakeKey('z'))
            ->call('save');

        $connection = AiConnection::query()->sole();
        $this->assertSame(2.0, $connection->connectionSheet()->monthlyCapEur);
        $this->assertSame(self::fakeKey('a'), $connection->api_key);
        $this->assertSame(0, AiConnectionLog::query()->count());
    }

    public function test_admin_completes_the_editorial_settings(): void
    {
        AiConnection::factory()->create();
        $this->actingAsRole(Role::Admin);

        Livewire::test(ManageAi::class)
            ->fillForm([
                'tone_charter' => 'Phrases courtes.',
                'allowed_facts' => "Agence fondée en 2015\nBasée à Lyon",
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $connection = AiConnection::query()->sole();
        $this->assertSame('Phrases courtes.', $connection->tone_charter);
        $this->assertSame("Agence fondée en 2015\nBasée à Lyon", $connection->allowed_facts);
    }

    public function test_editor_cannot_open_the_ai_settings(): void
    {
        $this->actingAsRole(Role::Editor);

        $this->get(ManageAi::getUrl())->assertForbidden();
    }

    public function test_summary_shows_cap_models_and_issue_date(): void
    {
        AiConnection::factory()->create();
        $this->actingAsRole(Role::Admin);

        $this->get(ManageAi::getUrl())
            ->assertOk()
            ->assertSee('Raccordé')
            ->assertSee('2,00')
            ->assertSee('Référencement (balise title et meta description) : claude-haiku-5-5')
            ->assertSee('05/12/2026 à 10:00');
    }

    /**
     * Fake key built at runtime: a literal key-shaped string in a file can be
     * quarantined by the antivirus.
     */
    private static function fakeKey(string $filler): string
    {
        return implode('-', ['sk', 'ant', 'test']).'-'.str_repeat($filler, 32);
    }
}
