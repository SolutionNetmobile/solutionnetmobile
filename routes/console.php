<?php

use App\Services\Ai\Gateway\AiIdempotency;
use App\Services\ContactService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('contacts:purge', function (ContactService $contacts): void {
    $deleted = $contacts->purgeExpired();

    $this->info("{$deleted} demande(s) de contact supprimée(s) (durée de conservation dépassée).");
})->purpose('Supprime définitivement les demandes de contact dont la durée de conservation RGPD est dépassée');

Schedule::command('contacts:purge')->dailyAt('03:00');

Artisan::command('ai:purge-gateway-requests', function (AiIdempotency $idempotency): void {
    $deleted = $idempotency->purgeExpired();

    $this->info("{$deleted} clé(s) d’idempotence de la passerelle IA supprimée(s), avec leurs réponses.");
})->purpose('Supprime les clés d’idempotence de la passerelle IA (et les réponses chiffrées) de plus de 24 h');

Schedule::command('ai:purge-gateway-requests')->hourly();
