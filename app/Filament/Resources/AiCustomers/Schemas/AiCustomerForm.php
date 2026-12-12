<?php

namespace App\Filament\Resources\AiCustomers\Schemas;

use App\Filament\Pages\ManageAi;
use App\Models\AiConnectionLog;
use App\Models\AiCustomer;
use App\Models\User;
use App\Services\Ai\AiBudget;
use App\Services\Ai\AiCustomerService;
use App\Services\Ai\AiSettingsService;
use App\Services\Ai\Gateway\SourceGuard;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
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
                        Select::make('business_type')
                            ->label('Type de client')
                            ->helperText('Adapte le vocabulaire et les règles envoyés à Claude.')
                            ->options(AiCustomer::businessTypes())
                            ->required()
                            ->native(false)
                            ->live()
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
                Section::make('Accès à l’API')
                    ->description('Le jeton n’est accepté que depuis ces adresses. Liste vide : aucune restriction.')
                    ->columnSpanFull()
                    ->visible(fn (?AiCustomer $record): bool => ! ($record?->is_internal ?? false))
                    ->schema([
                        TagsInput::make('allowed_sources')
                            ->label('Adresses IP et domaines autorisés')
                            ->helperText('Une adresse IP (51.159.29.181), une plage (51.159.29.0/24) ou un domaine (private-vtc.com, dont les adresses actuelles sont autorisées). Validez chaque entrée avec Entrée.')
                            ->placeholder('Ajouter une adresse ou un domaine')
                            ->splitKeys([',', ' '])
                            ->nestedRecursiveRules(['max:253', fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if (! SourceGuard::isValid(mb_strtolower(trim((string) $value)))) {
                                    $fail("« {$value} » n’est ni une adresse IP, ni une plage, ni un domaine.");
                                }
                            }])
                            ->disabled(fn (): bool => ! self::isAgency()),
                    ]),
                Section::make('Ce que change le type de client')
                    ->description('Envoyé à Claude avec chaque demande, en plus de la charte Netmobile. Les types se définissent dans config/ai.php.')
                    ->columns(2)
                    ->columnSpanFull()
                    ->collapsible()
                    ->visible(fn (Get $get): bool => filled($get('business_type')))
                    ->schema([
                        TextEntry::make('business_type_activity')
                            ->label('Activité décrite à Claude')
                            ->state(fn (Get $get): ?string => self::businessType($get)['activity']),
                        TextEntry::make('business_type_rules')
                            ->label('Règles du secteur')
                            ->state(fn (Get $get): array => self::businessType($get)['rules'] ?: ['Aucune règle propre'])
                            ->bulleted(fn (Get $get): bool => self::businessType($get)['rules'] !== []),
                        TextEntry::make('business_type_kinds')
                            ->label('Éléments des textes du site (site_text)')
                            ->state(fn (Get $get): array => collect(self::businessType($get)['site_text_kinds'])
                                ->map(fn (string $description, string $kind): string => "{$kind} : {$description}")
                                ->values()
                                ->all())
                            ->bulleted(),
                        TextEntry::make('business_type_platforms')
                            ->label('Plateformes d’avis (review_reply)')
                            ->state(fn (Get $get): string => collect(self::businessType($get)['review_platforms'])
                                ->map(fn (string $platform): string => config("ai.review_platform_labels.{$platform}", $platform))
                                ->implode(', ')),
                    ]),
                Section::make('Fonctions et modèles')
                    ->description('Une fonction sans modèle n’est pas incluse dans la formule du client.')
                    ->headerActions([self::recommendedFeaturesAction()])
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
     * Fill in the functions and models recommended for the business type; the
     * other functions are left as they are, and nothing is saved.
     */
    private static function recommendedFeaturesAction(): Action
    {
        return Action::make('applyRecommendedFeatures')
            ->label('Appliquer la formule recommandée')
            ->icon(Heroicon::OutlinedSparkles)
            ->visible(fn (Get $get, ?AiCustomer $record): bool => self::isAgency()
                && ! ($record?->is_internal ?? false)
                && self::businessType($get)['recommended_features'] !== [])
            ->action(function (Get $get, Set $set): void {
                foreach (self::businessType($get)['recommended_features'] as $feature => $model) {
                    $set("features.{$feature}", $model);
                }

                Notification::make()->title('Formule appliquée')->body('Vérifiez les modèles, puis enregistrez.')->success()->send();
            });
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

    /**
     * Settings of the business type chosen in the form (not yet saved).
     *
     * @return array{label: string, activity: string|null, rules: list<string>, site_text_kinds: array<string, string>, review_platforms: list<string>, recommended_features: array<string, string>}
     */
    private static function businessType(Get $get): array
    {
        return (new AiCustomer(['business_type' => $get('business_type')]))->businessType();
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
