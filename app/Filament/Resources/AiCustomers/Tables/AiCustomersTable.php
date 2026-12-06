<?php

namespace App\Filament\Resources\AiCustomers\Tables;

use App\Filament\Pages\ManageAi;
use App\Models\AiCustomer;
use App\Services\Ai\AiBudget;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class AiCustomersTable
{
    public static function configure(Table $table): Table
    {
        /** @var array<int, float>|null $spentByCustomer */
        $spentByCustomer = null;
        $spent = function (AiCustomer $record) use (&$spentByCustomer): float {
            $spentByCustomer ??= app(AiBudget::class)->spentThisMonthByCustomer();

            return $spentByCustomer[$record->id] ?? 0.0;
        };

        return $table
            ->defaultSort('name')
            ->modifyQueryUsing(fn ($query) => $query->orderByDesc('is_internal'))
            ->columns([
                TextColumn::make('name')
                    ->label('Client')
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->description(fn (AiCustomer $record): ?string => $record->is_internal ? 'Site de l’agence (boutons du back-office)' : null),
                TextColumn::make('business_type')
                    ->label('Type')
                    ->formatStateUsing(fn (AiCustomer $record): string => $record->businessType()['label']),
                IconColumn::make('is_active')->label('Actif')->boolean(),
                TextColumn::make('spent')
                    ->label('Ce mois / plafond')
                    ->state(fn (AiCustomer $record): string => ManageAi::euros($spent($record)).' / '.ManageAi::euros((float) $record->monthly_cap_eur))
                    ->color(fn (AiCustomer $record): ?string => match (true) {
                        (float) $record->monthly_cap_eur <= 0 => 'gray',
                        $spent($record) >= (float) $record->monthly_cap_eur => 'danger',
                        $spent($record) >= (float) $record->monthly_cap_eur * (float) $record->alert_threshold => 'warning',
                        default => null,
                    }),
                TextColumn::make('features')
                    ->label('Fonctions')
                    ->state(fn (AiCustomer $record): string => (string) count($record->features ?? [])),
                TextColumn::make('api_token_hint')
                    ->label('Jeton')
                    ->placeholder('—')
                    ->fontFamily('mono'),
            ])
            ->filters([
                SelectFilter::make('business_type')->label('Type')->options(AiCustomer::businessTypes()),
                TernaryFilter::make('is_active')->label('Statut')->trueLabel('Actifs')->falseLabel('Suspendus'),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->emptyStateHeading('Aucun client IA');
    }
}
