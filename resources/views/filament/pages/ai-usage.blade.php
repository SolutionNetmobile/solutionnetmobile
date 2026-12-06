{{-- Inline styles: the panel uses Filament's precompiled CSS, without a custom theme. --}}
@php
    use App\Filament\Pages\AiUsage;

    $stateColor = fn (?string $state): string => match ($state) {
        'exhausted' => 'var(--danger-600)',
        'alert' => 'var(--warning-600)',
        default => 'inherit',
    };
    $stateLabel = fn (?string $state): ?string => match ($state) {
        'exhausted' => 'Plafond atteint',
        'alert' => 'Seuil d’alerte atteint',
        default => null,
    };
    $cell = 'padding: .5rem 1rem .5rem 0; vertical-align: top;';
    $number = $cell.' text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums;';
@endphp

<x-filament-panels::page>
    <div style="display: flex; flex-wrap: wrap; align-items: center; gap: .75rem;">
        <label for="ai-usage-month" style="font-size: .875rem; font-weight: 500;">Mois</label>
        <div style="min-width: 14rem;">
            <x-filament::input.wrapper>
                <x-filament::input.select id="ai-usage-month" wire:model.live="month">
                    @foreach ($months as $value => $label)
                        <option value="{{ $value }}">{{ ucfirst($label) }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </div>
        @unless ($isCurrentMonth)
            <p style="font-size: .875rem; color: var(--gray-500);">Les plafonds affichés sont les plafonds actuels.</p>
        @endunless
    </div>

    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr)); gap: 1rem;">
        <x-filament::section>
            <p style="font-size: .875rem; color: var(--gray-500);">Dépense du mois</p>
            <p style="font-size: 1.5rem; font-weight: 600; color: {{ $stateColor($totals['state']) }};">{{ AiUsage::euros($totals['spent']) }}</p>
            @if ($totals['cap'] !== null)
                <p style="font-size: .875rem; color: var(--gray-500);">sur {{ AiUsage::euros($totals['cap']) }} de plafond global</p>
            @endif
        </x-filament::section>
        <x-filament::section>
            <p style="font-size: .875rem; color: var(--gray-500);">Demandes</p>
            <p style="font-size: 1.5rem; font-weight: 600;">{{ $totals['calls'] }}</p>
            <p style="font-size: .875rem; color: var(--gray-500);">dont {{ $totals['succeeded'] }} réussies</p>
        </x-filament::section>
        <x-filament::section>
            <p style="font-size: .875rem; color: var(--gray-500);">Refus et erreurs</p>
            <p style="font-size: 1.5rem; font-weight: 600;">{{ $totals['problems'] }}</p>
            <p style="font-size: .875rem; color: var(--gray-500);">
                {{ $totals['calls'] > 0 ? round($totals['problems'] / $totals['calls'] * 100) : 0 }} % des demandes
            </p>
        </x-filament::section>
    </div>

    @if (count($businessTypes) > 1)
        <x-filament::section heading="Par type de client" description="Clients actifs ou ayant fait une demande ce mois-ci.">
            <div style="overflow-x: auto;">
                <table style="width: 100%; font-size: .875rem; border-collapse: collapse;">
                    <thead>
                        <tr style="text-align: left; color: var(--gray-500);">
                            <th scope="col" style="{{ $cell }} font-weight: 500;">Type</th>
                            <th scope="col" style="{{ $number }} font-weight: 500;">Clients</th>
                            <th scope="col" style="{{ $number }} font-weight: 500;">Demandes</th>
                            <th scope="col" style="{{ $number }} font-weight: 500;">Dépense</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($businessTypes as $type)
                            <tr style="border-top: 1px solid var(--gray-200);">
                                <td style="{{ $cell }}">{{ $type['label'] }}</td>
                                <td style="{{ $number }}">{{ $type['customers'] }}</td>
                                <td style="{{ $number }}">{{ $type['calls'] }}</td>
                                <td style="{{ $number }}">{{ AiUsage::euros($type['spent']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif

    <x-filament::section heading="Par client" description="Réservations des demandes en cours comprises. Les fonctions sont classées par dépense.">
        @if ($customers === [])
            <p style="font-size: .875rem; color: var(--gray-500);">Aucun client IA.</p>
        @else
            <div style="overflow-x: auto;">
                <table style="width: 100%; font-size: .875rem; border-collapse: collapse;">
                    <thead>
                        <tr style="text-align: left; color: var(--gray-500);">
                            <th scope="col" style="{{ $cell }} font-weight: 500;">Client</th>
                            <th scope="col" style="{{ $number }} font-weight: 500;">Dépense / plafond</th>
                            <th scope="col" style="{{ $number }} font-weight: 500;">Demandes</th>
                            <th scope="col" style="{{ $number }} font-weight: 500;">Refus</th>
                            <th scope="col" style="{{ $number }} font-weight: 500;">Erreurs</th>
                            <th scope="col" style="{{ $cell }} font-weight: 500;">Fonctions utilisées</th>
                            <th scope="col" style="{{ $cell }} font-weight: 500;">Dernière demande</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($customers as $row)
                            <tr style="border-top: 1px solid var(--gray-200);">
                                <td style="{{ $cell }}">
                                    <span style="font-weight: 500;">{{ $row['customer']->name }}</span>
                                    @if ($row['customer']->is_internal)
                                        <span style="color: var(--gray-500);">(site de l’agence)</span>
                                    @endif
                                    <br><span style="color: var(--gray-500);">{{ $row['customer']->businessType()['label'] }}</span>
                                    @unless ($row['customer']->is_active)
                                        <br><span style="color: var(--danger-600);">Suspendu</span>
                                    @endunless
                                </td>
                                <td style="{{ $number }}">
                                    <span style="color: {{ $stateColor($row['state']) }};">{{ AiUsage::euros($row['spent']) }} / {{ AiUsage::euros($row['cap']) }}</span>
                                    @if ($label = $stateLabel($row['state']))
                                        <br><span style="color: {{ $stateColor($row['state']) }}; font-weight: 500;">⚠ {{ $label }}</span>
                                    @endif
                                </td>
                                <td style="{{ $number }}">{{ $row['calls'] }}</td>
                                <td style="{{ $number }}">{{ $row['refused'] }}</td>
                                <td style="{{ $number }}">{{ $row['errors'] }}</td>
                                <td style="{{ $cell }}">
                                    @forelse ($row['features'] as $feature => $spent)
                                        {{ config("ai.features.{$feature}.label", $feature) }} : {{ AiUsage::euros($spent) }}@if (! $loop->last)<br>@endif
                                    @empty
                                        <span style="color: var(--gray-500);">—</span>
                                    @endforelse
                                </td>
                                <td style="{{ $cell }} white-space: nowrap;">
                                    {{ $row['last_call_at']?->timezone(config('ai.timezone'))->format('d/m/Y H:i') ?? '—' }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    <x-filament::section heading="Derniers refus et erreurs" description="Tous mois confondus. Le détail technique ne contient jamais le texte des demandes." collapsible>
        @if ($problems->isEmpty())
            <p style="font-size: .875rem; color: var(--gray-500);">Aucun refus ni aucune erreur.</p>
        @else
            <div style="overflow-x: auto;">
                <table style="width: 100%; font-size: .875rem; border-collapse: collapse;">
                    <thead>
                        <tr style="text-align: left; color: var(--gray-500);">
                            <th scope="col" style="{{ $cell }} font-weight: 500;">Date</th>
                            <th scope="col" style="{{ $cell }} font-weight: 500;">Client</th>
                            <th scope="col" style="{{ $cell }} font-weight: 500;">Fonction</th>
                            <th scope="col" style="{{ $cell }} font-weight: 500;">Statut</th>
                            <th scope="col" style="{{ $number }} font-weight: 500;">Coût</th>
                            <th scope="col" style="{{ $cell }} font-weight: 500;">Détail</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($problems as $call)
                            <tr style="border-top: 1px solid var(--gray-200);">
                                <td style="{{ $cell }} white-space: nowrap;">{{ $call->created_at?->timezone(config('ai.timezone'))->format('d/m/Y H:i') }}</td>
                                <td style="{{ $cell }}">{{ $call->customer?->name }}</td>
                                <td style="{{ $cell }}">{{ config("ai.features.{$call->feature}.label", $call->feature) }}</td>
                                <td style="{{ $cell }}">{{ $call->status->getLabel() }}</td>
                                <td style="{{ $number }}">{{ AiUsage::euros((float) $call->cost_eur) }}</td>
                                <td style="{{ $cell }} color: var(--gray-500); word-break: break-word;">{{ \Illuminate\Support\Str::limit((string) $call->error_message, 200) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
