<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\AiDailySpendingChart;
use App\Services\Ai\AiUsageReport;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Paramètres › Suivi IA: usage of the month for every AI customer (spent
 * against its cap, requests, refusals and errors, functions used), spending
 * per day, the latest problems, and the CSV export used for invoicing.
 */
class AiUsage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Paramètres';

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'Suivi IA';

    protected static ?string $title = 'Suivi de l’IA';

    protected static ?string $slug = 'suivi-ia';

    protected string $view = 'filament.pages.ai-usage';

    public string $month = '';

    public static function canAccess(): bool
    {
        return auth()->user()?->can('settings.manage') ?? false;
    }

    public function mount(): void
    {
        $this->month = app(AiUsageReport::class)->currentMonth();
    }

    public function updatedMonth(): void
    {
        $this->month = app(AiUsageReport::class)->validMonth($this->month);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')
                ->label('Exporter le mois (CSV)')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->action(fn (): StreamedResponse => app(AiUsageReport::class)->download($this->month)),
        ];
    }

    protected function getFooterWidgets(): array
    {
        return [AiDailySpendingChart::class];
    }

    /**
     * @return array<string, mixed>
     */
    public function getWidgetData(): array
    {
        return ['month' => $this->month];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $report = app(AiUsageReport::class);
        $month = $report->validMonth($this->month);
        $customers = $report->customers($month);

        return [
            'months' => $report->months(),
            'isCurrentMonth' => $month === $report->currentMonth(),
            'totals' => $report->totals($month),
            'customers' => $customers,
            'businessTypes' => $report->businessTypes($customers),
            'problems' => $report->recentProblems(),
        ];
    }

    public static function euros(float $amount): string
    {
        return number_format($amount, 2, ',', ' ').' €';
    }
}
