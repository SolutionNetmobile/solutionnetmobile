<?php

namespace App\Services\Ai;

use App\Enums\AiCallStatus;
use App\Models\AiCall;
use App\Models\AiCustomer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * AI usage per calendar month (budget time zone): per customer, per day and
 * per function, for the agency's follow-up and the customers' invoicing.
 * Reads the call registry only: no request content exists to show.
 */
class AiUsageReport
{
    public const int MONTHS_SHOWN = 12;

    public function __construct(private readonly AiBudget $budget) {}

    /**
     * The months offered, most recent first.
     *
     * @return array<string, string> Y-m => « décembre 2026 »
     */
    public function months(): array
    {
        $current = CarbonImmutable::now(config('ai.timezone'))->startOfMonth();
        $months = [];

        for ($offset = 0; $offset < self::MONTHS_SHOWN; $offset++) {
            $month = $current->subMonths($offset);
            $months[$month->format('Y-m')] = $month->locale('fr')->isoFormat('MMMM YYYY');
        }

        return $months;
    }

    public function currentMonth(): string
    {
        return CarbonImmutable::now(config('ai.timezone'))->format('Y-m');
    }

    /**
     * A month offered by months(), or the current month.
     */
    public function validMonth(?string $month): string
    {
        return array_key_exists((string) $month, $this->months()) ? (string) $month : $this->currentMonth();
    }

    /**
     * Every customer active now or with calls in the month, most expensive first.
     *
     * @return list<array{customer: AiCustomer, spent: float, cap: float, state: string|null, calls: int, succeeded: int, refused: int, errors: int, features: array<string, float>, last_call_at: CarbonImmutable|null}>
     */
    public function customers(string $month): array
    {
        [$start, $end] = $this->bounds($month);
        $isCurrent = $month === $this->currentMonth();

        $byStatus = AiCall::query()
            ->createdBetween($start, $end)
            ->groupBy('ai_customer_id', 'status')
            ->selectRaw('ai_customer_id, status, COUNT(*) as calls, SUM(cost_eur) as spent, MAX(created_at) as last_call_at')
            ->toBase()
            ->get()
            ->groupBy('ai_customer_id');

        $byFeature = AiCall::query()
            ->createdBetween($start, $end)
            ->groupBy('ai_customer_id', 'feature')
            ->selectRaw('ai_customer_id, feature, SUM(cost_eur) as spent')
            ->toBase()
            ->get()
            ->groupBy('ai_customer_id');

        $rows = AiCustomer::query()
            ->where(fn ($query) => $query->where('is_active', true)->orWhereIn('id', $byStatus->keys()))
            ->get()
            ->map(function (AiCustomer $customer) use ($byStatus, $byFeature, $isCurrent): array {
                $statuses = $byStatus->get($customer->id, collect())->keyBy('status');
                $count = fn (AiCallStatus $status): int => (int) ($statuses->get($status->value)->calls ?? 0);
                $spent = round((float) $statuses->sum('spent'), 6);
                $cap = (float) $customer->monthly_cap_eur;
                $last = $statuses->max('last_call_at');

                return [
                    'customer' => $customer,
                    'spent' => $spent,
                    'cap' => $cap,
                    'state' => $isCurrent ? $this->state($spent, $cap, (float) $customer->alert_threshold) : null,
                    'calls' => (int) $statuses->sum('calls'),
                    'succeeded' => $count(AiCallStatus::Succeeded),
                    'refused' => $count(AiCallStatus::Refused),
                    'errors' => $count(AiCallStatus::Failed),
                    'features' => $byFeature->get($customer->id, collect())
                        ->mapWithKeys(fn (object $row): array => [$row->feature => round((float) $row->spent, 6)])
                        ->sortDesc()
                        ->all(),
                    'last_call_at' => $last !== null ? CarbonImmutable::parse($last, 'UTC') : null,
                ];
            })
            ->sortByDesc('spent')
            ->values()
            ->all();

        return $rows;
    }

    /**
     * The customers of the month grouped by business type, most expensive first.
     *
     * @param  list<array{customer: AiCustomer, spent: float, calls: int}>  $customers  rows of customers()
     * @return list<array{label: string, customers: int, calls: int, spent: float}>
     */
    public function businessTypes(array $customers): array
    {
        return collect($customers)
            ->groupBy(fn (array $row): string => $row['customer']->business_type)
            ->map(fn ($rows): array => [
                'label' => $rows->first()['customer']->businessType()['label'],
                'customers' => $rows->count(),
                'calls' => (int) $rows->sum('calls'),
                'spent' => round((float) $rows->sum('spent'), 6),
            ])
            ->sortByDesc('spent')
            ->values()
            ->all();
    }

    /**
     * @return array{spent: float, calls: int, succeeded: int, problems: int, cap: float|null, state: string|null}
     */
    public function totals(string $month): array
    {
        [$start, $end] = $this->bounds($month);
        $row = AiCall::query()
            ->createdBetween($start, $end)
            ->selectRaw('COUNT(*) as calls, COALESCE(SUM(cost_eur), 0) as spent, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as succeeded, SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) as problems', [
                AiCallStatus::Succeeded->value, AiCallStatus::Refused->value, AiCallStatus::Failed->value,
            ])
            ->toBase()
            ->first();

        $spent = round((float) $row->spent, 6);
        $summary = $month === $this->currentMonth() ? $this->budget->summary() : null;

        return [
            'spent' => $spent,
            'calls' => (int) $row->calls,
            'succeeded' => (int) $row->succeeded,
            'problems' => (int) $row->problems,
            'cap' => $summary['cap'] ?? null,
            'state' => $summary !== null ? $this->state($spent, $summary['cap'], $summary['alert_threshold']) : null,
        ];
    }

    /**
     * Spending per day of the month, in euros (days to come included, at 0).
     *
     * @return array{labels: list<string>, values: list<float>}
     */
    public function dailySpending(string $month): array
    {
        [$start, $end] = $this->bounds($month);
        $timezone = config('ai.timezone');

        $spentByDay = AiCall::query()
            ->createdBetween($start, $end)
            ->get(['created_at', 'cost_eur'])
            ->groupBy(fn (AiCall $call): string => $call->created_at->timezone($timezone)->format('d'))
            ->map(fn (Collection $calls): float => round((float) $calls->sum('cost_eur'), 4));

        $labels = [];
        $values = [];

        for ($day = $start->timezone($timezone); $day->lessThan($end); $day = $day->addDay()) {
            $labels[] = $day->format('d/m');
            $values[] = $spentByDay->get($day->format('d'), 0.0);
        }

        return ['labels' => $labels, 'values' => $values];
    }

    /**
     * The latest refused or failed calls, all months.
     *
     * @return Collection<int, AiCall>
     */
    public function recentProblems(int $limit = 15): Collection
    {
        return AiCall::query()
            ->with('customer')
            ->whereIn('status', [AiCallStatus::Refused, AiCallStatus::Failed])
            ->latest('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Usage of the month per customer (with its type), function and model, as CSV (UTF-8 with
     * BOM, ";" separator for Excel FR), for invoicing. The real cost of settled
     * calls is apart from the maximum still reserved by calls in progress (or
     * left pending by a dead process).
     */
    public function download(string $month): StreamedResponse
    {
        $month = $this->validMonth($month);
        [$start, $end] = $this->bounds($month);

        $rows = AiCall::query()
            ->createdBetween($start, $end)
            ->join('ai_customers', 'ai_customers.id', '=', 'ai_calls.ai_customer_id')
            ->groupBy('ai_customers.id', 'ai_customers.name', 'ai_customers.business_type', 'ai_calls.feature', 'ai_calls.model')
            ->orderBy('ai_customers.name')
            ->orderBy('ai_calls.feature')
            ->selectRaw('ai_customers.name as customer, ai_customers.business_type, ai_calls.feature, ai_calls.model, COUNT(*) as calls,
                SUM(CASE WHEN ai_calls.status = ? THEN 1 ELSE 0 END) as succeeded,
                SUM(CASE WHEN ai_calls.status = ? THEN 1 ELSE 0 END) as refused,
                SUM(CASE WHEN ai_calls.status = ? THEN 1 ELSE 0 END) as errors,
                SUM(CASE WHEN ai_calls.status = ? THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN ai_calls.status = ? THEN ai_calls.cost_eur ELSE 0 END) as reserved,
                SUM(ai_calls.input_tokens) as input_tokens, SUM(ai_calls.output_tokens) as output_tokens,
                SUM(ai_calls.cost_eur) as spent', [
                AiCallStatus::Succeeded->value, AiCallStatus::Refused->value, AiCallStatus::Failed->value,
                AiCallStatus::Pending->value, AiCallStatus::Pending->value,
            ])
            ->toBase()
            ->get();

        $types = AiCustomer::businessTypes();

        return response()->streamDownload(function () use ($rows, $month, $types): void {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, ['Mois', 'Client', 'Type', 'Fonction', 'Modèle', 'Demandes', 'Réussies', 'Refusées', 'Erreurs', 'En cours', 'Tokens en entrée', 'Tokens en sortie', 'Coût réel (€)', 'Réservé en cours (€)'], ';', escape: '');

            foreach ($rows as $row) {
                fputcsv($handle, array_map(self::neutralizeFormula(...), [
                    $month,
                    $row->customer,
                    $types[$row->business_type] ?? $row->business_type,
                    config("ai.features.{$row->feature}.label", $row->feature),
                    $row->model,
                    (int) $row->calls,
                    (int) $row->succeeded,
                    (int) $row->refused,
                    (int) $row->errors,
                    (int) $row->pending,
                    (int) $row->input_tokens,
                    (int) $row->output_tokens,
                    number_format((float) $row->spent - (float) $row->reserved, 4, ',', ''),
                    number_format((float) $row->reserved, 4, ',', ''),
                ]), ';', escape: '');
            }

            fclose($handle);
        }, "consommation-ia-{$month}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * ok, alert (threshold reached) or exhausted (cap reached).
     */
    private function state(float $spent, float $cap, float $threshold): string
    {
        return match (true) {
            $cap <= 0 || $cap - $spent < 0.01 => 'exhausted',
            $spent / $cap >= $threshold => 'alert',
            default => 'ok',
        };
    }

    /**
     * The month in the budget time zone, as UTC bounds [start, end).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function bounds(string $month): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m', $this->validMonth($month), config('ai.timezone'));

        return [$start->utc(), $start->addMonth()->utc()];
    }

    private static function neutralizeFormula(string|int $value): string|int
    {
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
