<?php

namespace Pterodactyl\Http\Controllers;

use Illuminate\View\View;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\VpsInstance;
use Pterodactyl\Services\Nodes\NodeMetricsService;

class StatusController extends Controller
{
    public function __construct(private NodeMetricsService $metrics)
    {
    }

    public function index()
    {
        $get = fn (string $key, string $default = '') => (string) (\Pterodactyl\Models\Setting::query()->where('key', $key)->value('value') ?? $default);
        $settings = [
            'enabled' => $get('settings::status:enabled', 'true') === 'true',
            'title' => $get('settings::status:title', 'Service Status') ?: 'Service Status',
            'notice' => $get('settings::status:notice', ''),
            'maintenance' => $get('settings::status:maintenance', 'false') === 'true',
        ];
        if (!$settings['enabled']) {
            abort(404);
        }

        $overview = $this->metrics->overview();
        $nodes = collect($overview['nodes'] ?? [])->map(function (array $node) {
            $host = (array) ($node['host'] ?? []);
            $memory = (array) ($host['memory'] ?? []);
            $disk = (array) data_get($host, 'disk.root', []);
            $memTotal = (int) ($memory['total_bytes'] ?? 0);
            $memUsed = (int) ($memory['used_bytes'] ?? 0);
            $diskTotal = (int) ($disk['total_bytes'] ?? 0);
            $diskUsed = (int) ($disk['used_bytes'] ?? 0);
            $node['memory'] = [
                'used' => $memTotal > 0 ? \Pterodactyl\Services\Nodes\NodeMetricsService::bytes($memUsed) : '—',
                'total' => $memTotal > 0 ? \Pterodactyl\Services\Nodes\NodeMetricsService::bytes($memTotal) : '—',
            ];
            $node['disk'] = [
                'used' => $diskTotal > 0 ? \Pterodactyl\Services\Nodes\NodeMetricsService::bytes($diskUsed) : '—',
                'total' => $diskTotal > 0 ? \Pterodactyl\Services\Nodes\NodeMetricsService::bytes($diskTotal) : '—',
            ];
            $node['status_label'] = ($node['online'] ?? false) ? 'Online' : 'Offline';
            return $node;
        })->values();

        $servers = Server::query()->with(['node:id,name,fqdn', 'user:id,username', 'allocation:id,ip,port'])
            ->orderByDesc('id')
            ->limit(200)
            ->get(['id', 'uuid', 'uuidShort', 'name', 'node_id', 'owner_id', 'allocation_id', 'status'])
            ->map(function (Server $server) {
                $suspended = ($server->status ?? '') === Server::STATUS_SUSPENDED;
                return [
                    'name' => $server->name,
                    'uuid' => $server->uuidShort,
                    'node' => $server->node?->name ?? 'Unknown',
                    'owner' => $server->user?->username ?? 'Unknown',
                    'allocation' => $server->allocation ? ($server->allocation->ip . ':' . $server->allocation->port) : null,
                    'suspended' => $suspended,
                    'status' => $server->status,
                ];
            });

        $vps = VpsInstance::query()->with(['node:id,name,fqdn', 'user:id,username'])
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->map(function (VpsInstance $vps) {
                return [
                    'name' => $vps->name,
                    'uuid' => substr((string) $vps->uuid, 0, 8),
                    'node' => $vps->node?->name ?? 'Unknown',
                    'owner' => $vps->user?->username ?? 'Unknown',
                    'state' => $vps->action ?: 'unknown',
                    'os' => $vps->os,
                    'image' => $vps->image,
                    'hostname' => $vps->hostname,
                ];
            });

        return view('status', [
            'settings' => $settings,
            'nodes' => $nodes,
            'servers' => $servers,
            'vps' => $vps,
            'totals' => $overview['totals'] ?? [],
            'generatedAt' => $overview['generated_at'] ?? now()->toIso8601String(),
        ]);
    }
}
