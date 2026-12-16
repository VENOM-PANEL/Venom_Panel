<?php

namespace Pterodactyl\Http\Controllers\Api\Client;

use Illuminate\Http\JsonResponse;
use Pterodactyl\Services\Vps\RealVpsService;
use Pterodactyl\Services\Vps\UserVpsService;
use Pterodactyl\Services\Vps\VpsConsoleService;
use Pterodactyl\Services\Vps\VpsGuestService;
use Pterodactyl\Models\VpsInstance;
use Pterodactyl\Http\Requests\Api\Client\ClientApiRequest;

/**
 * Client-area VPS deployment endpoints. Every call is scoped to the
 * authenticated user; administrators can also see and manage all VMs.
 */
class VpsDeployController extends ClientApiController
{
    public function __construct(
        private UserVpsService $vps,
        private RealVpsService $realVps,
        private VpsGuestService $guest,
        private VpsConsoleService $consoleTickets,
    ) {
        parent::__construct();
    }

    public function index(ClientApiRequest $request): JsonResponse
    {
        $user = $request->user();
        $onlyOwn = $request->query('scope') === 'own';
        // Reconcile first so the quota in the response reflects destroyed VMs.
        $instances = $this->vps->instances($user, $onlyOwn);

        // The dashboard only needs the nodes that own this user's machines.
        // Probing a dead remote node here used to add seconds to every
        // dashboard load. The deploy page omits `scope`, so it still sees the
        // full catalogue.
        $nodeIds = null;
        if ($onlyOwn || !$user->root_admin) {
            $nodeIds = VpsInstance::query()
                ->where('user_id', $user->id)
                ->pluck('node_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
        }

        $data = $this->vps->catalog($user, $nodeIds);
        $data['instances'] = $instances;
        $data['node_host'] = $request->getHost();

        return new JsonResponse($data);
    }

    public function store(ClientApiRequest $request): JsonResponse
    {
        if (!$this->vps->deployEnabled()) {
            return new JsonResponse(['error' => 'VPS deployment is currently disabled by an administrator.'], 403);
        }

        $data = $request->validate([
            'name' => 'required|string|max:64',
            'hostname' => 'nullable|string|max:64',
            'node_id' => 'nullable|integer|exists:nodes,id',
            'ssh_username' => 'nullable|string|max:32',
            'plan' => 'required|string|max:32',
            'image' => 'required|string|max:32',
            'image_url' => 'nullable|string|max:2048',
            'ssh_key' => 'nullable|string|max:4096',
            'password' => 'nullable|string|max:128',
        ]);

        try {
            $result = $this->vps->create($request->user(), $data);
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        } catch (\RuntimeException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 409);
        }

        return new JsonResponse([
            'operation' => $result['operation'],
            'uuid' => $result['uuid'],
            'message' => 'Deployment queued. Your VPS will appear here as soon as it starts.',
        ], 202);
    }

    public function show(ClientApiRequest $request, string $uuid): JsonResponse
    {
        try {
            $catalog = $this->vps->catalog($request->user());

            return new JsonResponse([
                'instance' => $this->vps->instance($request->user(), $uuid),
                'node_host' => $this->vps->nodeHostForUuid($uuid),
                'images' => $catalog['images'],
            ]);
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 404);
        }
    }

    public function stats(ClientApiRequest $request, string $uuid): JsonResponse
    {
        try {
            return new JsonResponse($this->guest->metrics($request->user(), $uuid));
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 404);
        } catch (\Throwable $exception) {
            report($exception);

            return new JsonResponse(['error' => 'Could not read live VPS statistics.'], 502);
        }
    }

    public function console(ClientApiRequest $request, string $uuid): JsonResponse
    {
        $data = $request->validate(['command' => 'required|string|max:4000']);

        try {
            return new JsonResponse($this->guest->exec($request->user(), $uuid, (string) $data['command']));
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        } catch (\RuntimeException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 409);
        } catch (\Throwable $exception) {
            report($exception);

            return new JsonResponse(['error' => 'The guest console is unavailable right now.'], 502);
        }
    }

    public function consoleToken(ClientApiRequest $request, string $uuid): JsonResponse
    {
        try {
            return new JsonResponse($this->consoleTickets->issueForUser($request->user(), $uuid));
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 404);
        } catch (\RuntimeException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 409);
        }
    }

    public function tunnel(ClientApiRequest $request, string $uuid, string $action): JsonResponse
    {
        if (!in_array($action, ['start', 'stop', 'status'], true)) {
            return new JsonResponse(['error' => 'Unsupported tunnel action.'], 422);
        }

        $options = $request->validate([
            'provider' => 'sometimes|string|in:pinggy,localhost.run',
            'mode' => 'sometimes|string|in:tcp,http',
            'guest_port' => 'sometimes|integer|min:1|max:65535',
        ]);

        try {
            return new JsonResponse($this->vps->tunnel($request->user(), $uuid, $action, $options));
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 404);
        } catch (\RuntimeException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 409);
        } catch (\Throwable $exception) {
            report($exception);

            return new JsonResponse(['error' => 'The public tunnel is unavailable right now.'], 502);
        }
    }

    public function credentials(ClientApiRequest $request, string $uuid): JsonResponse
    {
        try {
            $credentials = $this->vps->credentials($request->user(), $uuid);
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 404);
        } catch (\RuntimeException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 502);
        }

        $credentials['host'] = $this->vps->nodeHostForUuid($uuid);

        return new JsonResponse($credentials);
    }

    public function backups(ClientApiRequest $request, string $uuid): JsonResponse
    {
        try {
            return new JsonResponse(['backups' => $this->vps->backups($request->user(), $uuid)]);
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 404);
        } catch (\RuntimeException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 502);
        }
    }

    public function storeBackup(ClientApiRequest $request, string $uuid): JsonResponse
    {
        $data = $request->validate(['label' => 'nullable|string|max:80']);

        try {
            $operation = $this->vps->createBackup($request->user(), $uuid, (string) ($data['label'] ?? ''));
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        } catch (\RuntimeException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 409);
        }

        return new JsonResponse(['operation' => $operation, 'message' => 'Backup queued.'], 202);
    }

    public function restoreBackup(ClientApiRequest $request, string $uuid, string $backup): JsonResponse
    {
        try {
            $operation = $this->vps->restoreBackup($request->user(), $uuid, $backup);
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        } catch (\RuntimeException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 409);
        }

        return new JsonResponse(['operation' => $operation, 'message' => 'Restore queued.'], 202);
    }

    public function destroyBackup(ClientApiRequest $request, string $uuid, string $backup): JsonResponse
    {
        try {
            return new JsonResponse($this->vps->deleteBackup($request->user(), $uuid, $backup));
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        } catch (\RuntimeException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 502);
        }
    }

    public function rename(ClientApiRequest $request, string $uuid): JsonResponse
    {
        $data = $request->validate([
            'name' => 'nullable|string|max:64',
            'autostart' => 'nullable|boolean',
            'memory_mb' => 'nullable|integer|min:256|max:65536',
            'vcpu' => 'nullable|integer|min:1|max:64',
        ]);
        if (
            !array_key_exists('name', $data)
            && !array_key_exists('autostart', $data)
            && !array_key_exists('memory_mb', $data)
            && !array_key_exists('vcpu', $data)
        ) {
            return new JsonResponse(['error' => 'Nothing to update.'], 422);
        }

        try {
            $instance = $this->vps->updateSettings($request->user(), $uuid, $data);
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        } catch (\RuntimeException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 502);
        }

        return new JsonResponse(['ok' => true, 'instance' => $instance]);
    }

    public function action(ClientApiRequest $request, string $uuid, string $action): JsonResponse
    {
        $options = [];
        if ($action === 'reinstall') {
            $data = $request->validate(['image' => 'nullable|string|max:64']);
            if (!empty($data['image'])) {
                $options['image'] = (string) $data['image'];
            }
        }

        try {
            $operation = $this->vps->action($request->user(), $uuid, $action, $options);
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        } catch (\RuntimeException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 409);
        }

        return new JsonResponse([
            'operation' => $operation,
            'message' => ucfirst($action) . ' queued.',
        ], 202);
    }

    public function status(ClientApiRequest $request, string $operation): JsonResponse
    {
        try {
            return new JsonResponse($this->realVps->status($operation));
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        }
    }

    public function background(ClientApiRequest $request, string $uuid): JsonResponse
    {
        try {
            return new JsonResponse($this->vps->background($request->user(), $uuid));
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 404);
        }
    }

    public function updateBackground(ClientApiRequest $request, string $uuid): JsonResponse
    {
        $request->validate([
            'background' => 'nullable|file|max:16384',
            'url' => 'nullable|string|max:2048',
        ]);

        try {
            $url = $this->vps->setBackground(
                $request->user(),
                $uuid,
                $request->file('background'),
                $request->input('url')
            );
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        }

        return new JsonResponse(['background' => $url]);
    }

    public function destroyBackground(ClientApiRequest $request, string $uuid): JsonResponse
    {
        try {
            $this->vps->clearBackground($request->user(), $uuid);
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 404);
        }

        return new JsonResponse(['background' => null]);
    }
}
