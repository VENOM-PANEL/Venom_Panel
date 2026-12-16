<?php

namespace Pterodactyl\Http\Controllers\Api\Client\Servers;

use Throwable;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Permission;
use Pterodactyl\Facades\Activity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Services\Minecraft\MinecraftService;
use Pterodactyl\Repositories\Wings\DaemonFileRepository;
use Pterodactyl\Http\Controllers\Api\Client\ClientApiController;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class MinecraftController extends ClientApiController
{
    public function __construct(
        private MinecraftService $minecraft,
        private DaemonFileRepository $files,
    ) {
        parent::__construct();
    }

    public function index(Request $request, Server $server): array
    {
        $this->require($request, $server, Permission::ACTION_MINECRAFT_READ);

        return [
            'is_minecraft' => $this->minecraft->isMinecraft($server),
            'loader' => $this->minecraft->loader($server),
            'installed_plugins' => $this->minecraft->installedPlugins($server),
            'players' => $this->minecraft->players($server),
            'properties' => $this->minecraft->properties($server),
        ];
    }

    public function searchPlugins(Request $request, Server $server): array
    {
        $this->require($request, $server, Permission::ACTION_MINECRAFT_READ);

        $query = (string) $request->query('query', '');
        if (trim($query) === '') {
            return ['data' => []];
        }

        return ['data' => $this->minecraft->searchPlugins($server, $query)];
    }

    public function installPlugin(Request $request, Server $server): JsonResponse
    {
        $this->require($request, $server, Permission::ACTION_MINECRAFT_PLUGINS);

        $data = $request->validate([
            'project_id' => 'required|string|max:120',
            'project_slug' => 'nullable|string|max:120',
        ]);

        $result = $this->minecraft->installPlugin(
            $server,
            (string) $data['project_id'],
            $data['project_slug'] ?? null
        );

        Activity::event('server:minecraft.plugin.install')
            ->property('filename', $result['filename'])
            ->property('version', $result['version'])
            ->log();

        return new JsonResponse([
            'message' => sprintf('Installed %s (%s). Restart the server to load it.', $result['filename'], $result['version']),
            'plugin' => $result,
            'installed_plugins' => $this->minecraft->installedPlugins($server),
        ], 201);
    }

    public function deletePlugin(Request $request, Server $server): JsonResponse
    {
        $this->require($request, $server, Permission::ACTION_MINECRAFT_PLUGINS);

        $data = $request->validate(['filename' => 'required|string|max:255']);

        $filename = basename((string) $data['filename']);
        if (!str_ends_with(strtolower($filename), '.jar')) {
            throw new BadRequestHttpException('Only .jar plugin files can be removed here.');
        }

        $this->files->setServer($server)->deleteFiles('/plugins', [$filename]);

        Activity::event('server:minecraft.plugin.delete')->property('filename', $filename)->log();

        return new JsonResponse([
            'message' => sprintf('Removed %s from the plugins folder.', $filename),
            'installed_plugins' => $this->minecraft->installedPlugins($server),
        ]);
    }

    public function players(Request $request, Server $server): array
    {
        $this->require($request, $server, Permission::ACTION_MINECRAFT_READ);

        return ['data' => $this->minecraft->players($server)];
    }

    public function updatePlayer(Request $request, Server $server): array
    {
        $this->require($request, $server, Permission::ACTION_MINECRAFT_PLAYERS);

        $data = $request->validate([
            'action' => 'required|string|in:whitelist_add,whitelist_remove,op_add,op_remove,ban,unban',
            'name' => 'required|string|max:32',
            'uuid' => 'nullable|string|max:36',
            'reason' => 'nullable|string|max:255',
        ]);

        try {
            $players = $this->minecraft->updatePlayer(
                $server,
                (string) $data['action'],
                (string) $data['name'],
                $data['uuid'] ?? null,
                $data['reason'] ?? null
            );
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            throw new BadRequestHttpException($exception->getMessage());
        }

        Activity::event('server:minecraft.player.update')
            ->property('action', $data['action'])
            ->property('name', $data['name'])
            ->log();

        return ['data' => $players];
    }

    public function properties(Request $request, Server $server): array
    {
        $this->require($request, $server, Permission::ACTION_MINECRAFT_READ);

        return ['data' => $this->minecraft->properties($server)];
    }

    public function updateProperties(Request $request, Server $server): array
    {
        $this->require($request, $server, Permission::ACTION_MINECRAFT_CONFIG);

        $data = $request->validate([
            'properties' => 'required|array',
            'properties.*' => 'nullable|string|max:2048',
        ]);

        $allowed = array_flip(MinecraftService::EDITABLE_PROPERTIES);
        $values = array_intersect_key((array) $data['properties'], $allowed);

        try {
            $properties = $this->minecraft->updateProperties($server, $values);
        } catch (Throwable $exception) {
            throw new BadRequestHttpException('Could not update server.properties: ' . $exception->getMessage());
        }

        Activity::event('server:minecraft.properties.update')
            ->property('keys', array_keys($values))
            ->log();

        return ['data' => $properties];
    }

    private function require(Request $request, Server $server, string $permission): void
    {
        if (!$request->user() || !$request->user()->can($permission, $server)) {
            throw new AccessDeniedHttpException('You do not have permission to do that.');
        }
    }
}
