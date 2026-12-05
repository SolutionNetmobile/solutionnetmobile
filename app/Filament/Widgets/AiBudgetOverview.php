<?php

namespace App\Filament\Widgets;

use App\Services\Ai\AiBudget;
use Filament\Widgets\Widget;

/**
 * "IA : X € sur Y € ce mois": spending of every customer against the global
 * cap, with a progress bar, an alert at the account's threshold and a message
 * once the budget is used up.
 */
class AiBudgetOverview extends Widget
{
    protected string $view = 'filament.widgets.ai-budget-overview';

    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return (auth()->user()?->can('settings.manage') ?? false)
            && app(AiBudget::class)->summary() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $summary = app(AiBudget::class)->summary() ?? ['spent' => 0.0, 'cap' => 0.0, 'alert_threshold' => 1.0];
        $ratio = $summary['cap'] > 0 ? $summary['spent'] / $summary['cap'] : 1.0;

        return [
            'spent' => self::euros($summary['spent']),
            'cap' => self::euros($summary['cap']),
            'percent' => (int) min(100, round($ratio * 100)),
            'state' => match (true) {
                $ratio >= 1 || $summary['cap'] - $summary['spent'] < 0.01 => 'exhausted',
                $ratio >= $summary['alert_threshold'] => 'alert',
                default => 'ok',
            },
        ];
    }

    private static function euros(float $amount): string
    {
        return number_format($amount, 2, ',', "\u{202F}").' €';
    }
}
