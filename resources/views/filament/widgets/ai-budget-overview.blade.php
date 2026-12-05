{{-- Inline styles: the panel uses Filament's precompiled CSS, without a custom theme. --}}
@php
    $color = match ($state) {
        'exhausted' => 'var(--danger-600)',
        'alert' => 'var(--warning-500)',
        default => 'var(--primary-600)',
    };
@endphp

<x-filament-widgets::widget>
    <x-filament::section>
        <div style="display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: .5rem;">
            <p style="font-size: 1rem; font-weight: 600;">IA : {{ $spent }} sur {{ $cap }} ce mois</p>
            <p style="font-size: .875rem; color: var(--gray-500);">{{ $percent }} %</p>
        </div>

        <div role="progressbar" aria-label="Budget IA consommé ce mois" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $percent }}"
             style="margin-top: .75rem; height: .5rem; width: 100%; overflow: hidden; border-radius: 9999px; background: var(--gray-200);">
            <div style="height: 100%; width: {{ $percent }}%; border-radius: 9999px; background: {{ $color }};"></div>
        </div>

        @if ($state === 'exhausted')
            <p style="margin-top: .75rem; font-size: .875rem; font-weight: 500; color: var(--danger-600);">Budget IA épuisé : aucune nouvelle demande n’est possible avant le mois prochain.</p>
        @elseif ($state === 'alert')
            <p style="margin-top: .75rem; font-size: .875rem; font-weight: 500; color: var(--warning-600);">Attention : le seuil d’alerte du budget IA est atteint.</p>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
