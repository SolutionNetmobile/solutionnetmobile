<?php

namespace App\Filament\Pages;

use App\Models\AiConnectionLog;
use App\Models\AiCustomer;
use App\Models\User;
use App\Services\Ai\AiBudget;
use App\Services\Ai\AiSettingsService;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Paramètres › IA: the Netmobile account (API keys of both organizations,
 * dollar-to-euro rate, global monthly cap), editable by the agency only, with
 * the Netmobile charter and the account audit trail.
 *
 * @property-read Schema $form
 */
class ManageAi extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string|UnitEnum|null $navigationGroup = 'Paramètres';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'IA';

    protected static ?string $title = 'Intelligence artificielle';

    protected static ?string $slug = 'parametres-ia';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('settings.manage') ?? false;
    }

    public function mount(): void
    {
        $connection = app(AiSettingsService::class)->connection();

        $this->form->fill([
            'api_key' => null,
            'clients_api_key' => null,
            'usd_to_eur' => (float) ($connection->usd_to_eur ?? 0.92),
            'monthly_cap_eur' => (float) ($connection->monthly_cap_eur ?? 0),
            'alert_threshold' => (float) ($connection->alert_threshold ?? 0.8),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->summarySection(),
                Section::make('Compte Netmobile')
                    ->description(fn (): string => $this->canManageConnection()
                        ? 'Clés API des deux organisations Anthropic, taux de conversion et plafond global de tous les clients.'
                        : 'Réservé à l’agence (super administrateur) : consultation seulement.')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        $this->apiKeyInput('api_key', 'Clé API — organisation Netmobile', 'Facture les fonctions IA de ce site.', fn (): bool => app(AiSettingsService::class)->connection()->hasApiKey()),
                        $this->apiKeyInput('clients_api_key', 'Clé API — organisation Clients', 'Facture les demandes des clients de la passerelle.', fn (): bool => app(AiSettingsService::class)->connection()->hasClientsApiKey()),
                        TextInput::make('usd_to_eur')
                            ->label('Taux de conversion ($ → €)')
                            ->helperText('Appliqué aux nouveaux appels.')
                            ->numeric()
                            ->required()
                            ->minValue(0.1)
                            ->maxValue(10)
                            ->step(0.0001)
                            ->disabled(fn (): bool => ! $this->canManageConnection()),
                        TextInput::make('monthly_cap_eur')
                            ->label('Plafond global mensuel')
                            ->helperText('Dépense maximale de tous les clients réunis, ce site compris.')
                            ->suffix('€')
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->maxValue(100000)
                            ->disabled(fn (): bool => ! $this->canManageConnection()),
                        TextInput::make('alert_threshold')
                            ->label('Seuil d’alerte du plafond global')
                            ->helperText('Entre 0 et 1 (0,8 = alerte à 80 %).')
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->maxValue(1)
                            ->step(0.01)
                            ->disabled(fn (): bool => ! $this->canManageConnection()),
                    ]),
                Section::make('Charte Netmobile')
                    ->description('Critères imposés par l’agence à toutes les demandes : ils priment sur le complément de chaque client.')
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('agency_charter')
                            ->hiddenLabel()
                            ->state(config('ai.agency_charter'))
                            ->bulleted()
                            ->listWithLineBreaks(),
                    ]),
                Section::make('Journal du compte')
                    ->columnSpanFull()
                    ->collapsible()
                    ->schema([
                        View::make('filament.ai-connection-log')
                            ->viewData(fn (): array => [
                                'logs' => AiConnectionLog::query()->whereNull('ai_customer_id')->with('author')->latest('id')->limit(20)->get(),
                            ]),
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')
                            ->label('Enregistrer')
                            ->submit('save')
                            ->keyBindings(['mod+s'])
                            ->visible(fn (): bool => $this->canManageConnection()),
                    ])->sticky(),
                ]),
        ]);
    }

    public function save(): void
    {
        $settings = app(AiSettingsService::class);
        $user = $this->currentUser();

        // Every value of this page is an agency matter, whatever the request contains.
        abort_unless(static::canAccess() && $settings->canManageConnection($user), 403);

        $state = $this->form->getState();

        $settings->updateAccount($user, (float) $state['usd_to_eur'], (float) $state['monthly_cap_eur'], (float) $state['alert_threshold']);

        if (filled($state['api_key'] ?? null)) {
            $settings->replaceApiKey($user, $state['api_key']);
        }

        if (filled($state['clients_api_key'] ?? null)) {
            $settings->replaceClientsApiKey($user, $state['clients_api_key']);
        }

        $this->mount();

        Notification::make()
            ->title('Paramètres IA enregistrés')
            ->success()
            ->send();
    }

    /**
     * @param  Closure(): bool  $isStored
     */
    private function apiKeyInput(string $name, string $label, string $help, Closure $isStored): TextInput
    {
        return TextInput::make($name)
            ->label($label)
            ->password()
            ->revealable(false)
            ->autocomplete('new-password')
            ->placeholder(fn (): string => $isStored() ? 'Clé enregistrée — laisser vide pour la conserver' : 'sk-ant-…')
            ->helperText($help.' Chiffrée, jamais réaffichée.')
            ->maxLength(255)
            ->disabled(fn (): bool => ! $this->canManageConnection())
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                if (filled($value) && ! app(AiSettingsService::class)->isValidApiKey((string) $value)) {
                    $fail('La clé API doit commencer par « sk-ant- » (clé d’API du Console, pas une clé Admin).');
                }
            });
    }

    private function summarySection(): Section
    {
        return Section::make('Résumé')
            ->columns(3)
            ->columnSpanFull()
            ->schema([
                TextEntry::make('summary_spent')
                    ->label('Dépensé ce mois / plafond global')
                    ->state(fn (): string => self::euros(app(AiBudget::class)->spentThisMonthEur()).' / '
                        .self::euros((float) (app(AiSettingsService::class)->connection()->monthly_cap_eur ?? 0))),
                TextEntry::make('summary_customers')
                    ->label('Clients de la passerelle actifs')
                    ->state(fn (): int => AiCustomer::query()->external()->where('is_active', true)->count()),
                TextEntry::make('summary_prices')
                    ->label('Grille de prix relevée le')
                    ->state(fn (): string => date('d/m/Y', (int) strtotime((string) config('ai.prices_checked_at')))),
            ]);
    }

    private function canManageConnection(): bool
    {
        return app(AiSettingsService::class)->canManageConnection($this->currentUser());
    }

    private function currentUser(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }

    public static function euros(float $amount): string
    {
        return number_format($amount, 2, ',', "\u{202F}").' €';
    }
}
