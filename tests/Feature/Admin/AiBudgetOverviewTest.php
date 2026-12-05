<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Filament\Widgets\AiBudgetOverview;
use App\Models\AiCall;
use App\Models\AiConnection;
use App\Models\AiCustomer;
use Filament\Pages\Dashboard;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AiBudgetOverviewTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_shows_every_customer_spending_this_month_against_the_global_cap(): void
    {
        AiConnection::factory()->globalCap(2.0)->create();
        $this->actingAsRole(Role::Admin);
        $this->travelTo('2026-11-20 10:00:00');
        AiCall::factory()->costing(1.00)->create();
        $this->travelTo('2026-12-10 10:00:00');
        AiCall::factory()->costing(0.30)->create();
        AiCall::factory()->pending()->forCustomer(AiCustomer::factory()->create())->costing(0.20)->create();

        Livewire::test(AiBudgetOverview::class)
            ->assertSee('IA : 0,50 € sur 2,00 € ce mois')
            ->assertSee('aria-valuenow="25"', false)
            ->assertDontSee('seuil d’alerte')
            ->assertDontSee('Budget IA épuisé');
    }

    public function test_warns_once_the_alert_threshold_is_reached(): void
    {
        AiConnection::factory()->globalCap(2.0)->create();
        $this->actingAsRole(Role::Admin);
        AiCall::factory()->costing(1.60)->create();

        Livewire::test(AiBudgetOverview::class)
            ->assertSee('Attention : le seuil d’alerte du budget IA est atteint.')
            ->assertDontSee('Budget IA épuisé');
    }

    public function test_says_when_the_budget_is_used_up(): void
    {
        AiConnection::factory()->globalCap(2.0)->create();
        $this->actingAsRole(Role::Admin);
        AiCall::factory()->costing(2.00)->create();

        Livewire::test(AiBudgetOverview::class)
            ->assertSee('Budget IA épuisé : aucune nouvelle demande n’est possible avant le mois prochain.')
            ->assertSee('aria-valuenow="100"', false);
    }

    public function test_dashboard_shows_the_indicator_to_administrators_once_connected(): void
    {
        AiConnection::factory()->globalCap(2.0)->create();
        $this->actingAsRole(Role::Admin);

        $this->get(Dashboard::getUrl())->assertOk()->assertSeeLivewire(AiBudgetOverview::class);
    }

    public function test_indicator_is_hidden_while_the_site_is_not_connected(): void
    {
        AiConnection::factory()->withoutApiKey()->withoutClientsApiKey()->create();
        $this->actingAsRole(Role::SuperAdmin);

        $this->get(Dashboard::getUrl())->assertOk()->assertDontSeeLivewire(AiBudgetOverview::class);
    }

    public function test_indicator_is_hidden_from_editors(): void
    {
        AiConnection::factory()->globalCap(2.0)->create();
        $this->actingAsRole(Role::Editor);

        $this->get(Dashboard::getUrl())->assertOk()->assertDontSeeLivewire(AiBudgetOverview::class);
    }
}
