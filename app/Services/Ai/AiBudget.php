<?php

namespace App\Services\Ai;

use App\Enums\AiCallStatus;
use App\Models\AiCall;
use App\Models\AiConnection;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Monthly cap enforcement, before every call.
 *
 * The maximum cost of a call is reserved (a "pending" registry row) under a
 * row lock on the connection, so that concurrent calls cannot overrun the cap.
 * The real cost replaces the reservation once the API has answered; a row left
 * pending keeps counting for its maximum.
 */
class AiBudget
{
    /**
     * Reserve the maximum cost of a call, or refuse it.
     *
     * @throws AiBudgetExceeded
     */
    public function reserve(?User $user, string $feature, ?Model $subject, int $inputTokens, int $maxTokens, int $attempts): AiCall
    {
        return DB::transaction(function () use ($user, $feature, $subject, $inputTokens, $maxTokens, $attempts): AiCall {
            $connection = AiConnection::query()->oldest('id')->lockForUpdate()->first();
            $sheet = $connection?->hasApiKey() ? $connection->connectionSheet() : null;
            $model = $sheet?->modelFor($feature);
            $price = $model !== null ? config("ai.prices.{$model}") : null;

            if ($sheet === null || $model === null || ! is_array($price)) {
                throw AiBudgetExceeded::notConnected();
            }

            $maximumUsd = AiCost::maximumUsd($price, $inputTokens, $maxTokens, $attempts);
            $maximumEur = round($maximumUsd * $sheet->usdToEur, 6);
            $remainingEur = $sheet->monthlyCapEur - $this->spentThisMonthEur();

            if ($maximumEur > $remainingEur) {
                throw AiBudgetExceeded::forAmounts($remainingEur, $maximumEur);
            }

            return AiCall::query()->create([
                'user_id' => $user?->id,
                'feature' => $feature,
                'model' => $model,
                'status' => AiCallStatus::Pending,
                'cost_usd' => $maximumUsd,
                'cost_eur' => $maximumEur,
                'usd_to_eur' => $sheet->usdToEur,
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
     * Spent (and reserved) this calendar month, in euros.
     */
    public function spentThisMonthEur(): float
    {
        [$start, $end] = $this->currentMonth();

        return round((float) AiCall::query()
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->sum('cost_eur'), 6);
    }

    /**
     * Budget state for the dashboard and the settings page (null when not connected).
     *
     * @return array{spent: float, cap: float, alert_threshold: float}|null
     */
    public function summary(): ?array
    {
        $connection = AiConnection::query()->oldest('id')->first();
        $sheet = $connection?->isConnected() ? $connection->connectionSheet() : null;

        if ($sheet === null) {
            return null;
        }

        return [
            'spent' => $this->spentThisMonthEur(),
            'cap' => $sheet->monthlyCapEur,
            'alert_threshold' => $sheet->alertThreshold,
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
