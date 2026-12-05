<?php

namespace Tests\Feature\Services\Ai;

use App\Enums\AiCallStatus;
use App\Models\AiCall;
use App\Models\AiConnection;
use App\Models\AiCustomer;
use App\Models\Prestation;
use App\Models\User;
use App\Services\Ai\AiBudget;
use App\Services\Ai\AiBudgetExceeded;
use App\Services\Ai\AiConcurrencyLimitReached;
use App\Services\Ai\TokenUsage;
use Database\Factories\AiCustomerFactory;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use LogicException;
use Tests\TestCase;

class AiBudgetTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_call_within_budget_reserves_its_maximum_cost_as_a_pending_row(): void
    {
        AiConnection::factory()->create();
        $customer = $this->customerOnOpus(capEur: 2.0);
        $user = User::factory()->create();
        $prestation = Prestation::factory()->create();

        // 10 000 tokens at $5 + 2 000 at $20 = $0.09, ×0.92 = 0.0828 €
        $call = app(AiBudget::class)->reserve($customer, $user, 'site_text', $prestation, 10_000, 2_000, attempts: 1);

        $call->refresh();
        $this->assertSame(AiCallStatus::Pending, $call->status);
        $this->assertTrue($call->customer->is($customer));
        $this->assertSame('claude-opus-5-5', $call->model);
        $this->assertSame('0.090000', $call->cost_usd);
        $this->assertSame('0.082800', $call->cost_eur);
        $this->assertTrue($call->subject->is($prestation));
        $this->assertTrue($call->user->is($user));
    }

    public function test_call_that_could_exceed_the_customer_budget_is_refused_before_any_row(): void
    {
        AiConnection::factory()->create();
        $customer = $this->customerOnOpus(capEur: 1.0);
        AiCall::factory()->forCustomer($customer)->costing(0.95)->create();

        try {
            app(AiBudget::class)->reserve($customer, null, 'site_text', null, 10_000, 2_000, attempts: 1);
            $this->fail('The call should have been refused.');
        } catch (AiBudgetExceeded $exception) {
            $this->assertSame('Budget IA du mois insuffisant : il reste 0,05 € et cette demande peut coûter jusqu’à 0,08 €.', $exception->getMessage());
        }

        $this->assertSame(1, AiCall::query()->count());
    }

    public function test_other_customers_spending_does_not_count_against_a_customer(): void
    {
        AiConnection::factory()->create();
        $customer = $this->customerOnOpus(capEur: 1.0);
        AiCall::factory()->forCustomer(AiCustomer::factory()->create())->costing(5.0)->create();

        $call = app(AiBudget::class)->reserve($customer, null, 'site_text', null, 10_000, 2_000, attempts: 1);

        $this->assertSame(AiCallStatus::Pending, $call->status);
    }

    public function test_global_cap_covers_every_customer(): void
    {
        AiConnection::factory()->globalCap(1.0)->create();
        $customer = $this->customerOnOpus(capEur: 10.0);
        AiCall::factory()->forCustomer(AiCustomer::factory()->create())->costing(0.95)->create();

        $this->expectExceptionMessage('Le service IA a atteint sa limite mensuelle. Réessayez le mois prochain ou contactez Netmobile.');

        app(AiBudget::class)->reserve($customer, null, 'site_text', null, 10_000, 2_000, attempts: 1);
    }

    public function test_pending_rows_keep_counting_for_their_maximum(): void
    {
        AiConnection::factory()->create();
        $customer = $this->customerOnOpus(capEur: 0.1);
        $budget = app(AiBudget::class);

        $budget->reserve($customer, null, 'site_text', null, 10_000, 2_000, attempts: 1);

        $this->expectException(AiBudgetExceeded::class);
        $budget->reserve($customer, null, 'site_text', null, 10_000, 2_000, attempts: 1);
    }

    public function test_previous_month_spending_is_ignored(): void
    {
        AiConnection::factory()->create();
        $customer = $this->customerOnOpus(capEur: 1.0);

        // 30 November 22:30 UTC is still November in Paris; 23:30 UTC is already December.
        $this->travelTo('2026-11-30 22:30:00');
        AiCall::factory()->forCustomer($customer)->costing(0.90)->create();
        $this->travelTo('2026-11-30 23:30:00');
        AiCall::factory()->forCustomer($customer)->costing(0.05)->create();
        $this->travelTo('2026-12-15 12:00:00');

        $this->assertSame(0.05, app(AiBudget::class)->spentThisMonthEur($customer));
        $this->assertSame(AiCallStatus::Pending, app(AiBudget::class)->reserve($customer, null, 'site_text', null, 10_000, 2_000, attempts: 1)->status);
    }

    public function test_suspended_customer_is_refused(): void
    {
        AiConnection::factory()->create();
        $customer = AiCustomer::factory()->suspended()->create();

        $this->expectExceptionMessage('L’accès à l’IA est suspendu pour ce compte. Contactez Netmobile.');

        app(AiBudget::class)->reserve($customer, null, 'site_text', null, 10, 10, attempts: 1);
    }

    public function test_feature_not_granted_or_meant_for_the_agency_site_is_refused(): void
    {
        AiConnection::factory()->create();
        $customer = AiCustomer::factory()->create(['features' => ['site_text' => 'claude-haiku-5-5', 'seo' => 'claude-haiku-5-5']]);

        foreach (['review_reply', 'seo'] as $feature) {
            try {
                app(AiBudget::class)->reserve($customer, null, $feature, null, 10, 10, attempts: 1);
                $this->fail("{$feature} should have been refused.");
            } catch (AiBudgetExceeded $exception) {
                $this->assertSame('Cette fonction IA n’est pas incluse dans votre formule.', $exception->getMessage());
            }
        }

        $this->assertSame(0, AiCall::query()->count());
    }

    public function test_each_customer_kind_needs_its_own_organization_key(): void
    {
        AiConnection::factory()->withoutClientsApiKey()->create();
        $internal = AiCustomerFactory::readyInternal();
        $customer = AiCustomer::factory()->create();

        $this->assertSame(AiCallStatus::Pending, app(AiBudget::class)->reserve($internal, null, 'seo', null, 10, 10, attempts: 1)->status);

        $this->expectExceptionMessage('L’IA n’est pas raccordée : aucune demande n’est possible.');
        app(AiBudget::class)->reserve($customer, null, 'site_text', null, 10, 10, attempts: 1);
    }

    public function test_without_account_nothing_can_be_called(): void
    {
        $this->expectException(AiBudgetExceeded::class);

        app(AiBudget::class)->reserve(AiCustomer::factory()->create(), null, 'site_text', null, 10, 10, attempts: 1);
    }

    public function test_real_cost_replaces_the_reservation(): void
    {
        AiConnection::factory()->create();
        $customer = $this->customerOnOpus(capEur: 2.0);
        $budget = app(AiBudget::class);
        $call = $budget->reserve($customer, null, 'site_text', null, 10_000, 2_000, attempts: 1);

        $budget->settle($call, AiCallStatus::Succeeded, new TokenUsage(inputTokens: 1_000, outputTokens: 500, cacheReadTokens: 2_000, cacheWriteTokens: 400));

        $call->refresh();
        $this->assertSame(AiCallStatus::Succeeded, $call->status);
        $this->assertSame([1_000, 500, 2_000, 400], [$call->input_tokens, $call->output_tokens, $call->cache_read_tokens, $call->cache_write_tokens]);
        $this->assertSame('0.016400', $call->cost_usd);
        $this->assertSame('0.015088', $call->cost_eur);
        $this->assertSame(0.015088, $budget->spentThisMonthEur($customer));
    }

    public function test_api_error_releases_the_reservation(): void
    {
        AiConnection::factory()->create();
        $customer = $this->customerOnOpus(capEur: 2.0);
        $budget = app(AiBudget::class);
        $call = $budget->reserve($customer, null, 'site_text', null, 10_000, 2_000, attempts: 1);

        $budget->release($call, 'overloaded_error');

        $call->refresh();
        $this->assertSame(AiCallStatus::Failed, $call->status);
        $this->assertSame('0.000000', $call->cost_eur);
        $this->assertSame('overloaded_error', $call->error_message);
        $this->assertSame(0.0, $budget->spentThisMonthEur());
    }

    public function test_spending_is_reported_per_customer(): void
    {
        $customer = AiCustomer::factory()->create();
        AiCall::factory()->forCustomer($customer)->costing(0.30)->create();
        AiCall::factory()->forCustomer($customer)->costing(0.20)->create();
        AiCall::factory()->costing(0.10)->create();

        $spent = app(AiBudget::class)->spentThisMonthByCustomer();

        $this->assertSame(0.5, $spent[$customer->id]);
        $this->assertSame(0.1, $spent[AiCustomer::internal()->id]);
    }

    public function test_customer_cannot_exceed_its_calls_in_progress(): void
    {
        AiConnection::factory()->create();
        config(['ai.concurrency.per_customer' => 2, 'ai.concurrency.global' => 10]);
        $customer = AiCustomer::factory()->create();
        $other = AiCustomer::factory()->create();
        $budget = app(AiBudget::class);

        $budget->reserve($customer, null, 'site_text', null, 10, 10, attempts: 1);
        $budget->reserve($customer, null, 'site_text', null, 10, 10, attempts: 1);

        try {
            $budget->reserve($customer, null, 'site_text', null, 10, 10, attempts: 1);
            $this->fail('A third call in progress should have been refused.');
        } catch (AiConcurrencyLimitReached $exception) {
            $this->assertSame('Trop de demandes IA sont déjà en cours pour ce compte. Réessayez dans un instant.', $exception->getMessage());
        }

        $this->assertSame(AiCallStatus::Pending, $budget->reserve($other, null, 'site_text', null, 10, 10, attempts: 1)->status);
        $this->assertSame(3, AiCall::query()->count());
    }

    public function test_settled_calls_free_their_place(): void
    {
        AiConnection::factory()->create();
        config(['ai.concurrency.per_customer' => 1]);
        $customer = AiCustomer::factory()->create();
        $budget = app(AiBudget::class);

        $budget->settle($budget->reserve($customer, null, 'site_text', null, 10, 10, attempts: 1), AiCallStatus::Succeeded, new TokenUsage(10, 10));
        $budget->release($budget->reserve($customer, null, 'site_text', null, 10, 10, attempts: 1), 'overloaded_error');

        $this->assertSame(AiCallStatus::Pending, $budget->reserve($customer, null, 'site_text', null, 10, 10, attempts: 1)->status);
    }

    public function test_calls_in_progress_are_limited_overall(): void
    {
        AiConnection::factory()->create();
        config(['ai.concurrency.per_customer' => 5, 'ai.concurrency.global' => 2]);
        $budget = app(AiBudget::class);
        $budget->reserve(AiCustomer::factory()->create(), null, 'site_text', null, 10, 10, attempts: 1);
        $budget->reserve(AiCustomerFactory::readyInternal(), null, 'seo', null, 10, 10, attempts: 1);

        $this->expectExceptionMessage('Le service IA est très sollicité. Réessayez dans un instant.');

        $budget->reserve(AiCustomer::factory()->create(), null, 'site_text', null, 10, 10, attempts: 1);
    }

    public function test_call_left_pending_by_a_dead_process_frees_its_place_but_keeps_its_cost(): void
    {
        AiConnection::factory()->create();
        config(['ai.concurrency.per_customer' => 1, 'ai.concurrency.stale_after_seconds' => 180]);
        $customer = AiCustomer::factory()->cap(1.0)->create();
        $budget = app(AiBudget::class);

        $this->travelTo('2026-12-10 10:00:00');
        AiCall::factory()->forCustomer($customer)->pending()->costing(0.40)->create();

        $this->travelTo('2026-12-10 10:02:00');
        $this->assertSame(1, $budget->callsInProgress($customer));

        $this->travelTo('2026-12-10 10:03:01');
        $this->assertSame(0, $budget->callsInProgress($customer));
        $call = $budget->reserve($customer, null, 'site_text', null, 10, 10, attempts: 1);

        $this->assertSame(AiCallStatus::Pending, $call->status);
        $this->assertGreaterThan(0.40, $budget->spentThisMonthEur($customer));
    }

    public function test_settled_call_cannot_be_modified_or_deleted(): void
    {
        $call = AiCall::factory()->create();

        try {
            $call->update(['cost_eur' => 0]);
            $this->fail('A settled call must not be modified.');
        } catch (LogicException) {
            $this->assertSame('0.000248', $call->fresh()->cost_eur);
        }

        $this->expectException(LogicException::class);
        $call->delete();
    }

    private function customerOnOpus(float $capEur): AiCustomer
    {
        return AiCustomer::factory()->cap($capEur)->create(['features' => ['site_text' => 'claude-opus-5-5']]);
    }
}
