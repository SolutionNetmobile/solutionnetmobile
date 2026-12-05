<?php

namespace App\Filament\Resources\AiCustomers\Schemas;

use App\Filament\Pages\ManageAi;
use App\Models\AiConnectionLog;
use App\Models\AiCustomer;
use App\Models\User;
use App\Services\Ai\AiBudget;
use App\Services\Ai\AiCustomerService;
use App\Services\Ai\AiSettingsService;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Livewire\Component;

/**
 * Form of an AI customer. Money, features and access are agency fields
 * (super administrator); the editorial settings are open to administrators.
 */
class AiCustomerForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Jeton d’API émis')
                    ->description('Copiez-le maintenant : il ne sera plus jamais affiché. Le jeton précédent ne fonctionne plus.')
                    ->columnSpanFull()
                    ->visible(fn (Component $livewire): bool => filled($livewire->issuedToken ?? null))
                    ->schema([
                        TextEntry::make('issued_token')
                            ->hiddenLabel()
                            ->state(fn (Component $livewire): ?string => $livewire->issuedToken ?? null)
                            ->fontFamily('mono')
                            ->copyable()
                            ->copyMessage('Jeton copié'),
                    ]),
                Section::make('Client')
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('name')
                            ->label('Nom')
                            ->required()
                            ->maxLength(100)
                            ->disabled(fn (): bool => ! self::isAgency()),
                        TextInput::make('monthly_cap_eur')
                            ->label('Plafond mensuel')
                            ->suffix('€')
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->maxValue(100000)
                            ->default(10)
                            ->disabled(fn (): bool => ! self::isAgency()),
                        TextInput::make('alert_threshold')
                            ->label('Seuil d’alerte')
                            ->helperText('Entre 0 et 1 (0,8 = alerte à 80 %).')
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->maxValue(1)
                            ->step(0.01)
                            ->default(0.8)
                            ->disabled(fn (): bool => ! self::isAgency()),
                        TextEntry::make('spent_this_month')
                            ->label('Dépensé ce mois')
                            ->visibleOn('edit')
                            ->state(fn (?AiCustomer $record): string => $record === null ? '—' : ManageAi::euros(app(AiBudget::class)->spentThisMonthEur($record))),
                        TextEntry::make('status')
                            ->label('Statut')
                            ->visibleOn('edit')
                            ->badge()
                            ->state(fn (?AiCustomer $record): string => $record?->is_active ? 'Actif' : 'Suspendu')
                            ->color(fn (string $state): string => $state === 'Actif' ? 'success' : 'danger'),
                        TextEntry::make('token_state')
                            ->label('Jeton d’API')
                            ->visible(fn (?AiCustomer $record): bool => $record !== null && ! $record->is_internal)
                            ->state(fn (?AiCustomer $record): string => $record?->hasApiToken()
                                ? $record->api_token_hint.' (émis le '.$record->api_token_issued_at?->timezone(config('ai.timezone'))->format('d/m/Y').')'
                                : 'Aucun'),
                    ]),
                Section::make('Fonctions et modèles')
                    ->description('Une fonction sans modèle n’est pas incluse dans la formule du client.')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema(fn (?AiCustomer $record): array => self::featureSelects($record ?? new AiCustomer)),
                Section::make('Réglages éditoriaux')
                    ->description('Envoyés avec chaque demande du client, dans le respect de la charte Netmobile.')
                    ->columnSpanFull()
                    ->schema([
                        Textarea::make('tone_charter')
                            ->label('Complément de la charte de ton')
                            ->helperText('Ton, vocabulaire, tournures à privilégier ou à éviter.')
                            ->rows(4)
                            ->maxLength(4000),
                        Textarea::make('allowed_facts')
                            ->label('Faits autorisés')
                            ->helperText('Un fait par ligne. Claude n’en invente aucun autre.')
                            ->rows(5)
                            ->maxLength(4000),
                    ]),
                Section::make('Journal')
                    ->visibleOn('edit')
                    ->columnSpanFull()
                    ->collapsible()
                    ->collapsed()
                    ->schema([
                        View::make('filament.ai-connection-log')
                            ->viewData(fn (?AiCustomer $record): array => [
                                'logs' => AiConnectionLog::query()->where('ai_customer_id', $record?->id)->with('author')->latest('id')->limit(30)->get(),
                            ]),
                    ]),
            ]);
    }

    /**
     * @return list<Select>
     */
    private static function featureSelects(AiCustomer $customer): array
    {
        $models = collect(config('ai.prices'))
            ->map(fn (array $price, string $model): string => sprintf('%s (%s $ / %s $ par million de tokens)', $model, self::number($price['input']), self::number($price['output'])))
            ->all();

        return collect(AiCustomerService::featuresFor($customer))
            ->map(fn (string $label, string $feature): Select => Select::make("features.{$feature}")
                ->label($label)
                ->options($models)
                ->placeholder('Non incluse')
                ->disabled(fn (): bool => ! self::isAgency()))
            ->values()
            ->all();
    }

    private static function isAgency(): bool
    {
        $user = auth()->user();

        return app(AiSettingsService::class)->canManageConnection($user instanceof User ? $user : null);
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, ',', ''), '0'), ',');
    }
}
