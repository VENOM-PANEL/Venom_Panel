<?php

use Illuminate\Support\Facades\Route;
use Pterodactyl\Http\Controllers\Base;
use Pterodactyl\Http\Middleware\RequireTwoFactorAuthentication;

Route::get('/', [Base\IndexController::class, 'index'])->name('index')->fallback();
Route::get('/account', [Base\IndexController::class, 'index'])
    ->withoutMiddleware(RequireTwoFactorAuthentication::class)
    ->name('account');

Route::get('/status', [\Pterodactyl\Http\Controllers\StatusController::class, 'index'])
    ->withoutMiddleware(['auth', RequireTwoFactorAuthentication::class])
    ->name('status');

Route::get('/locales/locale.json', Base\LocaleController::class)
    ->withoutMiddleware(['auth', RequireTwoFactorAuthentication::class])
    ->where('namespace', '.*');

Route::get('/downloads/venom/{file}', Base\HelperDownloadController::class)
    ->withoutMiddleware(['auth', RequireTwoFactorAuthentication::class])
    ->where('file', '^(venom-vpsd\.py|venom-vpsd\.service|venom-vnc\.service|agent\.py)$')
    ->name('downloads.venom.helper');

Route::get('/a', [Base\HelperDownloadController::class, 'agent'])
    ->withoutMiddleware(['auth', RequireTwoFactorAuthentication::class])
    ->name('downloads.venom.agent.short');

Route::get('/u', [Base\HelperDownloadController::class, 'updater'])
    ->withoutMiddleware(['auth', RequireTwoFactorAuthentication::class])
    ->name('downloads.venom.updater.short');

Route::get('/d', [Base\HelperDownloadController::class, 'diag'])
    ->withoutMiddleware(['auth', RequireTwoFactorAuthentication::class])
    ->name('downloads.venom.diag.short');

Route::get('/f', [Base\HelperDownloadController::class, 'fixNginx'])
    ->withoutMiddleware(['auth', RequireTwoFactorAuthentication::class])
    ->name('downloads.venom.fix-nginx.short');

Route::get('/p', [Base\HelperDownloadController::class, 'fixPort'])
    ->withoutMiddleware(['auth', RequireTwoFactorAuthentication::class])
    ->name('downloads.venom.fix-port.short');

Route::get('/{react}', [Base\IndexController::class, 'index'])
    ->where('react', '^(?!(\/)?(api|auth|admin|daemon)).+');
