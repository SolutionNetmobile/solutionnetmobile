<?php

namespace Tests\Feature\Services\Ai;

use App\Enums\AiCallStatus;
use App\Models\AiCall;
use App\Models\AiConnection;
use App\Models\Prestation;
use App\Models\User;
use App\Services\Ai\AiBudget;
use App\Services\Ai\AiBudgetExceeded;
use App\Services\Ai\TokenUsage;
use Database\Factories\AiConnectionFactory;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use LogicException;
use Tests\TestCase;

class AiBudgetTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_call_within_budget_reserves_its_maximum_cost_as_a_pending_row(): void
    {
        $this->connectWithOpus(capEur: 2.0);
        $user = User::factory()->create();
        $prestation = Prestation::factory()->create();

        // 10 000 tokens at $5 + 2 000 at $20 = $0.09, ×0.92 = 0.0828 €
        $call = app(AiBudget::class)->reserve($user, 'seo', $prestation, 10_000, 2_000, attempts: 1);

        $call->refresh();
        $this->assertSame(AiCallStatus::Pending, $call->status);
        $this->assertSame('claude-opus-5-5', $call->model);
        $this->assertSame('0.090000', $call->cost_usd);
        $this->assertSame('0.082800', $call->cost_eur);
        $this->assertTrue($call->subject->is($prestation));
        $this->assertTrue($call->user->is($user));
    }

    public function test_call_that_could_exceed_the_remaining_budget_is_refused_before_any_row(): void
    {
        $this->connectWithOpus(capEur: 1.0);
        AiCall::factory()->costing(0.95)->create();

        try {
            app(AiBudget::class)->reserve(null, 'seo', null, 10_000, 2_000, attempts: 1);
            $this->fail('The call should have been refused.');
        } catch (AiBudgetExceeded $exception) {
            $this->assertSame('Budget IA du mois insuffisant : il reste 0,05 € et cette demande peut coûter jusqu’à 0,08 €.', $exception->getMessage());
        }

        $this->assertSame(1, AiCall::query()->count());
    }

    public function test_pending_rows_keep_counting_for_their_maximum(): void
    {
        $this->connectWithOpus(capEur: 0.1);
        $budget = app(AiBudget::class);

        $budget->reserve(null, 'seo', null, 10_000, 2_000, attempts: 1);

        $this->expectException(AiBudgetExceeded::class);
        $budget->reserve(null, 'seo', null, 10_000, 2_000, attempts: 1);
    }

    public function test_previous_month_spending_is_ignored(): void
    {
        $this->connectWithOpus(capEur: 1.0);

        // 30 November 22:30 UTC is still November in Paris; 23:30 UTC is already December.
        $this->travelTo('2026-11-30 22:30:00');
        AiCall::factory()->costing(0.90)->create();
        $this->travelTo('2026-11-30 23:30:00');
        AiCall::factory()->costing(0.05)->create();
        $this->travelTo('2026-12-15 12:00:00');

        $this->assertSame(0.05, app(AiBudget::class)->spentThisMonthEur());
        $this->assertSame(AiCallStatus::Pending, app(AiBudget::class)->reserve(null, 'seo', null, 10_000, 2_000, attempts: 1)->status);
    }

    public function test_site_without_sheet_has_a_zero_cap(): void
    {
        AiConnection::factory()->withoutSheet()->create();

        $this->expectExceptionMessage('L’IA n’est pas raccordée : aucune demande n’est possible.');

        app(AiBudget::class)->reserve(null, 'seo', null, 10, 10, attempts: 1);
    }

    public function test_site_without_api_key_cannot_call(): void
    {
        AiConnection::factory()->withoutApiKey()->create();

        $this->expectException(AiBudgetExceeded::class);

        app(AiBudget::class)->reserve(null, 'seo', null, 10, 10, attempts: 1);
    }

    public function test_real_cost_replaces_the_reservation(): void
    {
        $this->connectWithOpus(capEur: 2.0);
        $budget = app(AiBudget::class);
        $call = $budget->reserve(null, 'seo', null, 10_000, 2_000, attempts: 1);

        $budget->settle($call, AiCallStatus::Succeeded, new TokenUsage(inputTokens: 1_000, outputTokens: 500, cacheReadTokens: 2_000, cacheWriteTokens: 400));

        $call->refresh();
        $this->assertSame(AiCallStatus::Succeeded, $call->status);
        $this->assertSame([1_000, 500, 2_000, 400], [$call->input_tokens, $call->output_tokens, $call->cache_read_tokens, $call->cache_write_tokens]);
        $this->assertSame('0.016400', $call->cost_usd);
        $this->assertSame('0.015088', $call->cost_eur);
        $this->assertSame(0.015088, $budget->spentThisMonthEur());
    }

    public function test_api_error_releases_the_reservation(): void
    {
        $this->connectWithOpus(capEur: 2.0);
        $budget = app(AiBudget::class);
        $call = $budget->reserve(null, 'seo', null, 10_000, 2_000, attempts: 1);

        $budget->release($call, 'overloaded_error');

        $call->refresh();
        $this->assertSame(AiCallStatus::Failed, $call->status);
        $this->assertSame('0.000000', $call->cost_eur);
        $this->assertSame('overloaded_error', $call->error_message);
        $this->assertSame(0.0, $budget->spentThisMonthEur());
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

    private function connectWithOpus(float $capEur): void
    {
        AiConnection::factory()->create([
            'sheet' => AiConnectionFactory::validSheet([
                'monthly_cap_eur' => $capEur,
                'models' => ['seo' => 'claude-opus-5-5', 'excerpt' => 'claude-haiku-5-5', 'alt_text' => 'claude-haiku-5-5'],
            ]),
        ]);
    }
}
