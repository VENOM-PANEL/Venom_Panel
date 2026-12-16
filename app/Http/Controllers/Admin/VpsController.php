<?php

namespace Pterodactyl\Http\Controllers\Admin;

use Illuminate\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Pterodactyl\Models\VpsInstance;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Services\Vps\RealVpsService;
use Pterodactyl\Services\Vps\VpsCatalogService;
use Pterodactyl\Services\Vps\VpsConsoleService;
use Pterodactyl\Services\Vps\VpsGuestService;

class VpsController extends Controller
{
    public function __construct(
        private RealVpsService $vps,
        private VpsCatalogService $catalog,
        private VpsGuestService $guest,
        private VpsConsoleService $consoleTickets,
    ) {
    }

    public function index(): View
    {
        $instances = $this->vps->allInstances();
        $this->pruneStaleRows($instances);

        return view('admin.vps.index', [
            'capabilities' => $this->vps->capabilities(),
            'instances' => $instances,
            'queue' => $this->vps->allPendingCreates(),
            'nodes' => \Pterodactyl\Models\Node::query()->orderBy('id')->get(['id', 'name', 'fqdn']),
            'users' => \Pterodactyl\Models\User::query()->orderBy('username')->get(['id', 'username', 'email']),
            'catalogue' => [
                'plans' => $this->catalog->plans(),
                'images' => $this->catalog->images(),
            ],
        ]);
    }

    public function data(): JsonResponse
    {
        $instances = $this->vps->allInstances();
        $this->pruneStaleRows($instances);

        return new JsonResponse([
            'capabilities' => $this->vps->capabilities(),
            'instances' => $instances,
            'queue' => $this->vps->allPendingCreates(),
            'generated_at' => time(),
        ]);
    }

    /**
     * Destroying a VM from the admin page removes it from the helper but the
     * ownership row is kept until its operation completes. Reconcile here so
     * admin lists and client quotas never keep a ghost row.
     *
     * @param array<int, array<string, mixed>> $instances
     */
    private function pruneStaleRows(array $instances): void
    {
        $byUuid = collect($instances)->keyBy('uuid');
        $rows = VpsInstance::query()->get();
        if ($rows->isEmpty()) {
            return;
        }

        foreach ($rows as $row) {
            $nodeId = $row->node_id ? (int) $row->node_id : null;
            $backend = $this->vps->forNode($nodeId);
            if (!($backend->capabilities()['ok'] ?? false)) {
                continue;
            }
            if ($byUuid->has($row->uuid)) {
                continue;
            }
            $stale = $row->created_at !== null && $row->created_at->diffInSeconds(now()) > 180;

            if ($row->operation) {
                try {
                    $status = $backend->status($row->operation);
                } catch (\Throwable) {
                    continue;
                }
                if (!($status['done'] ?? false)) {
                    continue;
                }
                if ($row->action !== 'destroy' && ($status['ok'] ?? true) !== false && !$stale) {
                    continue;
                }
            } elseif (!$stale) {
                continue;
            }

            $row->delete();
        }
    }

    public function agent()
    {
        $path = base_path('agent.py');
        abort_unless(is_file($path), 404, 'agent.py is not installed on this panel.');

        return response()->download($path, 'agent.py', ['Content-Type' => 'text/x-python']);
    }

    public function show(string $uuid): View
    {
        $row = VpsInstance::query()->with('user')->where('uuid', $uuid)->first();
        $backend = $this->vps->forNode($row?->node_id ? (int) $row->node_id : null);
        $live = $backend->instance($uuid);
        if ($live === null && $row !== null) {
            $stale = $row->created_at !== null && $row->created_at->diffInSeconds(now()) > 180;
            if ($row->operation) {
                try {
                    $status = $backend->status($row->operation);
                    if (($status['done'] ?? false)
                        && ($row->action === 'destroy' || ($status['ok'] ?? true) === false || $stale)) {
                        $row->delete();
                        $row = null;
                    }
                } catch (\Throwable) {
                    // Keep the page available while the helper is unreachable.
                }
            } elseif ($stale) {
                $row->delete();
                $row = null;
            }
        }
        abort_if($row === null && $live === null, 404, 'That VPS does not exist on this node.');

        return view('admin.vps.show', [
            'uuid' => $uuid,
            'row' => $row,
            'instance' => $live,
            'capabilities' => $this->vps->capabilities(),
            'images' => $this->catalog->images(true),
        ]);
    }

    public function stats(Request $request, string $uuid): JsonResponse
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

    public function consoleToken(string $uuid): JsonResponse
    {
        try {
            return new JsonResponse($this->consoleTickets->issueForAdmin($uuid));
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 404);
        } catch (\RuntimeException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 409);
        }
    }

    public function console(Request $request, string $uuid): JsonResponse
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

    public function update(Request $request, string $uuid): JsonResponse
    {
        $row = VpsInstance::query()->where('uuid', $uuid)->first();
        $backend = $this->vps->forNode($row?->node_id ? (int) $row->node_id : null);
        if ($row === null && $backend->instance($uuid) === null) {
            return new JsonResponse(['error' => 'That VPS does not exist on this node.'], 404);
        }

        $capabilities = $backend->capabilities();
        $data = $request->validate([
            'name' => 'nullable|string|max:64',
            'hostname' => 'nullable|string|max:64',
            'memory_mb' => 'nullable|integer|min:256|max:' . max(512, (int) ($capabilities['memory_mb'] ?? 4096)),
            'vcpu' => 'nullable|integer|min:1|max:' . max(1, (int) ($capabilities['cpus'] ?? 8)),
            'autostart' => 'nullable|boolean',
        ]);
        $data = array_filter($data, fn ($value) => $value !== null);

        if (empty($data)) {
            return new JsonResponse(['error' => 'Nothing to update.'], 422);
        }

        try {
            $instance = $backend->updateConfig($uuid, $data);
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        } catch (\RuntimeException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 409);
        }

        if ($row !== null) {
            $row->fill(array_intersect_key($data, array_flip(['name', 'hostname', 'memory_mb', 'vcpu'])));
            $row->save();
        }

        $warning = null;
        if (isset($data['hostname']) && $row !== null && $row->os === 'linux') {
            try {
                $this->guest->exec(
                    $request->user(),
                    $uuid,
                    'sudo hostnamectl set-hostname ' . escapeshellarg((string) $data['hostname'])
                );
            } catch (\Throwable $exception) {
                $warning = 'Saved in the panel, but the running guest hostname could not be changed yet.';
            }
        }

        return new JsonResponse(['ok' => true, 'instance' => $instance, 'warning' => $warning]);
    }

    public function store(Request $request): JsonResponse
    {
        $ownerId = (int) ($request->input('user_id') ?: $request->user()->id);
        $owner = \Pterodactyl\Models\User::query()->find($ownerId);
        if ($owner === null) {
            return new JsonResponse(['error' => 'Choose a valid user to own this VPS.'], 422);
        }

        $username = strtolower(trim((string) $request->input('username', 'venom'))) ?: 'venom';
        if (!preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $username)
            || in_array($username, \Pterodactyl\Services\Vps\UserVpsService::RESERVED_USERNAMES, true)) {
            return new JsonResponse(['error' => 'Choose a valid, non-reserved guest username.'], 422);
        }

        $nodeId = $request->filled('node_id') ? (int) $request->input('node_id') : null;
        if ($nodeId !== null && \Pterodactyl\Models\Node::query()->whereKey($nodeId)->doesntExist()) {
            return new JsonResponse(['error' => 'Choose a valid node.'], 422);
        }
        $backend = $this->vps->forNode($nodeId);

        try {
            $result = $backend->create($request->only([
                'name', 'hostname', 'os', 'image', 'image_url',
                'memory_mb', 'vcpu', 'disk_gb', 'ssh_key', 'password',
            ]) + ['username' => $username]);
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        } catch (\RuntimeException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 409);
        }

        try {
            VpsInstance::query()->create([
                'uuid' => $result['uuid'],
                'user_id' => $owner->id,
                'node_id' => $nodeId,
                'name' => (string) $request->input('name'),
                'hostname' => (string) ($request->input('hostname') ?: ''),
                'ssh_username' => $username,
                'os' => (string) ($request->input('os') ?: 'linux'),
                'image' => (string) ($request->input('image') ?: 'debian-12'),
                'memory_mb' => (int) $request->input('memory_mb', 2048),
                'vcpu' => (int) $request->input('vcpu', 2),
                'disk_gb' => (int) $request->input('disk_gb', 20),
                'operation' => $result['operation'],
                'action' => 'create',
            ]);
        } catch (\Throwable $exception) {
            try {
                $backend->action($result['uuid'], 'destroy');
            } catch (\Throwable) {
                // The VM may not exist yet; nothing else to clean up.
            }
            report($exception);

            return new JsonResponse(['error' => 'The VM was queued but its ownership row could not be saved.'], 500);
        }

        return new JsonResponse([
            'operation' => $result['operation'],
            'uuid' => $result['uuid'],
            'user' => $owner->username,
            'message' => 'Provisioning queued for ' . $owner->username . '. The VM will appear below as soon as the helper starts it.',
        ], 202);
    }

    public function action(Request $request, string $uuid, string $action): JsonResponse
    {
        $options = [];
        if ($action === 'reinstall' && $request->filled('image')) {
            $key = (string) $request->input('image');
            $image = collect($this->catalog->images(true))->firstWhere('key', $key);
            if (!is_array($image)) {
                return new JsonResponse(['error' => 'Choose a supported operating system.'], 422);
            }
            $row = VpsInstance::query()->where('uuid', $uuid)->first();
            $diskGb = (int) ($row->disk_gb ?? 0);
            if ($diskGb > 0 && $diskGb < (int) $image['min_disk_gb']) {
                return new JsonResponse([
                    'error' => sprintf('%s needs at least %d GB disk; this VPS has %d GB.', $image['label'], $image['min_disk_gb'], $diskGb),
                ], 422);
            }
            $options = [
                'image' => (string) ($image['image'] ?? $image['key']),
                'image_url' => (string) ($image['image_url'] ?? ''),
                'os' => (string) $image['os'],
            ];
        }

        try {
            $row = VpsInstance::query()->where('uuid', $uuid)->first();
            $backend = $this->vps->forNode($row?->node_id ? (int) $row->node_id : null);
            $operation = $backend->action($uuid, $action, $options);
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        } catch (\RuntimeException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 409);
        }

        $row = VpsInstance::query()->where('uuid', $uuid)->first();
        if ($row !== null) {
            $row->action = $action;
            $row->operation = $operation;
            if ($action === 'reinstall' && $request->filled('image')) {
                $row->image = (string) $request->input('image');
                $row->os = (string) $options['os'];
            }
            $row->save();
        }

        return new JsonResponse([
            'operation' => $operation,
            'message' => ucfirst($action) . ' queued for this VPS.',
        ], 202);
    }

    public function status(string $operation): JsonResponse
    {
        try {
            $nodeId = $this->vps->nodeIdForOperation($operation);
            $backend = $nodeId !== null ? $this->vps->forNode($nodeId) : $this->vps;

            return new JsonResponse($backend->status($operation));
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        } catch (\RuntimeException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 404);
        }
    }

    public function cancelQueue(string $operation): JsonResponse
    {
        try {
            $removed = $this->vps->cancelPendingCreateAny($operation);
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        }

        if ($removed) {
            VpsInstance::query()->where('operation', $operation)->delete();
        }

        return new JsonResponse([
            'cancelled' => $removed,
            'message' => $removed ? 'Queued deployment cancelled.' : 'That deployment already started or does not exist.',
        ]);
    }

    public function pullImage(Request $request): JsonResponse
    {
        $data = $request->validate([
            'image' => 'required|string|max:64',
            'image_url' => 'nullable|string|max:2048',
            'node_id' => 'nullable|integer|exists:nodes,id',
        ]);

        try {
            $backend = $this->vps->forNode(isset($data['node_id']) ? (int) $data['node_id'] : null);
            $operation = $backend->pullImage((string) $data['image'], (string) ($data['image_url'] ?? ''));
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        } catch (\RuntimeException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 409);
        }

        return new JsonResponse(['operation' => $operation, 'message' => 'Image download queued.'], 202);
    }
}
