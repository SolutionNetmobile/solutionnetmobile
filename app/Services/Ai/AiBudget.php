<?php

namespace App\Services\Ai;

use App\Enums\AiCallStatus;
use App\Models\AiCall;
use App\Models\AiConnection;
use App\Models\AiCustomer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Monthly cap enforcement, before every call.
 *
 * The maximum cost of a call is reserved (a "pending" registry row) under a
 * single row lock on the Netmobile account, so that concurrent calls cannot
 * overrun the customer's cap nor the global cap, nor the number of calls in
 * progress (each holds a PHP worker for up to two minutes). The real cost replaces the
 * reservation once the API has answered; a row left pending keeps counting
 * for its maximum.
 */
class AiBudget
{
    /**
     * Reserve the maximum cost of a call, or refuse it.
     *
     * @throws AiBudgetExceeded
     */
    public function reserve(AiCustomer $customer, ?User $user, string $feature, ?Model $subject, int $inputTokens, int $maxTokens, int $attempts): AiCall
    {
        return DB::transaction(function () use ($customer, $user, $feature, $subject, $inputTokens, $maxTokens, $attempts): AiCall {
            $account = AiConnection::query()->oldest('id')->lockForUpdate()->first();
            $customer = AiCustomer::query()->findOrFail($customer->getKey());

            if ($account?->apiKeyFor($customer) === null) {
                throw AiBudgetExceeded::notConnected();
            }

            if (! $customer->is_active) {
                throw AiBudgetExceeded::suspended();
            }

            $model = $customer->modelFor($feature);

            if ($model === null) {
                throw AiBudgetExceeded::featureNotGranted();
            }

            $usdToEur = (float) $account->usd_to_eur;
            $maximumUsd = AiCost::maximumUsd(config("ai.prices.{$model}"), $inputTokens, $maxTokens, $attempts);
            $maximumEur = round($maximumUsd * $usdToEur, 6);
            $customerRemainingEur = (float) $customer->monthly_cap_eur - $this->spentThisMonthEur($customer);

            if ($maximumEur > $customerRemainingEur) {
                throw AiBudgetExceeded::forAmounts($customerRemainingEur, $maximumEur);
            }

            if ($maximumEur > (float) $account->monthly_cap_eur - $this->spentThisMonthEur()) {
                throw AiBudgetExceeded::globalCapReached();
            }

            if ($this->callsInProgress($customer) >= (int) config('ai.concurrency.per_customer')) {
                throw AiConcurrencyLimitReached::forCustomer();
            }

            if ($this->callsInProgress() >= (int) config('ai.concurrency.global')) {
                throw AiConcurrencyLimitReached::overall();
            }

            return AiCall::query()->create([
                'ai_customer_id' => $customer->id,
                'user_id' => $user?->id,
                'feature' => $feature,
                'model' => $model,
                'status' => AiCallStatus::Pending,
                'cost_usd' => $maximumUsd,
                'cost_eur' => $maximumEur,
                'usd_to_eur' => $usdToEur,
                'subject_type' => $subject?->getMorphClass(),
                'subject_id' => $subject?->getKey(),
            ]);
        });
    }

    /**
     * Replace the reservation with the real cost of the answer.
     *
     * @param  float  $extraUsd  cost of earlier attempts that may also have been billed
     */
    public function settle(AiCall $call, AiCallStatus $status, TokenUsage $usage, ?string $errorMessage = null, float $extraUsd = 0.0): void
    {
        $costUsd = round(AiCost::actualUsd(config("ai.prices.{$call->model}"), $usage) + $extraUsd, 6);

        $call->update([
            'status' => $status,
            'input_tokens' => $usage->inputTokens,
            'output_tokens' => $usage->outputTokens,
            'cache_read_tokens' => $usage->cacheReadTokens,
            'cache_write_tokens' => $usage->cacheWriteTokens,
            'cost_usd' => $costUsd,
            'cost_eur' => round($costUsd * (float) $call->usd_to_eur, 6),
            'error_message' => $errorMessage,
        ]);
    }

    /**
     * The API answered with an error: nothing was billed, the reservation is released.
     */
    public function release(AiCall $call, string $errorMessage): void
    {
        $call->update([
            'status' => AiCallStatus::Failed,
            'cost_usd' => 0,
            'cost_eur' => 0,
            'error_message' => $errorMessage,
        ]);
    }

    /**
     * Spent (and reserved) this calendar month, in euros: by one customer, or by all.
     */
    public function spentThisMonthEur(?AiCustomer $customer = null): float
    {
        [$start, $end] = $this->currentMonth();

        return round((float) AiCall::query()
            ->when($customer !== null, fn ($query) => $query->where('ai_customer_id', $customer->id))
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->sum('cost_eur'), 6);
    }

    /**
     * Calls in progress, for one customer or overall. A call pending for longer
     * than any request can last belongs to a dead process: it no longer holds
     * a worker (its reservation still counts in the budget).
     */
    public function callsInProgress(?AiCustomer $customer = null): int
    {
        return AiCall::query()
            ->where('status', AiCallStatus::Pending)
            ->where('created_at', '>', now()->subSeconds((int) config('ai.concurrency.stale_after_seconds')))
            ->when($customer !== null, fn ($query) => $query->where('ai_customer_id', $customer->id))
            ->count();
    }

    /**
     * Spent this month per customer id, in one query.
     *
     * @return array<int, float>
     */
    public function spentThisMonthByCustomer(): array
    {
        [$start, $end] = $this->currentMonth();

        return AiCall::query()
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->groupBy('ai_customer_id')
            ->selectRaw('ai_customer_id, SUM(cost_eur) as spent')
            ->pluck('spent', 'ai_customer_id')
            ->map(fn (mixed $spent): float => round((float) $spent, 6))
            ->all();
    }

    /**
     * Global budget state for the dashboard (null while no key is set).
     *
     * @return array{spent: float, cap: float, alert_threshold: float}|null
     */
    public function summary(): ?array
    {
        $account = AiConnection::query()->oldest('id')->first();

        if ($account === null || (! $account->hasApiKey() && ! $account->hasClientsApiKey())) {
            return null;
        }

        return [
            'spent' => $this->spentThisMonthEur(),
            'cap' => (float) $account->monthly_cap_eur,
            'alert_threshold' => (float) $account->alert_threshold,
        ];
    }

    /**
     * Calendar month in the budget time zone, as UTC bounds [start, end).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function currentMonth(): array
    {
        $start = CarbonImmutable::now(config('ai.timezone'))->startOfMonth();

        return [$start->utc(), $start->addMonth()->utc()];
    }
}
