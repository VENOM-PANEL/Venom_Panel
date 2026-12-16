<?php

namespace Pterodactyl\Console\Commands\Node;

use Illuminate\Console\Command;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\Node;
use Pterodactyl\Services\Nodes\NodeCreationService;
use Pterodactyl\Services\Nodes\WingsAutoDeployService;
use Pterodactyl\Services\Allocations\AssignmentService;

class AutoSetupWingsCommand extends Command
{
    protected $signature = 'venom:wings:auto-setup
                            {--name=Local Node : Name for the auto-created node}
                            {--fqdn= : Node FQDN/IP (defaults to the panel host)}
                            {--memory= : Node memory in MiB (defaults to detected RAM)}
                            {--disk= : Node disk in MiB (defaults to detected free space)}
                            {--wait : Wait for the deployment to finish}
                            {--timeout=900 : Seconds to wait when --wait is used}';

    protected $description = 'Create a local node (if needed) and install/start Wings on this machine.';

    public function __construct(
        private WingsAutoDeployService $deployService,
        private NodeCreationService $nodeCreationService,
        private AssignmentService $assignmentService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        if (($problem = $this->deployService->helperProblem()) !== null) {
            $this->error($problem);

            return self::FAILURE;
        }

        $host = $this->option('fqdn') ?: (parse_url((string) config('app.url'), PHP_URL_HOST) ?: gethostname());
        $scheme = parse_url((string) config('app.url'), PHP_URL_SCHEME) ?: 'http';

        $location = Location::query()->orderBy('id')->first();
        if (!$location) {
            $location = Location::query()->create(['short' => 'local', 'long' => 'Local Node']);
            $this->info("Created location 'local' (#{$location->id}).");
        }

        $node = Node::query()->where('fqdn', $host)->where('scheme', $scheme)->first();

        if (!$node) {
            $node = $this->nodeCreationService->handle([
                'name' => (string) $this->option('name'),
                'description' => 'Created automatically on ' . gethostname(),
                'location_id' => $location->id,
                'public' => true,
                'fqdn' => $host,
                'scheme' => $scheme,
                'behind_proxy' => false,
                'memory' => (int) ($this->option('memory') ?: $this->detectMemoryMiB()),
                'memory_overallocate' => 0,
                'disk' => (int) ($this->option('disk') ?: $this->detectDiskMiB(base_path())),
                'disk_overallocate' => 0,
                'upload_size' => 100,
                'daemonBase' => '/var/lib/pterodactyl/volumes',
                'daemonSFTP' => 2022,
                'daemonListen' => 8080,
                'maintenance_mode' => false,
            ]);
            $this->info("Created node '{$node->name}' (#{$node->id}) at {$scheme}://{$host}.");
        } else {
            $this->line("Reusing existing node '{$node->name}' (#{$node->id}).");
        }

        if ($node->allocations()->count() === 0) {
            try {
                $this->assignmentService->handle($node, [
                    'allocation_ip' => '0.0.0.0',
                    'allocation_alias' => null,
                    'allocation_ports' => ['25565-25575'],
                ]);
                $this->info('Added default allocations 25565-25575.');
            } catch (\Throwable $exception) {
                $this->warn('Could not add default allocations: ' . $exception->getMessage());
            }
        }

        $queued = $this->deployService->queue($node, 'artisan');
        $requestId = $queued['request_id'];
        $this->info("Queued Wings deployment (request {$requestId}).");

        if (!$this->option('wait')) {
            $this->line('Track it in Admin → Nodes → Configuration, or re-run with --wait.');

            return self::SUCCESS;
        }

        return $this->waitFor($requestId, (int) $this->option('timeout'));
    }

    private function waitFor(string $requestId, int $timeout): int
    {
        $deadline = time() + max(30, $timeout);
        $lastStep = null;

        while (time() < $deadline) {
            $status = $this->deployService->status($requestId);

            if ($status === null) {
                $this->line('  … waiting for the deploy helper');
            } else {
                $step = (string) ($status['step'] ?? 'working');
                $message = (string) ($status['message'] ?? '');
                if ($step !== $lastStep) {
                    $this->line("  [{$step}] {$message}");
                    $lastStep = $step;
                }

                if (($status['state'] ?? null) === 'success') {
                    $this->info('Wings installed and running.');

                    return self::SUCCESS;
                }

                if (($status['state'] ?? null) === 'failed') {
                    $this->error('Deployment failed: ' . $message);
                    $this->line('Log: /var/lib/venom/deploy/status/' . $requestId . '.log');

                    return self::FAILURE;
                }
            }

            sleep(3);
        }

        $this->warn('Timed out waiting for the deployment. It may still be running.');
        $this->line('Log: /var/lib/venom/deploy/status/' . $requestId . '.log');

        return self::FAILURE;
    }

    private function detectMemoryMiB(): int
    {
        $meminfo = @file_get_contents('/proc/meminfo');
        if (is_string($meminfo) && preg_match('/^MemTotal:\s+(\d+)\s+kB/m', $meminfo, $matches)) {
            return max(512, (int) floor(((int) $matches[1]) / 1024));
        }

        return 4096;
    }

    private function detectDiskMiB(string $path): int
    {
        $free = @disk_free_space($path);
        if ($free !== false && $free > 0) {
            return max(1024, (int) floor($free / 1024 / 1024));
        }

        return 20480;
    }
}
