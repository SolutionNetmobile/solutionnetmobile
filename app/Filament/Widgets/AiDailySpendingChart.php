<?php

namespace App\Filament\Widgets;

use App\Services\Ai\AiUsageReport;
use Filament\Widgets\ChartWidget;
use Livewire\Attributes\Reactive;

/**
 * Spending per day of the month chosen on the Suivi IA page (not on the dashboard).
 */
class AiDailySpendingChart extends ChartWidget
{
    protected static bool $isDiscovered = false;

    protected ?string $heading = 'Dépense par jour';

    protected ?string $description = 'En euros, tous clients confondus, réservations en cours comprises.';

    protected ?string $maxHeight = '260px';

    protected int|string|array $columnSpan = 'full';

    #[Reactive]
    public string $month = '';

    public static function canView(): bool
    {
        return auth()->user()?->can('settings.manage') ?? false;
    }

    protected function getData(): array
    {
        $series = app(AiUsageReport::class)->dailySpending($this->month);

        return [
            'datasets' => [
                [
                    'label' => 'Dépense (€)',
                    'data' => $series['values'],
                    'backgroundColor' => '#0755C8',
                    'borderRadius' => 4,
                    'maxBarThickness' => 18,
                ],
            ],
            'labels' => $series['labels'],
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getOptions(): array
    {
        return [
            'plugins' => ['legend' => ['display' => false]],
            'scales' => [
                'y' => ['beginAtZero' => true, 'grid' => ['color' => 'rgba(127, 127, 127, 0.15)']],
                'x' => ['grid' => ['display' => false]],
            ],
        ];
    }
}
