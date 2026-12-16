<?php

use Pterodactyl\Enum\ResourceLimit;
use Illuminate\Support\Facades\Route;
use Pterodactyl\Http\Controllers\Api\Client;
use Pterodactyl\Http\Middleware\Activity\ServerSubject;
use Pterodactyl\Http\Middleware\Activity\AccountSubject;
use Pterodactyl\Http\Middleware\RequireTwoFactorAuthentication;
use Pterodactyl\Http\Middleware\Api\Client\Server\ResourceBelongsToServer;
use Pterodactyl\Http\Middleware\Api\Client\Server\AuthenticateServerAccess;

/*
|--------------------------------------------------------------------------
| Client Control API
|--------------------------------------------------------------------------
|
| Endpoint: /api/client
|
*/
Route::get('/', [Client\ClientController::class, 'index'])->name('api:client.index');
Route::get('/permissions', [Client\ClientController::class, 'permissions']);

Route::prefix('/account')->middleware(AccountSubject::class)->group(function () {
    Route::prefix('/')->withoutMiddleware(RequireTwoFactorAuthentication::class)->group(function () {
        Route::get('/', [Client\AccountController::class, 'index'])->name('api:client.account');
        Route::get('/two-factor', [Client\TwoFactorController::class, 'index']);
        Route::post('/two-factor', [Client\TwoFactorController::class, 'store']);
        Route::post('/two-factor/disable', [Client\TwoFactorController::class, 'delete']);
    });

    Route::put('/email', [Client\AccountController::class, 'updateEmail'])
        ->middleware('throttle')
        ->name('api:client.account.update-email');
    Route::put('/password', [Client\AccountController::class, 'updatePassword'])->name('api:client.account.update-password');
    Route::put('/profile', [Client\AccountController::class, 'updateProfile'])
        ->middleware('throttle:20,1')
        ->name('api:client.account.profile.update');
    Route::post('/avatar', [Client\AccountController::class, 'updateAvatar'])
        ->middleware('throttle:20,1')
        ->name('api:client.account.avatar.update');
    Route::delete('/avatar', [Client\AccountController::class, 'deleteAvatar'])
        ->middleware('throttle:20,1')
        ->name('api:client.account.avatar.delete');

    Route::get('/activity', Client\ActivityLogController::class)->name('api:client.account.activity');

    Route::get('/api-keys', [Client\ApiKeyController::class, 'index']);
    Route::post('/api-keys', [Client\ApiKeyController::class, 'store']);
    Route::delete('/api-keys/{identifier}', [Client\ApiKeyController::class, 'delete']);

    Route::prefix('/ssh-keys')->group(function () {
        Route::get('/', [Client\SSHKeyController::class, 'index']);
        Route::post('/', [Client\SSHKeyController::class, 'store']);
        Route::post('/remove', [Client\SSHKeyController::class, 'delete']);
    });
});

/*
|--------------------------------------------------------------------------
| Client VPS deployment
|--------------------------------------------------------------------------
|
| Endpoint: /api/client/vps
|
| Users can deploy real QEMU virtual machines from the client area. Ownership,
| quotas and the available OS/plan catalogue are enforced server-side.
|
*/
Route::prefix('/vps')->group(function () {
    Route::get('/', [Client\VpsDeployController::class, 'index'])->name('api:client.vps');
    Route::post('/', [Client\VpsDeployController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('api:client.vps.store');
    Route::patch('/{uuid}', [Client\VpsDeployController::class, 'rename'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->middleware('throttle:30,1')
        ->name('api:client.vps.rename');
    Route::get('/operations/{operation}', [Client\VpsDeployController::class, 'status'])
        ->middleware('throttle:120,1')
        ->name('api:client.vps.status');
    Route::get('/{uuid}', [Client\VpsDeployController::class, 'show'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->middleware('throttle:120,1')
        ->name('api:client.vps.show');
    Route::get('/{uuid}/stats', [Client\VpsDeployController::class, 'stats'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->middleware('throttle:120,1')
        ->name('api:client.vps.stats');
    Route::post('/{uuid}/console', [Client\VpsDeployController::class, 'console'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->middleware('throttle:60,1')
        ->name('api:client.vps.console');
    Route::post('/{uuid}/console-token', [Client\VpsDeployController::class, 'consoleToken'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->middleware('throttle:30,1')
        ->name('api:client.vps.console-token');
    Route::post('/{uuid}/tunnel/{action}', [Client\VpsDeployController::class, 'tunnel'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->where('action', 'start|stop|status')
        ->middleware('throttle:30,1')
        ->name('api:client.vps.tunnel');
    Route::get('/{uuid}/credentials', [Client\VpsDeployController::class, 'credentials'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->middleware('throttle:30,1')
        ->name('api:client.vps.credentials');
    Route::get('/{uuid}/background', [Client\VpsDeployController::class, 'background'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->middleware('throttle:60,1')
        ->name('api:client.vps.background');
    Route::post('/{uuid}/background', [Client\VpsDeployController::class, 'updateBackground'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->middleware('throttle:20,1')
        ->name('api:client.vps.background.update');
    Route::delete('/{uuid}/background', [Client\VpsDeployController::class, 'destroyBackground'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->middleware('throttle:20,1')
        ->name('api:client.vps.background.delete');
    Route::get('/{uuid}/backups', [Client\VpsDeployController::class, 'backups'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->middleware('throttle:60,1')
        ->name('api:client.vps.backups');
    Route::post('/{uuid}/backups', [Client\VpsDeployController::class, 'storeBackup'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->middleware('throttle:10,1')
        ->name('api:client.vps.backups.store');
    Route::post('/{uuid}/backups/{backup}/restore', [Client\VpsDeployController::class, 'restoreBackup'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->where('backup', '[0-9]{8}-[0-9]{6}-[a-f0-9]{6}')
        ->middleware('throttle:10,1')
        ->name('api:client.vps.backups.restore');
    Route::delete('/{uuid}/backups/{backup}', [Client\VpsDeployController::class, 'destroyBackup'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->where('backup', '[0-9]{8}-[0-9]{6}-[a-f0-9]{6}')
        ->middleware('throttle:20,1')
        ->name('api:client.vps.backups.destroy');
    Route::get('/{uuid}/files', [Client\VpsFileController::class, 'index'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->middleware('throttle:120,1')
        ->name('api:client.vps.files');
    Route::post('/{uuid}/files', [Client\VpsFileController::class, 'upload'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->middleware('throttle:20,1')
        ->name('api:client.vps.files.upload');
    Route::post('/{uuid}/files/mkdir', [Client\VpsFileController::class, 'mkdir'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->middleware('throttle:30,1')
        ->name('api:client.vps.files.mkdir');
    Route::post('/{uuid}/files/rename', [Client\VpsFileController::class, 'rename'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->middleware('throttle:30,1')
        ->name('api:client.vps.files.rename');
    Route::get('/{uuid}/files/download', [Client\VpsFileController::class, 'download'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->middleware('throttle:60,1')
        ->name('api:client.vps.files.download');
    Route::delete('/{uuid}/files', [Client\VpsFileController::class, 'destroy'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->middleware('throttle:30,1')
        ->name('api:client.vps.files.destroy');
    Route::post('/{uuid}/{action}', [Client\VpsDeployController::class, 'action'])
        ->where('uuid', '[0-9a-f-]{36}')
        ->whereIn('action', ['start', 'stop', 'reboot', 'reinstall', 'destroy'])
        ->middleware('throttle:20,1')
        ->name('api:client.vps.action');
});

/*
|--------------------------------------------------------------------------
| Client Control API
|--------------------------------------------------------------------------
|
| Endpoint: /api/client/servers/{server}
|
*/
Route::group([
    'prefix' => '/servers/{server}',
    'middleware' => [
        ServerSubject::class,
        AuthenticateServerAccess::class,
        ResourceBelongsToServer::class,
    ],
], function () {
    Route::get('/', [Client\Servers\ServerController::class, 'index'])->name('api:client:server.view');
    Route::middleware([ResourceLimit::Websocket->middleware()])
        ->get('/websocket', Client\Servers\WebsocketController::class)
        ->name('api:client:server.ws');
    Route::get('/resources', Client\Servers\ResourceUtilizationController::class)->name('api:client:server.resources');

    Route::get('/background', [Client\Servers\ServerBackgroundController::class, 'show'])->name('api:client:server.background');
    Route::post('/background', [Client\Servers\ServerBackgroundController::class, 'update'])->name('api:client:server.background.update');
    Route::delete('/background', [Client\Servers\ServerBackgroundController::class, 'destroy'])->name('api:client:server.background.delete');
    Route::get('/activity', Client\Servers\ActivityLogController::class)->name('api:client:server.activity');

    Route::group(['prefix' => '/ai', 'middleware' => ['throttle:ai']], function () {
        Route::get('/status', [Client\Servers\AiController::class, 'status'])->name('api:client:server.ai.status');
        Route::get('/history', [Client\Servers\AiController::class, 'history'])->name('api:client:server.ai.history');
        Route::delete('/history', [Client\Servers\AiController::class, 'clear'])->name('api:client:server.ai.clear');
        Route::post('/chat', [Client\Servers\AiController::class, 'chat'])->name('api:client:server.ai.chat');
        Route::post('/diagnose', [Client\Servers\AiController::class, 'diagnose'])->name('api:client:server.ai.diagnose');
    });

    Route::post('/command', [Client\Servers\CommandController::class, 'index']);
    Route::post('/power', [Client\Servers\PowerController::class, 'index']);

    Route::group(['prefix' => '/minecraft'], function () {
        Route::get('/', [Client\Servers\MinecraftController::class, 'index']);
        Route::get('/plugins', [Client\Servers\MinecraftController::class, 'searchPlugins']);
        Route::post('/plugins', [Client\Servers\MinecraftController::class, 'installPlugin']);
        Route::delete('/plugins', [Client\Servers\MinecraftController::class, 'deletePlugin']);
        Route::get('/players', [Client\Servers\MinecraftController::class, 'players']);
        Route::post('/players', [Client\Servers\MinecraftController::class, 'updatePlayer']);
        Route::get('/properties', [Client\Servers\MinecraftController::class, 'properties']);
        Route::put('/properties', [Client\Servers\MinecraftController::class, 'updateProperties']);
    });

    Route::group(['prefix' => '/routing'], function () {
        Route::get('/', [Client\Servers\RoutingController::class, 'index']);
        Route::post('/start', [Client\Servers\RoutingController::class, 'start']);
        Route::post('/stop', [Client\Servers\RoutingController::class, 'stop']);
        Route::get('/logs', [Client\Servers\RoutingController::class, 'logs']);
    });

    Route::group(['prefix' => '/vps'], function () {
        Route::get('/', [Client\Servers\VpsController::class, 'index']);
        Route::post('/tunnel', [Client\Servers\VpsController::class, 'tunnel']);
        Route::post('/exec', [Client\Servers\VpsController::class, 'exec']);
        Route::get('/exec/{id}', [Client\Servers\VpsController::class, 'execStatus']);
    });

    Route::group(['prefix' => '/databases'], function () {
        Route::get('/', [Client\Servers\DatabaseController::class, 'index']);
        Route::middleware([ResourceLimit::Database->middleware()])
            ->post('/', [Client\Servers\DatabaseController::class, 'store']);
        Route::post('/{database}/rotate-password', [Client\Servers\DatabaseController::class, 'rotatePassword']);
        Route::delete('/{database}', [Client\Servers\DatabaseController::class, 'delete']);
    });

    Route::group(['prefix' => '/files'], function () {
        Route::get('/list', [Client\Servers\FileController::class, 'directory']);
        Route::get('/contents', [Client\Servers\FileController::class, 'contents']);
        Route::get('/download', [Client\Servers\FileController::class, 'download']);
        Route::put('/rename', [Client\Servers\FileController::class, 'rename']);
        Route::post('/copy', [Client\Servers\FileController::class, 'copy']);
        Route::post('/write', [Client\Servers\FileController::class, 'write']);
        Route::post('/compress', [Client\Servers\FileController::class, 'compress']);
        Route::post('/decompress', [Client\Servers\FileController::class, 'decompress']);
        Route::post('/delete', [Client\Servers\FileController::class, 'delete']);
        Route::post('/create-folder', [Client\Servers\FileController::class, 'create']);
        Route::post('/chmod', [Client\Servers\FileController::class, 'chmod']);
        Route::middleware([ResourceLimit::FilePull->middleware()])
            ->post('/pull', [Client\Servers\FileController::class, 'pull']);
        Route::get('/upload', Client\Servers\FileUploadController::class);
    });

    Route::group(['prefix' => '/schedules'], function () {
        Route::get('/', [Client\Servers\ScheduleController::class, 'index']);
        Route::middleware([ResourceLimit::Schedule->middleware()])
            ->post('/', [Client\Servers\ScheduleController::class, 'store']);
        Route::get('/{schedule}', [Client\Servers\ScheduleController::class, 'view']);
        Route::post('/{schedule}', [Client\Servers\ScheduleController::class, 'update']);
        Route::post('/{schedule}/execute', [Client\Servers\ScheduleController::class, 'execute']);
        Route::delete('/{schedule}', [Client\Servers\ScheduleController::class, 'delete']);

        Route::post('/{schedule}/tasks', [Client\Servers\ScheduleTaskController::class, 'store']);
        Route::post('/{schedule}/tasks/{task}', [Client\Servers\ScheduleTaskController::class, 'update']);
        Route::delete('/{schedule}/tasks/{task}', [Client\Servers\ScheduleTaskController::class, 'delete']);
    });

    Route::group(['prefix' => '/network'], function () {
        Route::get('/allocations', [Client\Servers\NetworkAllocationController::class, 'index']);
        Route::middleware([ResourceLimit::Allocation->middleware()])
            ->post('/allocations', [Client\Servers\NetworkAllocationController::class, 'store']);
        Route::post('/allocations/{allocation}', [Client\Servers\NetworkAllocationController::class, 'update']);
        Route::post('/allocations/{allocation}/primary', [Client\Servers\NetworkAllocationController::class, 'setPrimary']);
        Route::delete('/allocations/{allocation}', [Client\Servers\NetworkAllocationController::class, 'delete']);
    });

    Route::group(['prefix' => '/users'], function () {
        Route::get('/', [Client\Servers\SubuserController::class, 'index']);
        Route::middleware([ResourceLimit::Subuser->middleware()])
            ->post('/', [Client\Servers\SubuserController::class, 'store']);
        Route::get('/{user}', [Client\Servers\SubuserController::class, 'view']);
        Route::post('/{user}', [Client\Servers\SubuserController::class, 'update']);
        Route::delete('/{user}', [Client\Servers\SubuserController::class, 'delete']);
    });

    Route::group(['prefix' => '/backups'], function () {
        Route::get('/', [Client\Servers\BackupController::class, 'index']);
        Route::post('/', [Client\Servers\BackupController::class, 'store']);
        Route::get('/{backup}', [Client\Servers\BackupController::class, 'view']);
        Route::get('/{backup}/download', [Client\Servers\BackupController::class, 'download']);
        Route::post('/{backup}/lock', [Client\Servers\BackupController::class, 'toggleLock']);
        Route::middleware([ResourceLimit::Backup->middleware()])
            ->post('/{backup}/restore', [Client\Servers\BackupController::class, 'restore']);
        Route::delete('/{backup}', [Client\Servers\BackupController::class, 'delete']);
    });

    Route::group(['prefix' => '/startup'], function () {
        Route::get('/', [Client\Servers\StartupController::class, 'index']);
        Route::put('/variable', [Client\Servers\StartupController::class, 'update']);
    });

    Route::group(['prefix' => '/settings'], function () {
        Route::post('/rename', [Client\Servers\SettingsController::class, 'rename']);
        Route::post('/reinstall', [Client\Servers\SettingsController::class, 'reinstall']);
        Route::put('/docker-image', [Client\Servers\SettingsController::class, 'dockerImage']);
    });
});
