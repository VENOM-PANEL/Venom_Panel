<?php

namespace Pterodactyl\Http\Controllers\Api\Client\Servers;

use Pterodactyl\Models\Server;
use Pterodactyl\Models\Permission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Http\Controllers\Api\Client\ClientApiController;
use Pterodactyl\Services\Servers\ServerBackgroundService;

class ServerBackgroundController extends ClientApiController
{
    public function __construct(private ServerBackgroundService $backgrounds)
    {
        parent::__construct();
    }

    public function show(Request $request, Server $server): JsonResponse
    {
        $this->authorizeChange($request, $server);

        return new JsonResponse([
            'background' => $this->backgrounds->url($server->background),
            'stored' => $server->background,
        ]);
    }

    public function update(Request $request, Server $server): JsonResponse
    {
        $this->authorizeChange($request, $server);

        try {
            if ($request->hasFile('background')) {
                $path = $this->backgrounds->upload($server, $request->file('background'));
            } elseif ($request->filled('url')) {
                $path = $this->backgrounds->setUrl($server, (string) $request->input('url'));
            } else {
                return new JsonResponse(['error' => 'Upload an image or provide a URL.'], 422);
            }
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        }

        return new JsonResponse([
            'background' => $this->backgrounds->url($path),
            'stored' => $path,
        ]);
    }

    public function destroy(Request $request, Server $server): JsonResponse
    {
        $this->authorizeChange($request, $server);
        $this->backgrounds->clear($server);

        return new JsonResponse(['background' => null]);
    }

    private function authorizeChange(Request $request, Server $server): void
    {
        $user = $request->user();

        if (
            !$user->root_admin
            && $user->id !== $server->owner_id
            && !$user->can(Permission::ACTION_SETTINGS_RENAME, $server)
        ) {
            abort(403, 'You do not have permission to change this server background.');
        }
    }
}
