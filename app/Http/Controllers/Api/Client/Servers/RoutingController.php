<?php

namespace Pterodactyl\Http\Controllers\Api\Client\Servers;

use Throwable;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Permission;
use Pterodactyl\Facades\Activity;
use Illuminate\Http\Request;
use Pterodactyl\Services\Routing\ServerRoutingService;
use Pterodactyl\Http\Controllers\Api\Client\ClientApiController;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class RoutingController extends ClientApiController
{
    public function __construct(private ServerRoutingService $routing)
    {
        parent::__construct();
    }

    public function index(Request $request, Server $server): array
    {
        $this->require($request, $server, Permission::ACTION_ROUTING_READ);

        return $this->routing->status($server);
    }

    public function start(Request $request, Server $server): array
    {
        $this->require($request, $server, Permission::ACTION_ROUTING_START);

        $data = $request->validate([
            'provider' => 'required|string|in:pinggy,bore,minekube',
        ]);

        try {
            $status = $this->routing->start($server, (string) $data['provider']);
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            throw new BadRequestHttpException($exception->getMessage());
        } catch (Throwable $exception) {
            throw new BadRequestHttpException('Could not start routing: ' . $exception->getMessage());
        }

        Activity::event('server:routing.start')
            ->property('provider', $data['provider'])
            ->property('address', $status['address'] ?? null)
            ->log();

        return $status;
    }

    public function stop(Request $request, Server $server): array
    {
        $this->require($request, $server, Permission::ACTION_ROUTING_STOP);

        $status = $this->routing->stop($server);

        Activity::event('server:routing.stop')->log();

        return $status;
    }

    public function logs(Request $request, Server $server): array
    {
        $this->require($request, $server, Permission::ACTION_ROUTING_READ);

        return ['logs' => $this->routing->log($server)];
    }

    private function require(Request $request, Server $server, string $permission): void
    {
        if (!$request->user() || !$request->user()->can($permission, $server)) {
            throw new AccessDeniedHttpException('You do not have permission to do that.');
        }
    }
}
