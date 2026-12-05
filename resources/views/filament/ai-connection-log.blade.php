{{-- Inline styles: the panel uses Filament's precompiled CSS, without a custom theme. --}}
@if ($logs->isEmpty())
    <p style="font-size: .875rem; color: var(--gray-500);">Aucune modification enregistrée.</p>
@else
    <table style="width: 100%; font-size: .875rem; border-collapse: collapse;">
        <thead>
            <tr style="text-align: left; color: var(--gray-500);">
                <th style="padding: .25rem 1rem .25rem 0; font-weight: 500;">Date</th>
                <th style="padding: .25rem 1rem .25rem 0; font-weight: 500;">Modification</th>
                <th style="padding: .25rem 0; font-weight: 500;">Auteur</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($logs as $log)
                <tr style="border-top: 1px solid var(--gray-200);">
                    <td style="padding: .25rem 1rem .25rem 0; white-space: nowrap;">{{ $log->created_at?->timezone(config('ai.timezone'))->format('d/m/Y H:i') }}</td>
                    <td style="padding: .25rem 1rem .25rem 0;">{{ $log->change->getLabel() }}</td>
                    <td style="padding: .25rem 0;">{{ $log->author?->name ?? 'Compte supprimé' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif
