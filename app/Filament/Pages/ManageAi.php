<?php

namespace App\Filament\Pages;

use App\Models\AiConnectionLog;
use App\Models\User;
use App\Services\Ai\AiBudget;
use App\Services\Ai\AiSettingsService;
use App\Services\Ai\ConnectionSheet;
use App\Services\Ai\InvalidConnectionSheet;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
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
 * Paramètres › IA: connection sheet and API key (agency only), editorial
 * settings sent with every request, and a summary of the connection.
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
            'sheet' => is_array($connection->sheet)
                ? json_encode($connection->sheet, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                : null,
            'api_key' => null,
            'tone_charter' => $connection->tone_charter,
            'allowed_facts' => $connection->allowed_facts,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->summarySection(),
                Section::make('Raccordement')
                    ->description(fn (): string => $this->canManageConnection()
                        ? 'Fiche fournie par l’agence et clé API de l’espace de travail du site.'
                        : 'Réservé à l’agence (super administrateur) : consultation seulement.')
                    ->columnSpanFull()
                    ->schema([
                        Textarea::make('sheet')
                            ->label('Fiche de raccordement')
                            ->helperText('Collez la fiche JSON émise par l’agence. Une fiche vidée retire le raccordement.')
                            ->rows(14)
                            ->extraInputAttributes(['style' => 'font-family: ui-monospace, monospace; font-size: .875rem;', 'spellcheck' => 'false'])
                            ->disabled(fn (): bool => ! $this->canManageConnection())
                            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if (blank($value)) {
                                    return;
                                }

                                try {
                                    app(AiSettingsService::class)->parseSheet((string) $value);
                                } catch (InvalidConnectionSheet $exception) {
                                    $fail('Fiche refusée : '.$exception->getMessage());
                                }
                            }),
                        TextInput::make('api_key')
                            ->label('Clé API')
                            ->password()
                            ->revealable(false)
                            ->autocomplete('new-password')
                            ->placeholder(fn (): string => app(AiSettingsService::class)->connection()->hasApiKey()
                                ? 'Clé enregistrée — laisser vide pour la conserver'
                                : 'sk-ant-…')
                            ->helperText('La clé est chiffrée et n’est jamais réaffichée.')
                            ->maxLength(255)
                            ->disabled(fn (): bool => ! $this->canManageConnection())
                            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if (filled($value) && ! app(AiSettingsService::class)->isValidApiKey((string) $value)) {
                                    $fail('La clé API doit commencer par « sk-ant- » (clé d’API du Console, pas une clé Admin).');
                                }
                            }),
                    ]),
                Section::make('Charte Netmobile')
                    ->description('Critères imposés par l’agence : ils priment sur le complément ci-dessous.')
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('agency_charter')
                            ->hiddenLabel()
                            ->state(config('ai.agency_charter'))
                            ->bulleted()
                            ->listWithLineBreaks(),
                    ]),
                Section::make('Réglages éditoriaux du site')
                    ->description('Envoyés avec chaque demande, dans le respect de la charte Netmobile.')
                    ->columnSpanFull()
                    ->schema([
                        Textarea::make('tone_charter')
                            ->label('Complément de la charte de ton')
                            ->helperText('Ton, vocabulaire, tournures à privilégier ou à éviter.')
                            ->rows(5)
                            ->maxLength(4000),
                        Textarea::make('allowed_facts')
                            ->label('Faits autorisés')
                            ->helperText('Un fait par ligne. Claude n’en invente aucun autre.')
                            ->rows(6)
                            ->maxLength(4000),
                    ]),
                Section::make('Journal du raccordement')
                    ->columnSpanFull()
                    ->collapsible()
                    ->schema([
                        View::make('filament.ai-connection-log')
                            ->viewData(fn (): array => [
                                'logs' => AiConnectionLog::query()->with('author')->latest('id')->limit(20)->get(),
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
                            ->keyBindings(['mod+s']),
                    ])->sticky(),
                ]),
        ]);
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);

        $settings = app(AiSettingsService::class);
        $state = $this->form->getState();
        $user = $this->currentUser();

        $settings->updateEditorialSettings($state['tone_charter'] ?? null, $state['allowed_facts'] ?? null);

        // The sheet and the key are only read for the agency, whatever the request contains.
        if ($settings->canManageConnection($user)) {
            $settings->updateSheet($user, $state['sheet'] ?? null);

            if (filled($state['api_key'] ?? null)) {
                $settings->replaceApiKey($user, $state['api_key']);
            }
        }

        $this->mount();

        Notification::make()
            ->title('Paramètres IA enregistrés')
            ->success()
            ->send();
    }

    private function summarySection(): Section
    {
        $sheet = fn (): ?ConnectionSheet => app(AiSettingsService::class)->connection()->connectionSheet();

        return Section::make('Résumé')
            ->columns(3)
            ->columnSpanFull()
            ->schema([
                TextEntry::make('summary_status')
                    ->label('État')
                    ->badge()
                    ->state(fn (): string => app(AiSettingsService::class)->connection()->isConnected() ? 'Raccordé' : 'Non raccordé')
                    ->color(fn (string $state): string => $state === 'Raccordé' ? 'success' : 'gray'),
                TextEntry::make('summary_spent')
                    ->label('Dépensé ce mois / plafond')
                    ->state(fn (): string => $sheet() === null
                        ? '0 € (aucune fiche)'
                        : self::euros(app(AiBudget::class)->spentThisMonthEur()).' / '.self::euros($sheet()->monthlyCapEur)),
                TextEntry::make('summary_issued_at')
                    ->label('Fiche émise le')
                    ->state(fn (): string => $sheet()?->issuedAt->format('d/m/Y à H:i') ?? '—'),
                TextEntry::make('summary_models')
                    ->label('Modèles retenus')
                    ->columnSpanFull()
                    ->listWithLineBreaks()
                    ->state(fn (): array => $sheet() === null ? ['—'] : collect($sheet()->models)
                        ->map(fn (string $model, string $feature): string => config("ai.features.{$feature}.label", $feature).' : '.$model)
                        ->values()
                        ->all()),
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
