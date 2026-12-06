<?php

namespace Tests\Feature\Admin;

use App\Enums\AiCallStatus;
use App\Enums\Role;
use App\Filament\Pages\AiUsage;
use App\Filament\Widgets\AiDailySpendingChart;
use App\Models\AiCall;
use App\Models\AiConnection;
use App\Models\AiCustomer;
use App\Services\Ai\AiUsageReport;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Paramètres › Suivi IA (App\Filament\Pages\AiUsage).
 */
class AiUsagePageTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-15 12:00:00');
    }

    public function test_editor_cannot_open_the_page(): void
    {
        $this->actingAsRole(Role::Editor);

        $this->get(AiUsage::getUrl())->assertForbidden();
    }

    public function test_admin_sees_each_customer_spending_requests_and_alerts(): void
    {
        $this->actingAsRole(Role::Admin);
        AiConnection::factory()->globalCap(20.0)->create();
        $lavoir = AiCustomer::factory()->create(['name' => 'Restaurant Le Lavoir', 'monthly_cap_eur' => 5, 'alert_threshold' => 0.8]);
        $port = AiCustomer::factory()->create(['name' => 'Brasserie du Port', 'monthly_cap_eur' => 10]);
        AiCustomer::factory()->suspended()->create(['name' => 'Ancien client sans demande']);

        AiCall::factory()->forCustomer($lavoir)->costing(3.0)->create(['feature' => 'translation']);
        AiCall::factory()->forCustomer($lavoir)->costing(1.25)->create(['feature' => 'review_reply']);
        AiCall::factory()->forCustomer($lavoir)->costing(0)->create(['feature' => 'review_reply', 'status' => AiCallStatus::Failed, 'error_message' => 'Overloaded']);
        AiCall::factory()->forCustomer($port)->costing(0.5)->create(['feature' => 'social_post', 'status' => AiCallStatus::Refused]);
        AiCall::factory()->forCustomer($port)->costing(9.0)->create(['feature' => 'social_post', 'created_at' => '2026-11-20 10:00:00']);

        $this->get(AiUsage::getUrl())->assertOk();

        Livewire::test(AiUsage::class)
            ->assertSeeInOrder(['Restaurant Le Lavoir', '4,25 € / 5,00 €', 'Seuil d’alerte atteint', 'Traductions : 3,00 €', 'Réponses aux avis : 1,25 €'])
            ->assertSee('Brasserie du Port')
            ->assertSee('0,50 € / 10,00 €')
            ->assertDontSee('Ancien client sans demande')
            ->assertSee('4,75 €')
            ->assertSee('sur 20,00 € de plafond global')
            ->assertSee('Overloaded');
    }

    public function test_another_month_can_be_chosen(): void
    {
        $this->actingAsRole(Role::Admin);
        AiConnection::factory()->create();
        $port = AiCustomer::factory()->create(['name' => 'Brasserie du Port']);
        AiCall::factory()->forCustomer($port)->costing(9.0)->create(['created_at' => '2026-11-20 10:00:00']);

        Livewire::test(AiUsage::class)
            ->assertDontSee('9,00 €')
            ->set('month', '2026-11')
            ->assertSee('9,00 €')
            ->assertSee('Les plafonds affichés sont les plafonds actuels.')
            ->set('month', '1999-01')
            ->assertSet('month', '2026-12');
    }

    public function test_month_follows_the_paris_calendar(): void
    {
        $report = app(AiUsageReport::class);
        AiCall::factory()->costing(1.0)->create(['created_at' => '2026-11-30 23:30:00']);

        $this->assertSame(1.0, $report->totals('2026-12')['spent']);
        $this->assertSame(0.0, $report->totals('2026-11')['spent']);
    }

    public function test_daily_spending_covers_every_day_of_the_month(): void
    {
        AiCall::factory()->costing(1.5)->create(['created_at' => '2026-12-03 09:00:00']);
        AiCall::factory()->costing(0.5)->create(['created_at' => '2026-12-03 18:00:00']);

        $series = app(AiUsageReport::class)->dailySpending('2026-12');

        $this->assertCount(31, $series['labels']);
        $this->assertSame('03/12', $series['labels'][2]);
        $this->assertSame(2.0, $series['values'][2]);
        $this->assertSame(0.0, $series['values'][0]);
    }

    public function test_daily_chart_follows_the_month_of_the_page(): void
    {
        $this->actingAsRole(Role::Admin);

        Livewire::test(AiDailySpendingChart::class, ['month' => '2026-11'])
            ->assertOk()
            ->assertSee('Dépense par jour');
    }

    public function test_export_gives_the_month_per_customer_function_and_model(): void
    {
        $this->actingAsRole(Role::Admin);
        $lavoir = AiCustomer::factory()->create(['name' => '=Lavoir']);
        $homonym = AiCustomer::factory()->businessType('private_driver')->create(['name' => '=Lavoir']);
        AiCall::factory()->forCustomer($homonym)->costing(0.5)->create(['feature' => 'translation']);
        AiCall::factory()->forCustomer($lavoir)->pending()->costing(0.4)->create(['feature' => 'translation', 'input_tokens' => 0, 'output_tokens' => 0]);
        AiCall::factory()->forCustomer($lavoir)->costing(1.5)->create(['feature' => 'translation', 'input_tokens' => 100, 'output_tokens' => 50]);
        AiCall::factory()->forCustomer($lavoir)->costing(0.25)->create(['feature' => 'translation', 'input_tokens' => 10, 'output_tokens' => 5, 'status' => AiCallStatus::Refused]);
        AiCall::factory()->forCustomer($lavoir)->costing(7.0)->create(['feature' => 'translation', 'created_at' => '2026-11-02 10:00:00']);

        $csv = app(AiUsageReport::class)->download('2026-12')->getCallback();
        ob_start();
        $csv();
        $content = (string) ob_get_clean();

        $lines = explode("\n", trim(substr($content, 3)));
        $this->assertSame('Mois;Client;Type;Fonction;Modèle;Demandes;Réussies;Refusées;Erreurs;"En cours";"Tokens en entrée";"Tokens en sortie";"Coût réel (€)";"Réservé en cours (€)"', $lines[0]);
        // Two customers with the same name stay on two lines.
        $this->assertEqualsCanonicalizing([
            "2026-12;'=Lavoir;Restaurant;Traductions;claude-haiku-5-5;3;1;1;0;1;110;55;1,7500;0,4000",
            "2026-12;'=Lavoir;\"Chauffeur privé (VTC)\";Traductions;claude-haiku-5-5;1;1;0;0;0;1200;300;0,5000;0,0000",
        ], array_slice($lines, 1));
    }

    public function test_spending_is_summed_per_business_type(): void
    {
        $this->actingAsRole(Role::Admin);
        AiConnection::factory()->create();
        $lavoir = AiCustomer::factory()->create(['name' => 'Le Lavoir']);
        $port = AiCustomer::factory()->create(['name' => 'Brasserie du Port']);
        $vtc = AiCustomer::factory()->businessType('private_driver')->create(['name' => 'Private VTC']);
        AiCall::factory()->forCustomer($lavoir)->costing(1.0)->create();
        AiCall::factory()->forCustomer($port)->costing(2.0)->create();
        AiCall::factory()->forCustomer($vtc)->costing(0.5)->create();

        Livewire::test(AiUsage::class)
            ->assertSee('Par type de client')
            ->assertSeeInOrder(['Par type de client', 'Restaurant', '2', '2', '3,00 €', 'Chauffeur privé (VTC)', '1', '1', '0,50 €', 'Agence de communication', 'Par client'])
            ->assertSeeInOrder(['Private VTC', 'Chauffeur privé (VTC)', '0,50 €']);
    }

    public function test_page_shows_the_daily_chart(): void
    {
        $this->actingAsRole(Role::Admin);

        Livewire::test(AiUsage::class)->assertSeeLivewire(AiDailySpendingChart::class);
    }

    public function test_rights_are_checked_again_on_every_request(): void
    {
        $admin = $this->actingAsRole(Role::Admin);
        $page = Livewire::test(AiUsage::class);
        $chart = Livewire::test(AiDailySpendingChart::class, ['month' => '2026-12']);

        $admin->syncRoles([Role::Editor->value]);
        $admin->unsetRelation('roles')->unsetRelation('permissions');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $page->call('mountAction', 'export')->assertForbidden();
        $chart->call('$refresh')->assertForbidden();
    }

    public function test_export_action_downloads_the_chosen_month(): void
    {
        $this->actingAsRole(Role::Admin);

        Livewire::test(AiUsage::class)
            ->set('month', '2026-11')
            ->callAction('export')
            ->assertFileDownloaded('consommation-ia-2026-11.csv');
    }
}
