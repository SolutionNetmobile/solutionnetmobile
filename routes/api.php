<?php

use App\Http\Controllers\Api\AiGatewayController;
use App\Http\Middleware\AuthenticateAiCustomer;
use Illuminate\Support\Facades\Route;

/*
| Passerelle IA des clients Netmobile (contrat : docs/API-PASSERELLE-IA.md).
*/
Route::prefix('v1/ia')
    ->middleware([AuthenticateAiCustomer::class, 'throttle:ai-gateway'])
    ->name('api.ai.')
    ->group(function (): void {
        Route::get('compte', [AiGatewayController::class, 'account'])->name('account');
        Route::post('{feature}', [AiGatewayController::class, 'run'])->where('feature', '[a-z_]+')->name('run');
    });
