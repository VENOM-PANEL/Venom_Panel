<?php

namespace Pterodactyl\Http\Controllers\Admin;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\Node;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Pterodactyl\Services\Nodes\NodeCreationService;
use Pterodactyl\Services\Nodes\WingsAutoDeployService;
use Pterodactyl\Services\Allocations\AssignmentService;
use Pterodactyl\Http\Controllers\Controller;

class NodeWingsDeployController extends Controller
{
    public function __construct(
        private WingsAutoDeployService $deployService,
        private NodeCreationService $nodeCreationService,
        private AssignmentService $assignmentService,
    ) {
    }

    /**
     * Queue a Wings deployment for an existing node.
     */
    public function deploy(Request $request, Node $node): JsonResponse
    {
        if (($problem = $this->deployService->helperProblem()) !== null) {
            return response()->json(['error' => $problem], 422);
        }

        if (!$this->deployService->isLocalNode($node)) {
            return response()->json([
                'error' => sprintf(
                    'This one-click installer only runs Wings on the panel host (%s). Node "%s" points at %s. Use "Generate Token" and run the Wings configure command on that node instead.',
                    $this->deployService->panelHost() ?: 'this server',
                    $node->name,
                    $node->fqdn
                ),
            ], 422);
        }

        $queued = $this->deployService->queue($node, $request->user()?->username);

        return response()->json([
            'request_id' => $queued['request_id'],
            'node_id' => $node->id,
            'message' => 'Deployment queued. This can take a few minutes on a fresh server.',
        ], 202);
    }

    /**
     * One-click: make sure a local location + node + allocation exist, then
     * install and start Wings on this machine.
     */
    public function autoSetup(Request $request): JsonResponse
    {
        if (($problem = $this->deployService->helperProblem()) !== null) {
            return response()->json(['error' => $problem], 422);
        }

        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: $request->getHost();
        $scheme = parse_url((string) config('app.url'), PHP_URL_SCHEME) ?: 'http';

        $location = Location::query()->orderBy('id')->first();
        if (!$location) {
            $location = Location::query()->create([
                'short' => 'local',
                'long' => 'Local Node',
            ]);
        }

        $node = Node::query()
            ->where('fqdn', $host)
            ->where('scheme', $scheme)
            ->first();

        if (!$node) {
            $memory = $this->detectMemoryMiB();
            $disk = $this->detectDiskMiB(base_path());

            $node = $this->nodeCreationService->handle([
                'name' => 'Local Node',
                'description' => 'Created automatically on ' . gethostname(),
                'location_id' => $location->id,
                'public' => true,
                'fqdn' => $host,
                'scheme' => $scheme,
                'behind_proxy' => false,
                'memory' => $memory,
                'memory_overallocate' => 0,
                'disk' => $disk,
                'disk_overallocate' => 0,
                'upload_size' => 100,
                'daemonBase' => '/var/lib/pterodactyl/volumes',
                'daemonSFTP' => 2022,
                'daemonListen' => 8080,
                'maintenance_mode' => false,
            ]);
        }

        if ($node->allocations()->count() === 0) {
            try {
                $this->assignmentService->handle($node, [
                    'allocation_ip' => '0.0.0.0',
                    'allocation_alias' => null,
                    'allocation_ports' => ['25565-25575'],
                ]);
            } catch (\Throwable $exception) {
                // Allocation creation is convenience only; never block the deploy.
                report($exception);
            }
        }

        $queued = $this->deployService->queue($node, $request->user()?->username);

        return response()->json([
            'request_id' => $queued['request_id'],
            'node_id' => $node->id,
            'node_url' => route('admin.nodes.view.configuration', $node->id),
            'message' => 'Local node ready. Installing Wings now…',
        ], 202);
    }

    /**
     * Poll the status of a queued deployment.
     */
    public function status(Request $request, Node $node, string $requestId): JsonResponse
    {
        $status = $this->deployService->status($requestId);

        if ($status === null) {
            return response()->json([
                'request_id' => $requestId,
                'node_id' => $node->id,
                'state' => 'queued',
                'step' => 'queued',
                'message' => 'Waiting for the deploy helper to pick up this request…',
            ]);
        }

        if ((int) ($status['node_id'] ?? 0) !== (int) $node->id) {
            return response()->json(['error' => 'Status does not belong to this node.'], 404);
        }

        // A finished install must show the node as online the moment the admin
        // returns to the Nodes page, not after the monitor cache expires.
        if (($status['state'] ?? null) === 'success') {
            Cache::forget('venom:monitor:wings:' . $node->id);
        }

        return response()->json($status);
    }

    /**
     * Return the deployment log as plain text.
     */
    public function log(Request $request, Node $node, string $requestId): Response
    {
        return response($this->deployService->log($requestId, 300), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Detect total system memory in MiB (fallback 4096).
     */
    private function detectMemoryMiB(): int
    {
        $meminfo = @file_get_contents('/proc/meminfo');
        if (is_string($meminfo) && preg_match('/^MemTotal:\s+(\d+)\s+kB/m', $meminfo, $matches)) {
            return max(512, (int) floor(((int) $matches[1]) / 1024));
        }

        return 4096;
    }

    /**
     * Detect free disk space for the given path in MiB (fallback 20480).
     */
    private function detectDiskMiB(string $path): int
    {
        $free = @disk_free_space($path);
        if ($free !== false && $free > 0) {
            return max(1024, (int) floor($free / 1024 / 1024));
        }

        return 20480;
    }
}
