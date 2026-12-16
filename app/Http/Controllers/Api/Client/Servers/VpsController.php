<?php

namespace Pterodactyl\Http\Controllers\Api\Client\Servers;

use Throwable;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Permission;
use Pterodactyl\Facades\Activity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Services\Vps\VpsAccessService;
use Pterodactyl\Http\Controllers\Api\Client\ClientApiController;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class VpsController extends ClientApiController
{
    public function __construct(private VpsAccessService $vps)
    {
        parent::__construct();
    }

    public function index(Request $request, Server $server): array
    {
        $this->require($request, $server, Permission::ACTION_VPS_READ);

        return $this->vps->status($server);
    }

    public function tunnel(Request $request, Server $server): array
    {
        $this->require($request, $server, Permission::ACTION_VPS_TUNNEL);

        $data = $request->validate([
            'provider' => 'required|string|in:sshx,tmate',
            'action' => 'required|string|in:start,stop',
        ]);

        try {
            $status = $data['action'] === 'start'
                ? $this->vps->start($server, (string) $data['provider'])
                : $this->vps->stop($server, (string) $data['provider']);
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            throw new BadRequestHttpException($exception->getMessage());
        } catch (Throwable $exception) {
            throw new BadRequestHttpException('Could not control the tunnel: ' . $exception->getMessage());
        }

        Activity::event(sprintf('server:vps.tunnel.%s', $data['action']))
            ->property('provider', $data['provider'])
            ->log();

        return $status;
    }

    public function exec(Request $request, Server $server): JsonResponse
    {
        $this->require($request, $server, Permission::ACTION_VPS_EXEC);

        $data = $request->validate([
            'command' => 'required|string|max:16000',
        ]);

        try {
            $id = $this->vps->exec($server, (string) $data['command']);
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            throw new BadRequestHttpException($exception->getMessage());
        }

        Activity::event('server:vps.exec')
            ->property('command', mb_substr((string) $data['command'], 0, 500))
            ->log();

        return new JsonResponse(['id' => $id, 'done' => false]);
    }

    public function execStatus(Request $request, Server $server, string $id): JsonResponse
    {
        $this->require($request, $server, Permission::ACTION_VPS_EXEC);

        try {
            return new JsonResponse($this->vps->execStatus($server, $id));
        } catch (\InvalidArgumentException $exception) {
            throw new BadRequestHttpException($exception->getMessage());
        }
    }

    private function require(Request $request, Server $server, string $permission): void
    {
        if (!$request->user() || !$request->user()->can($permission, $server)) {
            throw new AccessDeniedHttpException('You do not have permission to use the VPS tools.');
        }
    }
}
