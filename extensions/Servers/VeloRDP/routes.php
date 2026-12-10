<?php

use Illuminate\Support\Facades\Route;
use Paymenter\Extensions\Servers\VeloRDP\VeloRDP;

// Signed deliveries from VeloRDP. No session and no CSRF token: every
// delivery is checked against the webhook secret instead.
$csrf = array_values(array_filter([
    'Illuminate\Foundation\Http\Middleware\PreventRequestForgery',
    'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken',
    'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken',
], 'class_exists'));

Route::post('/extensions/velordp/webhook', [VeloRDP::class, 'webhook'])
    ->withoutMiddleware($csrf)
    ->name('extensions.servers.velordp.webhook');

// The client area forms (power and reinstall), for the signed-in owner.
Route::middleware(['web', 'auth'])->group(function () {
    Route::post('/extensions/velordp/services/{service}/power', [VeloRDP::class, 'clientPower'])
        ->name('extensions.servers.velordp.power');
    Route::post('/extensions/velordp/services/{service}/reinstall', [VeloRDP::class, 'clientReinstall'])
        ->name('extensions.servers.velordp.reinstall');
});
