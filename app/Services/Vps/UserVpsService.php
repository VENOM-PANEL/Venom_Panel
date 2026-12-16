<?php

namespace Pterodactyl\Services\Vps;

use Illuminate\Support\Str;
use Illuminate\Http\UploadedFile;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\User;
use Pterodactyl\Models\VpsInstance;
use Pterodactyl\Contracts\Repository\SettingsRepositoryInterface;

/**
 * Client-facing layer over the root-owned QEMU helper.
 *
 * Enforces ownership, per-user permission/quota and an admin-managed OS/plan
 * catalogue so a normal panel user can deploy a VPS safely.
 */
class UserVpsService
{
    /** @deprecated kept for seed defaults */
    public const PLANS = [
        'starter' => ['label' => 'Starter', 'memory_mb' => 1024, 'vcpu' => 1, 'disk_gb' => 20, 'description' => 'Small apps, bots, panels and test machines.'],
        'standard' => ['label' => 'Standard', 'memory_mb' => 2048, 'vcpu' => 2, 'disk_gb' => 40, 'description' => 'Production web apps, databases and game tools.'],
        'performance' => ['label' => 'Performance', 'memory_mb' => 4096, 'vcpu' => 2, 'disk_gb' => 80, 'description' => 'Heavier workloads and Windows desktops.'],
    ];

    /** @deprecated kept for seed defaults */
    public const IMAGES = [
        'debian-12' => ['label' => 'Debian 12', 'os' => 'linux', 'min_memory_mb' => 512, 'min_disk_gb' => 10, 'description' => 'Bookworm cloud image. Stable and lightweight.'],
        'debian-11' => ['label' => 'Debian 11', 'os' => 'linux', 'min_memory_mb' => 512, 'min_disk_gb' => 10, 'description' => 'Bullseye LTS. Older packages, very stable.'],
        'ubuntu-24.04' => ['label' => 'Ubuntu 24.04 LTS', 'os' => 'linux', 'min_memory_mb' => 1024, 'min_disk_gb' => 16, 'description' => 'Long-term support with the newest packages.'],
        'ubuntu-22.04' => ['label' => 'Ubuntu 22.04 LTS', 'os' => 'linux', 'min_memory_mb' => 1024, 'min_disk_gb' => 16, 'description' => 'Widely supported LTS release.'],
        'ubuntu-20.04' => ['label' => 'Ubuntu 20.04 LTS', 'os' => 'linux', 'min_memory_mb' => 1024, 'min_disk_gb' => 16, 'description' => 'Legacy LTS for older application stacks.'],
        'almalinux-9' => ['label' => 'AlmaLinux 9', 'os' => 'linux', 'min_memory_mb' => 1024, 'min_disk_gb' => 16, 'description' => 'RHEL 9 compatible, community supported.'],
        'almalinux-8' => ['label' => 'AlmaLinux 8', 'os' => 'linux', 'min_memory_mb' => 1024, 'min_disk_gb' => 16, 'description' => 'RHEL 8 compatible for legacy software.'],
        'rockylinux-9' => ['label' => 'Rocky Linux 9', 'os' => 'linux', 'min_memory_mb' => 1024, 'min_disk_gb' => 16, 'description' => 'Enterprise Linux 9, bug-for-bug RHEL compatible.'],
        'rockylinux-8' => ['label' => 'Rocky Linux 8', 'os' => 'linux', 'min_memory_mb' => 1024, 'min_disk_gb' => 16, 'description' => 'Enterprise Linux 8 for long-lived workloads.'],
        'centos-stream-9' => ['label' => 'CentOS Stream 9', 'os' => 'linux', 'min_memory_mb' => 1024, 'min_disk_gb' => 20, 'description' => 'Rolling preview of the next RHEL release.'],
        'fedora-43' => ['label' => 'Fedora Cloud 43', 'os' => 'linux', 'min_memory_mb' => 1024, 'min_disk_gb' => 16, 'description' => 'Newest upstream packages and container tooling.'],
        'opensuse-leap-15.6' => ['label' => 'openSUSE Leap 15.6', 'os' => 'linux', 'min_memory_mb' => 1024, 'min_disk_gb' => 16, 'description' => 'Enterprise-grade openSUSE with YaST.'],
        'arch-linux' => ['label' => 'Arch Linux', 'os' => 'linux', 'min_memory_mb' => 512, 'min_disk_gb' => 10, 'description' => 'Rolling release for advanced users.'],
        'windows-11' => ['label' => 'Windows 11', 'os' => 'windows', 'min_memory_mb' => 2048, 'min_disk_gb' => 32, 'description' => 'Full Windows 11 image over VNC/RDP. Needs a large node.'],
    ];

    public const MAX_INSTANCES = 2;
    public const MAX_MEMORY_MB = 2048;
    public const MAX_DISK_GB = 60;
    public const ACTIONS = ['start', 'stop', 'reboot', 'reinstall', 'destroy'];

    public const RESERVED_USERNAMES = ['root', 'bin', 'daemon', 'sys', 'sync', 'games', 'man', 'lp', 'mail', 'news', 'uucp', 'proxy', 'www-data', 'backup', 'list', 'irc', 'gnats', 'nobody', 'systemd-network', 'systemd-resolve', 'messagebus', 'sshd', 'admin', 'ubuntu', 'debian'];

    public function __construct(
        private RealVpsService $vps,
        private VpsCatalogService $catalog,
        private VpsBackgroundService $backgrounds,
    ) {
    }

    /**
     * Global kill switch controlled by Admin -> Virtual Machines -> Catalogue.
     * Defaults to enabled so a fresh panel install works out of the box.
     */
    public function deployEnabled(): bool
    {
        $value = app(SettingsRepositoryInterface::class)->get('settings::vps_deploy_enabled', '1');

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private function limits(User $user): array
    {
        return [
            'max_instances' => $user->vps_max_instances ?? self::MAX_INSTANCES,
            'max_memory_mb' => $user->vps_max_memory_mb ?? self::MAX_MEMORY_MB,
            'max_disk_gb' => $user->vps_max_disk_gb ?? self::MAX_DISK_GB,
            'allowed' => (bool) ($user->root_admin || $user->allow_vps),
        ];
    }

    /**
     * Nodes and locations that can host a VPS, with the capacity that is left
     * after existing machines have been allocated.
     *
     * @param  array<int, int>|null  $nodeIds  Limit probes to these nodes.
     * @return array<int, array>
     */
    public function nodes(?array $nodeIds = null): array
    {
        $result = [];
        $query = Node::query()->with('location')->orderBy('id');
        if ($nodeIds !== null) {
            if ($nodeIds === []) {
                return [];
            }
            $query->whereIn('id', $nodeIds);
        }
        foreach ($query->get() as $node) {
            $backend = $this->vps->forNode((int) $node->id);
            $caps = $backend->capabilities();
            // `available` means the helper answered; `ok` means the last scan
            // finished. A brand-new node can answer before the first scan, so
            // fall back to the configured node limits rather than lying that
            // the node is out of stock.
            $helperOnline = (bool) ($caps['available'] ?? false);

            $running = [];
            foreach ($backend->instances() as $instance) {
                if (($instance['state'] ?? null) === 'running') {
                    $running[] = (string) ($instance['uuid'] ?? '');
                }
            }

            $usedDisk = (int) VpsInstance::query()->where('node_id', $node->id)->sum('disk_gb');
            $usedMemory = $running === [] ? 0 : (int) VpsInstance::query()
                ->where('node_id', $node->id)
                ->whereIn('uuid', $running)
                ->sum('memory_mb');

            $reportedMemory = (int) ($caps['memory_mb'] ?? 0);
            if ($reportedMemory <= 0) {
                $reportedMemory = (int) $node->memory;
            }
            $reportedDisk = (float) ($caps['disk_free_gb'] ?? 0);
            if ($reportedDisk <= 0) {
                $reportedDisk = max(0, (float) $node->disk - $usedDisk);
            }

            $usableMemory = $helperOnline ? max(512, (int) floor($reportedMemory * 0.85)) : 0;
            $freeDisk = $helperOnline ? $reportedDisk : 0.0;
            $freeMemory = max(0, $usableMemory - $usedMemory);

            $outOfStock = !$helperOnline || $freeMemory < 512 || $freeDisk < 10;
            $result[] = [
                'id' => $node->id,
                'name' => $node->name,
                'fqdn' => $node->fqdn,
                'online' => $helperOnline,
                'status' => !$helperOnline ? 'offline' : ($outOfStock ? 'out_of_stock' : 'available'),
                'out_of_stock' => $outOfStock,
                'remote' => $backend->isRemote(),
                'accel' => (string) ($caps['accel'] ?? 'unknown'),
                'cpus' => max(1, (int) ($caps['cpus'] ?? 1)),
                'memory_mb' => $reportedMemory,
                'disk_gb' => (int) floor($freeDisk),
                'free_memory_mb' => $freeMemory,
                'free_disk_gb' => max(0, (int) floor($freeDisk)),
                'location' => [
                    'id' => $node->location?->id,
                    'short' => $node->location?->short ?: 'node',
                    'long' => $node->location?->long ?: ($node->location?->short ?: 'Node'),
                ],
            ];
        }

        return $result;
    }

    private function backend(?int $nodeId): RealVpsService
    {
        return $this->vps->forNode($nodeId);
    }

    /**
     * Expose a node-scoped helper client to console/tunnel services.
     */
    public function forNode(?int $nodeId): RealVpsService
    {
        return $this->backend($nodeId);
    }

    public function backendForUuid(string $uuid): RealVpsService
    {
        $row = VpsInstance::query()->where('uuid', $uuid)->first();

        return $this->backend($row?->node_id ? (int) $row->node_id : null);
    }

    /**
     * True when the instance lives on a remote node (its guest disks and
     * forwarded ports are not reachable from the panel host).
     */
    public function isRemote(string $uuid): bool
    {
        return $this->backendForUuid($uuid)->isRemote();
    }

    /**
     * @return array{available: bool, capabilities: array, plans: array, images: array, nodes: array, quota: array, windows_image_url: string}
     */
    public function catalog(User $user, ?array $nodeIds = null): array
    {
        $usage = $this->usage($user);
        $limits = $this->limits($user);
        $nodes = $this->nodes($nodeIds);
        $nodesById = collect($nodes)->keyBy('id');

        $primaryNode = null;
        foreach ($nodes as $node) {
            if ($node['online'] && !$node['out_of_stock']) {
                $primaryNode = $node;
                break;
            }
        }
        if ($primaryNode === null) {
            foreach ($nodes as $node) {
                if ($node['online']) {
                    $primaryNode = $node;
                    break;
                }
            }
        }
        $caps = $primaryNode !== null
            ? $this->backend((int) $primaryNode['id'])->capabilities()
            : ['ok' => false, 'available' => false, 'images' => [], 'cpus' => 1];
        $diskFree = $primaryNode ? (float) $primaryNode['free_disk_gb'] : 0.0;
        $cpus = max(1, (int) ($primaryNode['cpus'] ?? 1));

        $bestNode = null;
        foreach ($nodes as $candidate) {
            if (!$candidate['online'] || $candidate['out_of_stock']) {
                continue;
            }
            if ($bestNode === null || $candidate['free_memory_mb'] > $bestNode['free_memory_mb']) {
                $bestNode = $candidate;
            }
        }
        $fitsOn = function (array $node, array $plan): bool {
            return $node['online']
                && !$node['out_of_stock']
                && $plan['vcpu'] <= (int) ($node['cpus'] ?? 1)
                && $plan['memory_mb'] <= $node['free_memory_mb']
                && $plan['disk_gb'] + 2 <= $node['free_disk_gb'];
        };

        $plans = [];
        foreach ($this->catalog->plans(true) as $plan) {
            $candidates = [];
            if ($plan['node_id']) {
                $bound = $nodesById->get((int) $plan['node_id']);
                if (is_array($bound)) {
                    $candidates[] = $bound;
                }
            } else {
                $candidates = $nodes;
            }
            $fitsNode = false;
            foreach ($candidates as $candidate) {
                if ($fitsOn($candidate, $plan)) {
                    $fitsNode = true;
                    break;
                }
            }
            $fitsQuota = $usage['instances'] < $limits['max_instances']
                && $usage['memory_mb'] + $plan['memory_mb'] <= $limits['max_memory_mb']
                && $usage['disk_gb'] + $plan['disk_gb'] <= $limits['max_disk_gb'];
            $plan['fits_node'] = $fitsNode;
            $plan['fits_quota'] = $fitsQuota;
            $plans[] = $plan;
        }

        $cachedImages = [];
        foreach ($nodes as $node) {
            if (!$node['online']) {
                continue;
            }
            foreach ((array) ($this->backend((int) $node['id'])->capabilities()['images'] ?? []) as $cached) {
                if (is_array($cached) && ($cached['cached'] ?? false) && !empty($cached['key'])) {
                    $cachedImages[(string) $cached['key']] = true;
                }
            }
        }

        $images = [];
        foreach ($this->catalog->images(true) as $image) {
            $image['cached'] = isset($cachedImages[(string) $image['image']]);
            $images[] = $image;
        }

        return [
            'available' => $primaryNode !== null,
            'capabilities' => [
                'kvm' => (bool) ($caps['kvm'] ?? false),
                'accel' => (string) ($primaryNode['accel'] ?? $caps['accel'] ?? 'unknown'),
                'mode' => (string) ($caps['mode'] ?? 'unknown'),
                'cpus' => $cpus,
                'memory_mb' => (int) ($primaryNode['memory_mb'] ?? 0),
                'disk_free_gb' => $diskFree,
                'qemu' => (string) ($caps['qemu'] ?? ''),
            ],
            'plans' => $plans,
            'images' => $images,
            'nodes' => $nodes,
            'quota' => [
                'max_instances' => $limits['max_instances'],
                'max_memory_mb' => $limits['max_memory_mb'],
                'max_disk_gb' => $limits['max_disk_gb'],
                'used_instances' => $usage['instances'],
                'used_memory_mb' => $usage['memory_mb'],
                'used_disk_gb' => $usage['disk_gb'],
            ],
            'permission' => ['allowed' => $limits['allowed']],
            'deploy_enabled' => $this->deployEnabled(),
            'windows_image_url' => RealVpsService::WINDOWS_IMAGE_URL,
        ];
    }

    /**
     * @return array<int, array>
     */
    /** The address users should connect to for a VM on this node. */
    public function nodeHost(?int $nodeId): string
    {
        $node = $nodeId ? Node::query()->find($nodeId) : null;

        return (string) ($node?->fqdn ?: request()->getHost());
    }

    public function nodeHostForUuid(string $uuid): string
    {
        $row = VpsInstance::query()->where('uuid', $uuid)->first();

        return $this->nodeHost($row?->node_id ? (int) $row->node_id : null);
    }

    public function instances(User $user, bool $onlyOwn = false): array
    {
        $query = VpsInstance::query()->with('user')->orderByDesc('id');
        if ($onlyOwn || !$user->root_admin) {
            $query->where('user_id', $user->id);
        }

        $rows = $query->get();

        // Only ask nodes that actually own a visible row. A dead node must not
        // delay an ordinary user's dashboard or VPS list.
        $scoped = $onlyOwn || !$user->root_admin;
        $live = collect();
        if ($scoped) {
            $nodeIds = $rows
                ->map(fn (VpsInstance $row) => $row->node_id ? (int) $row->node_id : 0)
                ->unique()
                ->values()
                ->all();
            foreach ($nodeIds as $nodeId) {
                foreach ($this->vps->forNode($nodeId ?: null)->instances() as $instance) {
                    $uuid = (string) ($instance['uuid'] ?? '');
                    if ($uuid !== '') {
                        $live->put($uuid, $instance);
                    }
                }
            }
        } else {
            $live = collect($this->vps->allInstances())->keyBy('uuid');
        }
        $result = [];

        foreach ($rows as $row) {
            /** @var VpsInstance $row */
            $backend = $this->backendForUuid((string) $row->uuid);
            $helperHealthy = (bool) ($backend->capabilities()['ok'] ?? false);
            $instance = $live->get($row->uuid);

            if ($instance === null) {
                if (!$helperHealthy) {
                    continue;
                }

                if ($row->operation) {
                    $status = $backend->status($row->operation);
                    if ($status['done']) {
                        // Destroyed VMs and failed provisioning attempts must stop
                        // counting against the owner's quota immediately.
                        if ($row->action === 'destroy' || $status['ok'] === false) {
                            $row->delete();
                            continue;
                        }
                    }
                }

                if ($row->created_at !== null && $row->created_at->diffInSeconds(now()) > 180) {
                    $row->delete();
                    continue;
                }

                $queue = $row->operation ? $backend->queuePosition($row->operation) : ['position' => null, 'total' => 0];
                $result[] = [
                    'uuid' => $row->uuid,
                    'node_host' => $this->nodeHost($row->node_id ? (int) $row->node_id : null),
                    'name' => $row->name,
                    'hostname' => $row->hostname,
                    'ssh_username' => $row->ssh_username ?: 'venom',
                    'state' => $row->action === 'destroy' ? 'destroying' : 'provisioning',
                    'os' => $row->os,
                    'image' => $row->image,
                    'memory_mb' => $row->memory_mb,
                    'vcpu' => $row->vcpu,
                    'disk_gb' => $row->disk_gb,
                    'ssh_port' => null,
                    'rdp_port' => null,
                    'vnc_port' => null,
                    'accel' => null,
                    'serial_tail' => '',
                    'error' => null,
                    'owner' => $row->user?->username,
                    'queue_position' => $queue['position'],
                    'queue_total' => $queue['total'],
                    'created_at' => $row->created_at?->toIso8601String(),
                ];
                continue;
            }

            $instance['node_host'] = $this->nodeHost($row->node_id ? (int) $row->node_id : null);
            $instance['owner'] = $row->user?->username;
            $instance['name'] = $row->name;
            $instance['hostname'] = $row->hostname ?: ($instance['hostname'] ?? null);
            $instance['ssh_username'] = $row->ssh_username ?: 'venom';
            $instance['os'] = $row->os;
            $instance['memory_mb'] = $row->memory_mb ?: ($instance['memory_mb'] ?? null);
            $instance['vcpu'] = $row->vcpu ?: ($instance['vcpu'] ?? null);
            $instance['disk_gb'] = $row->disk_gb ?: ($instance['disk_gb'] ?? null);
            $instance['serial_tail'] = Str::limit((string) ($instance['serial_tail'] ?? ''), 8000, '');
            $result[] = $instance;
        }

        usort($result, fn (array $a, array $b) => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

        return $result;
    }

    /**
     * @return array{operation: string, uuid: string}
     */
    public function create(User $user, array $data): array
    {
        $limits = $this->limits($user);
        if (!$limits['allowed']) {
            throw new \InvalidArgumentException('VPS deployment is not enabled for your account. Ask an administrator.');
        }

        $planKey = (string) ($data['plan'] ?? 'starter');
        $plan = collect($this->catalog->plans(true))->firstWhere('key', $planKey);
        if (!is_array($plan)) {
            throw new \InvalidArgumentException('Choose a valid plan.');
        }

        $imageKey = (string) ($data['image'] ?? 'debian-12');
        $image = collect($this->catalog->images(true))->firstWhere('key', $imageKey);
        if (!is_array($image)) {
            throw new \InvalidArgumentException('Choose a supported operating system.');
        }
        $os = $image['os'];

        $nodes = $this->nodes();
        $requestedNodeId = isset($data['node_id']) && $data['node_id'] !== '' ? (int) $data['node_id'] : null;
        $planNodeId = $plan['node_id'] ?? null;
        if ($planNodeId !== null && $requestedNodeId !== null && (int) $planNodeId !== $requestedNodeId) {
            throw new \InvalidArgumentException('That plan is only available on a different node.');
        }
        $nodeId = $planNodeId !== null ? (int) $planNodeId : $requestedNodeId;
        if ($nodeId !== null) {
            $selectedNode = collect($nodes)->firstWhere('id', $nodeId);
            if (!is_array($selectedNode)) {
                throw new \InvalidArgumentException('Choose a valid node.');
            }
        } else {
            $selectedNode = collect($nodes)->firstWhere('online', true) ?: (count($nodes) ? $nodes[0] : null);
        }
        if (!is_array($selectedNode)) {
            throw new \RuntimeException('No VPS node is configured yet.');
        }
        if (!$selectedNode['online']) {
            throw new \InvalidArgumentException('That node is offline for VPS deployments.');
        }
        if ($selectedNode['out_of_stock']) {
            throw new \InvalidArgumentException('That node is out of stock. Choose another location or free up resources.');
        }
        if ($plan['memory_mb'] > (int) $selectedNode['free_memory_mb']) {
            throw new \InvalidArgumentException('That node does not have enough free RAM for this plan. Choose a smaller plan or another node.');
        }
        if ($plan['disk_gb'] + 2 > (float) $selectedNode['free_disk_gb']) {
            throw new \InvalidArgumentException('That node does not have enough free disk space for that plan.');
        }

        if ($plan['memory_mb'] < $image['min_memory_mb'] || $plan['disk_gb'] < $image['min_disk_gb']) {
            throw new \InvalidArgumentException(sprintf(
                '%s needs at least %d MB RAM and %d GB disk; choose a larger plan.',
                $image['label'], $image['min_memory_mb'], $image['min_disk_gb']
            ));
        }

        $backend = $this->backend($nodeId);
        $caps = $backend->capabilities();
        if (!($caps['available'] ?? false) || !($caps['ok'] ?? false)) {
            throw new \RuntimeException('The VPS helper is not available on this node yet.');
        }
        $maxMemory = max(512, (int) floor(((int) ($caps['memory_mb'] ?? 0)) * 0.85));
        $cpus = max(1, (int) ($caps['cpus'] ?? 1));
        if ($plan['memory_mb'] > $maxMemory) {
            throw new \InvalidArgumentException(sprintf('This node only has %d MB of usable RAM; choose a smaller plan.', $maxMemory));
        }
        if ($plan['vcpu'] > $cpus) {
            throw new \InvalidArgumentException(sprintf('This node only has %d vCPU; choose a smaller plan.', $cpus));
        }
        if ($plan['disk_gb'] + 2 > (float) ($caps['disk_free_gb'] ?? 0)) {
            throw new \InvalidArgumentException('This node does not have enough free disk space for that plan.');
        }

        // Prune ownership rows for VMs that no longer exist so quota is accurate.
        $this->instances($user);

        $usage = $this->usage($user);
        if ($usage['instances'] >= $limits['max_instances']) {
            throw new \InvalidArgumentException('You already have the maximum of ' . $limits['max_instances'] . ' virtual machines.');
        }
        if ($usage['memory_mb'] + $plan['memory_mb'] > $limits['max_memory_mb']) {
            throw new \InvalidArgumentException('That plan would exceed your RAM quota. Delete another VPS first.');
        }
        if ($usage['disk_gb'] + $plan['disk_gb'] > $limits['max_disk_gb']) {
            throw new \InvalidArgumentException('That plan would exceed your disk quota. Delete another VPS first.');
        }

        $name = trim((string) ($data['name'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}$/', $name)) {
            throw new \InvalidArgumentException('Give the VPS a name using letters, numbers, spaces, dot, dash or underscore.');
        }

        $hostname = strtolower(trim((string) ($data['hostname'] ?? '')));
        if ($hostname === '') {
            $hostname = 'vps-' . Str::lower(Str::random(6));
        }
        if (!preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $hostname)) {
            throw new \InvalidArgumentException('The hostname must be a valid DNS label (letters, numbers and dashes).');
        }

        $username = strtolower(trim((string) ($data['ssh_username'] ?? 'venom')));
        if ($username === '') {
            $username = 'venom';
        }
        if (!preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $username)) {
            throw new \InvalidArgumentException('SSH username must start with a letter or underscore and use only letters, numbers, underscore or dash (max 32).');
        }
        if (in_array($username, self::RESERVED_USERNAMES, true)) {
            throw new \InvalidArgumentException('That username is reserved by the operating system. Choose another one.');
        }

        $imageUrl = (string) ($image['image_url'] ?? '');
        if ($os === 'windows' && $imageUrl === '') {
            $imageUrl = RealVpsService::WINDOWS_IMAGE_URL;
        }
        $result = $backend->create([
            'name' => $name,
            'hostname' => $hostname,
            'os' => $os,
            'image' => (string) $image['image'],
            'image_url' => $imageUrl,
            'memory_mb' => $plan['memory_mb'],
            'vcpu' => $plan['vcpu'],
            'disk_gb' => $plan['disk_gb'],
            'ssh_key' => $os === 'linux' ? (string) ($data['ssh_key'] ?? '') : '',
            'password' => $os === 'linux' ? (string) ($data['password'] ?? '') : '',
            'username' => $os === 'linux' ? $username : 'venom',
        ]);

        try {
            VpsInstance::query()->create([
                'uuid' => $result['uuid'],
                'user_id' => $user->id,
                'node_id' => $selectedNode['id'],
                'name' => $name,
                'hostname' => $hostname,
                'ssh_username' => $username,
                'os' => $os,
                'image' => (string) $image['key'],
                'memory_mb' => $plan['memory_mb'],
                'vcpu' => $plan['vcpu'],
                'disk_gb' => $plan['disk_gb'],
                'operation' => $result['operation'],
                'action' => 'create',
            ]);
        } catch (\Throwable $exception) {
            $backend->action($result['uuid'], 'destroy');
            throw $exception;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $options Extra payload, e.g. a reinstall image.
     */
    public function action(User $user, string $uuid, string $action, array $options = []): string
    {
        if (!in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException('Unsupported VPS action.');
        }

        $query = VpsInstance::query()->where('uuid', $uuid);
        if (!$user->root_admin) {
            $query->where('user_id', $user->id);
        }
        $row = $query->first();
        if ($row === null) {
            throw new \InvalidArgumentException('That VPS does not exist or belongs to another user.');
        }

        if ($row->operation) {
            $status = $this->backendForUuid($uuid)->status($row->operation);
            if (!$status['done']) {
                throw new \RuntimeException('This VPS is still working; wait for the current operation to finish.');
            }
        }

        $payload = [];
        if ($action === 'reinstall') {
            $imageKey = trim((string) ($options['image'] ?? ''));
            if ($imageKey !== '') {
                $image = collect($this->catalog->images(true))->firstWhere('key', $imageKey);
                if (!is_array($image)) {
                    throw new \InvalidArgumentException('Choose a supported operating system.');
                }
                $diskGb = (int) ($row->disk_gb ?: 0);
                if ($diskGb > 0 && $diskGb < (int) $image['min_disk_gb']) {
                    throw new \InvalidArgumentException(sprintf(
                        '%s needs at least %d GB disk; this VPS has %d GB. Recreate it with a larger plan.',
                        $image['label'], $image['min_disk_gb'], $diskGb
                    ));
                }
                $payload = [
                    'image' => (string) ($image['image'] ?? $image['key']),
                    'image_key' => (string) $image['key'],
                    'os' => $image['os'],
                ];
                if (!empty($image['image_url'])) {
                    $payload['image_url'] = $image['image_url'];
                }
            }
        }

        $operation = $this->backendForUuid($uuid)->action($uuid, $action, $payload);
        $row->update(array_merge([
            'operation' => $operation,
            'action' => $action,
        ], $action === 'reinstall' && !empty($payload) ? [
            'image' => $payload['image_key'],
            'os' => $payload['os'],
        ] : []));

        return $operation;
    }

    /**
     * Rename an instance in the panel. The helper keeps its own machine name,
     * but the panel-owned display name is what clients and admins see.
     *
     * @return array{uuid: string, name: string, hostname: string|null}
     */
    public function rename(User $user, string $uuid, string $name): array
    {
        $name = trim($name);
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}$/', $name)) {
            throw new \InvalidArgumentException('Use letters, numbers, spaces, dot, dash or underscore (max 64).');
        }

        $query = VpsInstance::query()->where('uuid', $uuid);
        if (!$user->root_admin) {
            $query->where('user_id', $user->id);
        }
        $row = $query->first();
        if ($row === null) {
            throw new \InvalidArgumentException('That VPS does not exist or belongs to another user.');
        }

        $row->update(['name' => $name]);

        return ['uuid' => $row->uuid, 'name' => $row->name, 'hostname' => $row->hostname];
    }

    /**
     * Load one instance the caller is allowed to see, merged with live helper
     * data. Used by the per-VPS management page.
     */
    public function instance(User $user, string $uuid): array
    {
        $row = $this->row($user, $uuid);
        $backend = $this->backendForUuid($uuid);
        $instance = $backend->instance($uuid);

        if ($instance === null) {
            if ($row->operation) {
                $status = $backend->status($row->operation);
                if ($status['done'] && ($row->action === 'destroy' || $status['ok'] === false)) {
                    $row->delete();
                    throw new \InvalidArgumentException('That VPS no longer exists.');
                }
            }

            $instance = [
                'uuid' => $row->uuid,
                'name' => $row->name,
                'hostname' => $row->hostname,
                'ssh_username' => $row->ssh_username ?: 'venom',
                'state' => $row->action === 'destroy' ? 'destroying' : 'provisioning',
                'os' => $row->os,
                'image' => $row->image,
                'memory_mb' => $row->memory_mb,
                'vcpu' => $row->vcpu,
                'disk_gb' => $row->disk_gb,
                'ssh_port' => null,
                'rdp_port' => null,
                'vnc_port' => null,
                'accel' => null,
                'serial_tail' => '',
                'error' => null,
                'autostart' => false,
                'backup_count' => 0,
                'queue_position' => $row->operation ? $backend->queuePosition($row->operation)['position'] : null,
                'queue_total' => $row->operation ? $backend->queuePosition($row->operation)['total'] : 0,
                'created_at' => $row->created_at?->toIso8601String(),
            ];
        }

        $instance['owner'] = $row->user?->username;
        $instance['name'] = $row->name;
        $instance['hostname'] = $row->hostname ?: ($instance['hostname'] ?? null);
        $instance['ssh_username'] = $row->ssh_username ?: 'venom';
        $instance['os'] = $row->os;
        $instance['memory_mb'] = $row->memory_mb ?: ($instance['memory_mb'] ?? null);
        $instance['vcpu'] = $row->vcpu ?: ($instance['vcpu'] ?? null);
        $instance['disk_gb'] = $row->disk_gb ?: ($instance['disk_gb'] ?? null);
        $instance['serial_tail'] = Str::limit((string) ($instance['serial_tail'] ?? ''), 12000, '');
        $instance['created_at'] = $row->created_at?->toIso8601String() ?: ($instance['created_at'] ?? null);
        $instance['background'] = $this->backgrounds->url($row->background);

        return $instance;
    }

    public function background(User $user, string $uuid): array
    {
        $row = $this->row($user, $uuid);

        return [
            'background' => $this->backgrounds->url($row->background),
            'stored' => $row->background,
            'limits' => ['max_bytes' => VpsBackgroundService::MAX_BYTES],
        ];
    }

    public function setBackground(User $user, string $uuid, ?UploadedFile $file, ?string $url): string
    {
        $row = $this->row($user, $uuid);

        if ($file !== null) {
            $path = $this->backgrounds->upload($row, $file);
        } elseif ($url !== null && $url !== '') {
            $path = $this->backgrounds->setUrl($row, $url);
        } else {
            throw new \InvalidArgumentException('Upload an image or provide a background URL.');
        }

        return $this->backgrounds->url($path) ?? '';
    }

    public function clearBackground(User $user, string $uuid): void
    {
        $this->backgrounds->clear($this->row($user, $uuid));
    }

    /**
     * Update panel-owned settings and the helper autostart flag.
     *
     * @return array{uuid: string, name: string, hostname: string|null, autostart?: bool}
     */
    public function updateSettings(User $user, string $uuid, array $data): array
    {
        $row = $this->row($user, $uuid);
        $backend = $this->backendForUuid($uuid);

        if (array_key_exists('name', $data)) {
            $name = trim((string) $data['name']);
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}$/', $name)) {
                throw new \InvalidArgumentException('Use letters, numbers, spaces, dot, dash or underscore (max 64).');
            }
            $row->update(['name' => $name]);
        }

        if (array_key_exists('memory_mb', $data) || array_key_exists('vcpu', $data)) {
            $instance = $backend->instance($uuid);
            $state = (string) ($instance['state'] ?? '');
            if ($state === 'running') {
                throw new \InvalidArgumentException('Stop the VPS before changing CPU or memory.');
            }

            $caps = $backend->capabilities();
            $maxMemory = max(256, (int) floor(((int) ($caps['memory_mb'] ?? 0)) * 0.85));
            $maxVcpu = max(1, (int) ($caps['cpus'] ?? 1));

            $currentMemory = (int) ($row->memory_mb ?: ($instance['memory_mb'] ?? 1024));
            $currentVcpu = (int) ($row->vcpu ?: ($instance['vcpu'] ?? 1));
            $memory = array_key_exists('memory_mb', $data) ? (int) $data['memory_mb'] : $currentMemory;
            $vcpu = array_key_exists('vcpu', $data) ? (int) $data['vcpu'] : $currentVcpu;

            if ($memory < 256 || $memory > $maxMemory) {
                throw new \InvalidArgumentException(sprintf(
                    'Memory must be between 256 MB and %d MB on this node.', $maxMemory
                ));
            }
            if ($vcpu < 1 || $vcpu > $maxVcpu) {
                throw new \InvalidArgumentException(sprintf(
                    'vCPU count must be between 1 and %d on this node.', $maxVcpu
                ));
            }

            $limits = $this->limits($user);
            $usage = $this->usage($user);
            $otherMemory = max(0, (int) $usage['memory_mb'] - (int) $row->memory_mb);
            if ($otherMemory + $memory > $limits['max_memory_mb']) {
                throw new \InvalidArgumentException(sprintf(
                    'That would exceed your memory quota (%d MB).', $limits['max_memory_mb']
                ));
            }

            $nodeRow = collect($this->nodes())->firstWhere('id', (int) ($row->node_id ?: 0))
                ?: collect($this->nodes())->firstWhere('online', true);
            if (is_array($nodeRow) && $memory > (int) $nodeRow['free_memory_mb']) {
                throw new \InvalidArgumentException(sprintf(
                    'This node only has %d MB free; choose a smaller amount.', $nodeRow['free_memory_mb']
                ));
            }

            $backend->updateConfig($uuid, ['memory_mb' => $memory, 'vcpu' => $vcpu]);
            $row->update(['memory_mb' => $memory, 'vcpu' => $vcpu]);
            $row->refresh();
        }

        if (array_key_exists('autostart', $data)) {
            $backend->setAutostart($uuid, (bool) $data['autostart']);
        }

        return [
            'uuid' => $row->uuid,
            'name' => $row->name,
            'hostname' => $row->hostname,
            'memory_mb' => $row->memory_mb,
            'vcpu' => $row->vcpu,
            'autostart' => (bool) ($backend->instance($uuid)['autostart'] ?? false),
        ];
    }

    public function credentials(User $user, string $uuid): array
    {
        $this->row($user, $uuid);

        return $this->backendForUuid($uuid)->credentials($uuid);
    }

    public function tunnel(User $user, string $uuid, string $action, array $options = []): array
    {
        $this->row($user, $uuid);

        return $this->backendForUuid($uuid)->tunnel($uuid, $action, $options);
    }

    /**
     * @return array<int, array>
     */
    public function backups(User $user, string $uuid): array
    {
        $this->row($user, $uuid);

        return $this->backendForUuid($uuid)->backups($uuid);
    }

    public function createBackup(User $user, string $uuid, string $label = ''): string
    {
        $row = $this->row($user, $uuid);
        $operation = $this->backendForUuid($uuid)->createBackup($uuid, $label);
        $row->update(['operation' => $operation, 'action' => 'backup_create']);

        return $operation;
    }

    public function restoreBackup(User $user, string $uuid, string $backup): string
    {
        $row = $this->row($user, $uuid);
        $operation = $this->backendForUuid($uuid)->restoreBackup($uuid, $backup);
        $row->update(['operation' => $operation, 'action' => 'backup_restore']);

        return $operation;
    }

    public function deleteBackup(User $user, string $uuid, string $backup): array
    {
        $this->row($user, $uuid);

        return $this->backendForUuid($uuid)->deleteBackup($uuid, $backup);
    }

    private function row(User $user, string $uuid): VpsInstance
    {
        $query = VpsInstance::query()->with('user')->where('uuid', $uuid);
        if (!$user->root_admin) {
            $query->where('user_id', $user->id);
        }
        $row = $query->first();
        if ($row === null) {
            throw new \InvalidArgumentException('That VPS does not exist or belongs to another user.');
        }

        return $row;
    }

    /**
     * @return array{instances: int, memory_mb: int, disk_gb: int}
     */
    private function usage(User $user): array
    {
        $row = VpsInstance::query()
            ->where('user_id', $user->id)
            ->selectRaw('COUNT(*) as instances, COALESCE(SUM(memory_mb), 0) as memory_mb, COALESCE(SUM(disk_gb), 0) as disk_gb')
            ->first();

        return [
            'instances' => (int) ($row->instances ?? 0),
            'memory_mb' => (int) ($row->memory_mb ?? 0),
            'disk_gb' => (int) ($row->disk_gb ?? 0),
        ];
    }
}
