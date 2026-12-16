<?php

namespace Pterodactyl\Services\Vps;

use Throwable;
use GuzzleHttp\Client;
use Pterodactyl\Models\Node;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;

/**
 * Talks to the root-owned Venom VPS helper through its request/status
 * directory. The panel never executes shell commands and never runs QEMU
 * itself; it queues a whitelisted JSON request and polls the result.
 *
 * A clone scoped with forNode() talks to a remote node's authenticated HTTP
 * API instead, so the same call sites work for local and remote machines.
 */
class RealVpsService
{
    public const ROOT = '/var/lib/venom/vps';

    /** Node whose helper this instance talks to (null = the panel host). */
    private ?Node $node = null;

    public const ACTIONS = ['start', 'stop', 'reboot', 'destroy', 'reinstall'];

    public const OS_IMAGES = ['debian-12', 'ubuntu-24.04', 'ubuntu-22.04', 'windows-11'];

    /**
     * Verified Windows 11 26H2 qcow2 image (inside a ZIP64 archive). Used when
     * the caller does not provide their own image URL.
     */
    public const WINDOWS_IMAGE_URL = 'https://archive.org/download/windows-11-26h2-full-qemu/Windows11v26H2Full.zip';

    /**
     * Return a helper client scoped to a node. The local panel host keeps the
     * fast filesystem transport; other nodes use their Venom node API.
     */
    public function forNode(?int $nodeId): self
    {
        if ($nodeId === null || $nodeId <= 0) {
            return $this;
        }
        if ($this->node !== null && (int) $this->node->id === $nodeId) {
            return $this;
        }

        $node = Node::query()->find($nodeId);
        if ($node === null || $this->isLocalNodeId((int) $node->id)) {
            return $this;
        }

        $clone = clone $this;
        $clone->node = $node;

        return $clone;
    }

    public function isLocalNodeId(int $nodeId): bool
    {
        $node = Node::query()->find($nodeId);
        if ($node === null) {
            return false;
        }

        return $this->isLocalHost((string) $node->fqdn);
    }

    public function scopedNode(): ?Node
    {
        return $this->node;
    }

    public function isRemote(): bool
    {
        return $this->node !== null;
    }

    private function isLocalHost(string $fqdn): bool
    {
        $host = strtolower(trim($fqdn));
        if (in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
            return true;
        }

        $panelHost = strtolower((string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: ''));
        $requestHost = strtolower((string) request()->getHost());

        return ($panelHost !== '' && $host === $panelHost)
            || ($requestHost !== '' && $host === $requestHost)
            || $host === strtolower((string) gethostname());
    }

    private function remoteApi(): string
    {
        if ($this->node === null) {
            return '';
        }

        $scheme = in_array((string) $this->node->vps_api_scheme, ['http', 'https'], true)
            ? (string) $this->node->vps_api_scheme
            : 'http';
        $port = (int) ($this->node->vps_api_port ?: 8787);

        return sprintf('%s://%s:%d/api/vps/', $scheme, $this->node->fqdn, $port);
    }

    /**
     * @return array<string, mixed>
     */
    private function remoteCall(string $method, string $path, array $payload = [], float $timeout = 20.0): array
    {
        if ($this->node === null) {
            throw new \RuntimeException('No remote node is selected.');
        }

        // Fail fast on nodes we already know are unreachable. Without this a
        // single dead node adds several seconds to every catalogue and
        // dashboard request.
        if (Cache::get('vps:remote:offline:' . $this->node->id)) {
            throw new \RuntimeException(
                'The VPS API on this node is offline. Check that the node is online, port '
                . (int) ($this->node->vps_api_port ?: 8787) . ' is open, and agent.py is up to date.'
            );
        }

        try {
            $transportFailed = true;
            $client = new Client([
                'base_uri' => $this->remoteApi(),
                'timeout' => $timeout,
                'connect_timeout' => min(2.0, $timeout),
                // Node APIs use a bearer token and commonly run with a
                // self-signed certificate; the token protects the endpoint.
                'verify' => false,
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->node->getDecryptedKey(),
                    'Accept' => 'application/json',
                ],
            ]);

            // A leading slash in the request path makes Guzzle drop the
            // /api/vps base path. That worked against the direct :8787 helper
            // but breaks agent nodes where nginx proxies only /api/vps on :8080.
            $response = $client->request($method, ltrim($path, '/'), [
                'json' => $payload,
                'http_errors' => false,
            ]);

            $decoded = json_decode($response->getBody()->__toString(), true);
            $transportFailed = false;
            if (!is_array($decoded)) {
                throw new \RuntimeException('The node returned an invalid response.');
            }
            if (($decoded['ok'] ?? false) !== true) {
                $error = (string) ($decoded['error'] ?? 'The node rejected that request.');
                throw new \RuntimeException($error);
            }

            Cache::forget('vps:remote:offline:' . $this->node->id);

            return $decoded;
        } catch (\RuntimeException $exception) {
            if ($transportFailed) {
                Cache::put('vps:remote:offline:' . $this->node->id, true, 60);
            }

            throw $exception;
        } catch (Throwable $exception) {
            Cache::put('vps:remote:offline:' . $this->node->id, true, 60);

            throw new \RuntimeException(
                'Could not reach the VPS API on this node. Check that the node is online, port '
                . (int) ($this->node->vps_api_port ?: 8787) . ' is open, and agent.py is up to date.',
                0,
                $exception
            );
        }
    }

    public function available(): bool
    {
        if ($this->node !== null) {
            try {
                // /api/vps/health is not a helper route; capabilities is the
                // canonical read-only endpoint available on every helper.
                $this->remoteCall('GET', '/capabilities', [], 2.5);

                return true;
            } catch (Throwable) {
                return false;
            }
        }

        return is_dir(self::ROOT . '/requests') && is_writable(self::ROOT . '/requests');
    }

    public function capabilities(): array
    {
        if ($this->node !== null) {
            try {
                return Cache::remember('vps:remote:caps:' . $this->node->id, 15, function () {
                    $response = $this->remoteCall('GET', '/capabilities', [], 3.0);
                    $data = is_array($response['capabilities'] ?? null) ? $response['capabilities'] : [];
                    $data['ok'] = true;
                    $data['available'] = true;
                    $data['remote'] = true;
                    $data['node_id'] = $this->node->id;

                    return $data;
                });
            } catch (Throwable $exception) {
                return [
                    'ok' => false,
                    'available' => false,
                    'remote' => true,
                    'node_id' => $this->node->id,
                    'error' => $exception->getMessage(),
                    'kvm' => false,
                    'accel' => 'unknown',
                    'mode' => 'node API offline',
                    'cpus' => 0,
                    'memory_mb' => 0,
                    'disk_free_gb' => 0,
                    'images' => [],
                ];
            }
        }

        $data = $this->readJson(self::ROOT . '/capabilities.json');
        if (!is_array($data)) {
            return [
                'ok' => false,
                'available' => $this->available(),
                'kvm' => false,
                'accel' => 'unknown',
                'mode' => 'helper not installed',
                'cpus' => 0,
                'memory_mb' => 0,
                'disk_free_gb' => 0,
                'images' => [],
            ];
        }

        $data['available'] = $this->available();

        return $data;
    }

    /**
     * @return array<int, array>
     */
    public function instances(): array
    {
        if ($this->node !== null) {
            try {
                return Cache::remember('vps:remote:instances:' . $this->node->id, 8, function () {
                    $response = $this->remoteCall('GET', '/instances', [], 3.0);
                    $instances = array_values(array_filter((array) ($response['instances'] ?? []), 'is_array'));
                    usort($instances, fn (array $a, array $b) => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

                    return $instances;
                });
            } catch (Throwable) {
                return [];
            }
        }

        $data = $this->readJson(self::ROOT . '/instances.json');
        if (!is_array($data) || !is_array($data['instances'] ?? null)) {
            return [];
        }

        $instances = array_values(array_filter($data['instances'], 'is_array'));
        usort($instances, fn (array $a, array $b) => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

        return $instances;
    }

    public function instance(string $uuid): ?array
    {
        if (!$this->isUuid($uuid)) {
            return null;
        }

        foreach ($this->instances() as $instance) {
            if (($instance['uuid'] ?? null) === $uuid) {
                return $instance;
            }
        }

        return null;
    }

    /**
     * Queue a validated create request.
     *
     * @return array{operation: string, uuid: string}
     */
    public function create(array $data): array
    {
        $this->assertAvailable();

        $name = trim((string) ($data['name'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}$/', $name)) {
            throw new \InvalidArgumentException('Give the VPS a name using letters, numbers, spaces, dot, dash or underscore.');
        }

        $hostname = strtolower(trim((string) ($data['hostname'] ?? '')));
        if ($hostname === '') {
            $hostname = 'vps-' . Str::lower(Str::random(8));
        }
        if (!preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $hostname)) {
            throw new \InvalidArgumentException('The hostname must be a valid DNS label (letters, numbers and dashes).');
        }

        $os = (string) ($data['os'] ?? 'linux');
        if (!in_array($os, ['linux', 'windows'], true)) {
            throw new \InvalidArgumentException('Choose Linux or Windows.');
        }

        $image = (string) ($data['image'] ?? 'debian-12');
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $image)) {
            throw new \InvalidArgumentException('Choose a supported image.');
        }

        $imageUrl = trim((string) ($data['image_url'] ?? ''));
        if ($imageUrl !== '' && !preg_match('#^https://#i', $imageUrl)) {
            throw new \InvalidArgumentException('Image URLs must start with https://.');
        }
        if ($os === 'windows' && $imageUrl === '') {
            // Built-in Windows image: fall back to the verified default URL.
            $imageUrl = $image === 'windows-11' ? self::WINDOWS_IMAGE_URL : '';
            if ($imageUrl === '') {
                throw new \InvalidArgumentException('Windows images need an https:// image URL.');
            }
        }

        $memory = (int) ($data['memory_mb'] ?? 2048);
        $vcpu = (int) ($data['vcpu'] ?? 2);
        $disk = (int) ($data['disk_gb'] ?? 20);

        $cap = $this->capabilities();
        $maxMemory = max(256, (int) floor(((int) ($cap['memory_mb'] ?? 0)) * 0.85));
        $cpus = max(1, (int) ($cap['cpus'] ?? 1));

        if ($memory < 512 || ($maxMemory >= 512 && $memory > $maxMemory)) {
            throw new \InvalidArgumentException(sprintf('Memory must be between 512 MB and %d MB.', $maxMemory));
        }
        if ($vcpu < 1 || $vcpu > $cpus) {
            throw new \InvalidArgumentException(sprintf('vCPU count must be between 1 and %d.', $cpus));
        }
        if ($disk < 10 || $disk > 500) {
            throw new \InvalidArgumentException('Disk size must be between 10 GB and 500 GB.');
        }
        if ((float) ($cap['disk_free_gb'] ?? 0) < $disk + 2) {
            throw new \InvalidArgumentException('The node does not have enough free disk space for this VPS.');
        }

        if ($os === 'windows') {
            if ($memory < 2048) {
                throw new \InvalidArgumentException('Windows needs at least 2048 MB of RAM.');
            }
            if ($disk < 32) {
                throw new \InvalidArgumentException('Windows needs at least 32 GB of disk.');
            }
        }

        $sshKey = trim((string) ($data['ssh_key'] ?? ''));
        if ($sshKey !== '') {
            if ($os !== 'linux') {
                $sshKey = '';
            } elseif (!preg_match('/^(ssh|ecdsa|sk-ssh|sk-ecdsa)-/m', $sshKey)) {
                throw new \InvalidArgumentException('That does not look like an SSH public key.');
            }
        }

        $password = (string) ($data['password'] ?? '');
        if ($password !== '' && (strlen($password) > 128 || str_contains($password, "\n") || str_contains($password, ':'))) {
            throw new \InvalidArgumentException('The password must be at most 128 characters and cannot contain ":" or newlines.');
        }

        $username = strtolower(trim((string) ($data['username'] ?? 'venom')));
        if ($username === '') {
            $username = 'venom';
        }
        if (!preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $username) || in_array($username, UserVpsService::RESERVED_USERNAMES, true)) {
            throw new \InvalidArgumentException('Choose a valid, non-reserved SSH username.');
        }

        $uuid = (string) Str::uuid();
        if ($this->node !== null) {
            $response = $this->remoteCall('POST', '/create', [
                'uuid' => $uuid,
                'name' => $name,
                'hostname' => $hostname,
                'os' => $os,
                'image' => $image,
                'image_url' => $imageUrl,
                'memory_mb' => $memory,
                'vcpu' => $vcpu,
                'disk_gb' => $disk,
                'ssh_key' => $sshKey,
                'password' => $password,
                'username' => $username,
            ], 15.0);

            return ['operation' => (string) ($response['operation'] ?? ''), 'uuid' => (string) ($response['uuid'] ?? $uuid)];
        }

        $operation = $this->queue('create', [
            'uuid' => $uuid,
            'name' => $name,
            'hostname' => $hostname,
            'os' => $os,
            'image' => $image,
            'image_url' => $imageUrl,
            'memory_mb' => $memory,
            'vcpu' => $vcpu,
            'disk_gb' => $disk,
            'ssh_key' => $sshKey,
            'password' => $password,
            'username' => $username,
        ]);

        return ['operation' => $operation, 'uuid' => $uuid];
    }

    /**
     * @param array<string, mixed> $options Extra payload fields (reinstall image).
     */
    public function action(string $uuid, string $action, array $options = []): string
    {
        $this->assertAvailable();

        if (!$this->isUuid($uuid)) {
            throw new \InvalidArgumentException('Invalid VPS id.');
        }
        if (!in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException('Unsupported VPS action.');
        }
        if ($action !== 'destroy' && $this->instance($uuid) === null) {
            throw new \InvalidArgumentException('That VPS no longer exists.');
        }

        $payload = ['uuid' => $uuid];
        if ($action === 'reinstall') {
            foreach (['image', 'image_url', 'os'] as $key) {
                if (!empty($options[$key])) {
                    $payload[$key] = (string) $options[$key];
                }
            }
        }

        if ($this->node !== null) {
            $response = $this->remoteCall('POST', '/action', [
                'uuid' => $uuid,
                'action' => $action,
                'options' => array_diff_key($payload, ['uuid' => true]),
            ], 15.0);
            $operation = (string) ($response['operation'] ?? '');
        } else {
            $operation = $this->queue($action, $payload);
        }

        if ($action === 'reinstall') {
            $this->forgetCredentials($uuid);
        }

        return $operation;
    }

    /**
     * Guest credentials (Linux SSH password + VNC password). Cached briefly
     * because the file browser needs them on every request.
     */
    public function credentials(string $uuid): array
    {
        $this->assertAvailable();
        $this->assertExists($uuid);

        if ($this->node !== null) {
            $cacheKey = 'vps:credentials:' . $this->node->id . ':' . $uuid;
            return Cache::remember($cacheKey, 300, function () use ($uuid) {
                $response = $this->remoteCall('POST', '/credentials', ['uuid' => $uuid], 20.0);

                return (array) ($response['result'] ?? []);
            });
        }

        return Cache::remember('vps:credentials:' . $uuid, 300, function () use ($uuid) {
            return $this->requestSync('credentials', ['uuid' => $uuid], 10);
        });
    }

    public function forgetCredentials(string $uuid): void
    {
        Cache::forget('vps:credentials:' . $uuid);
        if ($this->node !== null) {
            Cache::forget('vps:credentials:' . $this->node->id . ':' . $uuid);
        }
    }

    /**
     * Run a command inside a guest on the node that owns it.
     *
     * @return array{output: string, stdout: string, exit_code: int|null}
     */
    public function guestExec(string $uuid, string $command): array
    {
        $this->assertAvailable();
        $response = $this->remoteCall('POST', '/guest/exec', [
            'uuid' => $uuid,
            'command' => $command,
        ], 100.0);

        $result = is_array($response['result'] ?? null) ? $response['result'] : [];

        return [
            'output' => (string) ($result['output'] ?? ''),
            'stdout' => (string) ($result['stdout'] ?? $result['output'] ?? ''),
            'exit_code' => is_int($result['exit_code'] ?? null) ? $result['exit_code'] : null,
        ];
    }

    /** @return string base64-encoded guest file content */
    public function guestRead(string $uuid, string $path): string
    {
        $this->assertAvailable();
        $response = $this->remoteCall('POST', '/guest/read', [
            'uuid' => $uuid,
            'path' => $path,
        ], 120.0);

        return (string) (($response['result'] ?? [])['content'] ?? '');
    }

    public function guestWrite(string $uuid, string $path, string $contentBase64): void
    {
        $this->assertAvailable();
        $this->remoteCall('POST', '/guest/write', [
            'uuid' => $uuid,
            'path' => $path,
            'content' => $contentBase64,
        ], 120.0);
    }

    /**
     * Ask a remote node for a single-use console ticket.
     *
     * @return array{token: string, mode: string, portal: int}
     */
    public function consoleTicket(string $uuid): array
    {
        if ($this->node === null) {
            throw new \RuntimeException('Console tickets are local to the panel host.');
        }

        $response = $this->remoteCall('POST', '/console-ticket', ['uuid' => $uuid], 15.0);
        $ticket = (array) ($response['ticket'] ?? []);
        if (empty($ticket['token'])) {
            throw new \RuntimeException('The node did not return a console ticket.');
        }

        return $ticket;
    }

    /**
     * One-click public SSH tunnel (Pinggy TCP).
     *
     * @return array<string, mixed>
     */
    public function tunnel(string $uuid, string $action = 'status', array $options = []): array
    {
        $this->assertAvailable();
        $this->assertExists($uuid);

        if (!in_array($action, ['status', 'start', 'stop'], true)) {
            throw new \InvalidArgumentException('Unsupported tunnel action.');
        }

        $payload = ['uuid' => $uuid];
        if ($action === 'start') {
            foreach (['provider', 'mode', 'guest_port'] as $key) {
                if (isset($options[$key]) && $options[$key] !== '') {
                    $payload[$key] = $options[$key];
                }
            }
        }

        if ($this->node !== null) {
            $response = $this->remoteCall('POST', '/tunnel', [
                'uuid' => $uuid,
                'action' => $action,
                'provider' => $payload['provider'] ?? null,
                'mode' => $payload['mode'] ?? null,
                'guest_port' => $payload['guest_port'] ?? null,
            ], $action === 'start' ? 75.0 : 20.0);

            return (array) ($response['result'] ?? []);
        }

        return $this->requestSync('tunnel_' . $action, $payload, $action === 'start' ? 50 : 10);
    }

    /**
     * @return array<int, array>
     */
    public function backups(string $uuid): array
    {
        $this->assertAvailable();
        $this->assertExists($uuid);

        if ($this->node !== null) {
            $response = $this->remoteCall('POST', '/backups', ['uuid' => $uuid], 25.0);
            $result = (array) ($response['result'] ?? []);

            return is_array($result['backups'] ?? null) ? array_values($result['backups']) : [];
        }

        $result = $this->requestSync('backup_list', ['uuid' => $uuid], 15);

        return is_array($result['backups'] ?? null) ? array_values($result['backups']) : [];
    }

    public function createBackup(string $uuid, string $label = ''): string
    {
        $this->assertAvailable();
        $this->assertExists($uuid);

        if ($this->node !== null) {
            $response = $this->remoteCall('POST', '/backups/create', [
                'uuid' => $uuid,
                'label' => Str::limit($label, 80, ''),
            ], 15.0);

            return (string) ($response['operation'] ?? '');
        }

        return $this->queue('backup_create', ['uuid' => $uuid, 'label' => Str::limit($label, 80, '')]);
    }

    public function restoreBackup(string $uuid, string $backup): string
    {
        $this->assertAvailable();
        $this->assertExists($uuid);
        $this->assertBackup($backup);

        if ($this->node !== null) {
            $response = $this->remoteCall('POST', '/backups/restore', [
                'uuid' => $uuid,
                'backup' => $backup,
            ], 15.0);

            return (string) ($response['operation'] ?? '');
        }

        return $this->queue('backup_restore', ['uuid' => $uuid, 'backup' => $backup]);
    }

    public function deleteBackup(string $uuid, string $backup): array
    {
        $this->assertAvailable();
        $this->assertExists($uuid);
        $this->assertBackup($backup);

        if ($this->node !== null) {
            $response = $this->remoteCall('POST', '/backups/delete', [
                'uuid' => $uuid,
                'backup' => $backup,
            ], 20.0);

            return (array) ($response['result'] ?? []);
        }

        return $this->requestSync('backup_delete', ['uuid' => $uuid, 'backup' => $backup], 15);
    }

    public function setAutostart(string $uuid, bool $enabled): array
    {
        $this->assertAvailable();
        $this->assertExists($uuid);

        if ($this->node !== null) {
            $response = $this->remoteCall('POST', '/autostart', [
                'uuid' => $uuid,
                'enabled' => $enabled,
            ], 20.0);

            return (array) ($response['result'] ?? []);
        }

        return $this->requestSync('set_autostart', ['uuid' => $uuid, 'enabled' => $enabled], 10);
    }

    /**
     * Change panel-managed resources (CPU/RAM need a stopped machine).
     *
     * @return array<string, mixed>
     */
    public function updateConfig(string $uuid, array $data): array
    {
        $this->assertAvailable();
        $this->assertExists($uuid);

        $payload = ['uuid' => $uuid];
        if (array_key_exists('name', $data)) {
            $payload['name'] = (string) $data['name'];
        }
        if (array_key_exists('hostname', $data)) {
            $payload['hostname'] = (string) $data['hostname'];
        }
        if (array_key_exists('memory_mb', $data)) {
            $payload['memory_mb'] = (int) $data['memory_mb'];
        }
        if (array_key_exists('vcpu', $data)) {
            $payload['vcpu'] = (int) $data['vcpu'];
        }
        if (array_key_exists('autostart', $data)) {
            $payload['autostart'] = (bool) $data['autostart'];
        }

        if ($this->node !== null) {
            $response = $this->remoteCall('POST', '/update', array_diff_key($payload, ['uuid' => true]) + ['uuid' => $uuid], 30.0);

            return (array) ($response['result'] ?? []);
        }

        return $this->requestSync('update_config', $payload, 20);
    }

    public function pullImage(string $image, string $url = ''): string
    {        $this->assertAvailable();

        if (!in_array($image, self::OS_IMAGES, true) && !preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $image)) {
            throw new \InvalidArgumentException('Invalid image key.');
        }
        if ($url !== '' && !preg_match('#^https://#i', $url)) {
            throw new \InvalidArgumentException('Image URLs must start with https://.');
        }

        if ($this->node !== null) {
            $response = $this->remoteCall('POST', '/pull-image', [
                'image' => $image,
                'image_url' => $url,
            ], 15.0);

            return (string) ($response['operation'] ?? '');
        }

        return $this->queue('pull_image', ['image' => $image, 'image_url' => $url]);
    }

    /**
     * @return array{id: string, done: bool, ok: bool|null, state: string, message: string, result: array, error: string|null}
     */
    public function status(string $operation): array
    {
        if (!preg_match('/^[a-f0-9]{16,64}$/', $operation)) {
            throw new \InvalidArgumentException('Invalid operation id.');
        }

        if ($this->node !== null) {
            $response = $this->remoteCall('GET', '/status?operation=' . urlencode($operation), [], 10.0);
            $status = (array) ($response['status'] ?? []);
            if ($status === []) {
                throw new \RuntimeException('The node returned an empty operation status.');
            }

            return $status;
        }

        $data = $this->readJson(self::ROOT . '/status/' . $operation . '.json');
        if (!is_array($data)) {
            $queue = $this->queuePosition($operation);

            return [
                'id' => $operation,
                'done' => false,
                'ok' => null,
                'state' => 'queued',
                'message' => $queue['position'] !== null
                    ? sprintf('Waiting in the provisioning queue (position %d of %d).', $queue['position'], $queue['total'])
                    : 'Waiting for the VPS helper…',
                'queue_position' => $queue['position'],
                'queue_total' => $queue['total'],
                'result' => [],
                'error' => null,
            ];
        }

        $state = (string) ($data['state'] ?? 'running');
        $queue = in_array($state, ['queued', 'running'], true) ? $this->queuePosition($operation) : ['position' => null, 'total' => 0];

        return [
            'id' => $operation,
            'done' => in_array($state, ['done', 'failed'], true),
            'ok' => $data['ok'] ?? null,
            'state' => $state,
            'message' => (string) ($data['message'] ?? ''),
            'queue_position' => $queue['position'],
            'queue_total' => $queue['total'],
            'result' => is_array($data['result'] ?? null) ? $data['result'] : [],
            'error' => isset($data['error']) ? (string) $data['error'] : null,
        ];
    }

    /**
     * @return array{position: int|null, total: int}
     */
    public function queuePosition(string $operation): array
    {
        if ($this->node !== null) {
            try {
                $response = $this->remoteCall('GET', '/queue-position?operation=' . urlencode($operation), [], 8.0);
                $queue = (array) ($response['queue'] ?? []);

                return [
                    'position' => isset($queue['position']) ? (int) $queue['position'] : null,
                    'total' => (int) ($queue['total'] ?? 0),
                ];
            } catch (Throwable) {
                return ['position' => null, 'total' => 0];
            }
        }

        $entries = $this->pendingCreates();
        $total = count($entries);
        foreach ($entries as $index => $entry) {
            if (($entry['id'] ?? null) === $operation) {
                return ['position' => $index + 1, 'total' => $total];
            }
        }

        $status = $this->readJson(self::ROOT . '/status/' . $operation . '.json');
        if (is_array($status) && ($status['action'] ?? null) === 'create'
            && in_array($status['state'] ?? '', ['queued', 'running'], true)) {
            return ['position' => 1, 'total' => max(1, $total + 1)];
        }

        return ['position' => null, 'total' => $total];
    }

    /**
     * Create requests that the helper has not picked up yet, oldest first.
     *
     * @return array<int, array{id: string, name: string, queued_at: int}>
     */
    public function pendingCreates(): array
    {
        if ($this->node !== null) {
            try {
                $response = $this->remoteCall('GET', '/queue', [], 8.0);
                $entries = array_values(array_filter((array) ($response['queue'] ?? []), 'is_array'));
                foreach ($entries as &$entry) {
                    $entry['node_id'] = $this->node->id;
                }
                unset($entry);

                return $entries;
            } catch (Throwable) {
                return [];
            }
        }

        $directory = self::ROOT . '/requests';
        if (!is_dir($directory)) {
            return [];
        }

        $entries = [];
        foreach (glob($directory . '/*.json') ?: [] as $path) {
            $data = $this->readJson($path);
            if (!is_array($data) || ($data['action'] ?? null) !== 'create') {
                continue;
            }
            $payload = is_array($data['payload'] ?? null) ? $data['payload'] : [];
            $entries[] = [
                'id' => (string) ($data['id'] ?? ''),
                'name' => (string) ($payload['name'] ?? 'VPS'),
                'queued_at' => (int) ($data['queued_at'] ?? 0),
            ];
        }

        usort($entries, fn (array $a, array $b) => $a['queued_at'] <=> $b['queued_at']);

        return $entries;
    }

    public function cancelPendingCreate(string $operation): bool
    {
        if (!preg_match('/^[a-f0-9]{16,64}$/', $operation)) {
            throw new \InvalidArgumentException('Invalid queue id.');
        }

        if ($this->node !== null) {
            $response = $this->remoteCall('POST', '/cancel', ['operation' => $operation], 12.0);

            return (bool) ($response['cancelled'] ?? false);
        }

        $path = self::ROOT . '/requests/' . $operation . '.json';
        if (!is_file($path)) {
            return false;
        }

        $data = $this->readJson($path);
        if (!is_array($data) || ($data['action'] ?? null) !== 'create') {
            return false;
        }

        return @unlink($path);
    }

    /**
     * Live instances from every node, de-duplicated by uuid.
     *
     * @return array<int, array>
     */
    public function allInstances(): array
    {
        $result = [];
        foreach (Node::query()->orderBy('id')->get() as $node) {
            foreach ($this->forNode((int) $node->id)->instances() as $instance) {
                $uuid = (string) ($instance['uuid'] ?? '');
                if ($uuid === '') {
                    continue;
                }
                $instance['node_id'] = $node->id;
                $instance['node_name'] = $node->name;
                $result[$uuid] = $instance;
            }
        }

        return array_values($result);
    }

    /**
     * Pending create requests from every node.
     *
     * @return array<int, array>
     */
    public function allPendingCreates(): array
    {
        $result = [];
        foreach (Node::query()->orderBy('id')->get() as $node) {
            foreach ($this->forNode((int) $node->id)->pendingCreates() as $entry) {
                $entry['node_id'] = $node->id;
                $entry['node_name'] = $node->name;
                $result[] = $entry;
            }
        }

        usort($result, fn (array $a, array $b) => ((int) ($a['queued_at'] ?? 0)) <=> ((int) ($b['queued_at'] ?? 0)));

        return $result;
    }

    public function cancelPendingCreateAny(string $operation): bool
    {
        foreach (Node::query()->orderBy('id')->get() as $node) {
            try {
                if ($this->forNode((int) $node->id)->cancelPendingCreate($operation)) {
                    return true;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return false;
    }

    /**
     * Find the node that owns an operation (queue file or ownership row).
     */
    public function nodeIdForOperation(string $operation): ?int
    {
        $row = \Pterodactyl\Models\VpsInstance::query()->where('operation', $operation)->first();
        if ($row !== null && $row->node_id) {
            return (int) $row->node_id;
        }

        foreach (Node::query()->orderBy('id')->get() as $node) {
            foreach ($this->forNode((int) $node->id)->pendingCreates() as $entry) {
                if ((string) ($entry['id'] ?? '') === $operation) {
                    return (int) $node->id;
                }
            }
        }

        return null;
    }

    private function requestSync(string $action, array $payload, float $timeout = 10.0): array
    {
        $operation = $this->queue($action, $payload);
        $deadline = microtime(true) + $timeout;

        do {
            $status = $this->status($operation);
            if ($status['done']) {
                if ($status['ok'] !== true) {
                    throw new \RuntimeException($status['error'] ?: $status['message'] ?: 'The VPS helper rejected that request.');
                }

                return $status['result'];
            }
            usleep(120000);
        } while (microtime(true) < $deadline);

        throw new \RuntimeException('The VPS helper is taking too long to respond. Please try again.');
    }

    private function assertExists(string $uuid): void
    {
        if (!$this->isUuid($uuid) || $this->instance($uuid) === null) {
            throw new \InvalidArgumentException('That VPS no longer exists.');
        }
    }

    private function assertBackup(string $backup): void
    {
        if (!preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{6}$/', $backup)) {
            throw new \InvalidArgumentException('Invalid backup id.');
        }
    }

    private function queue(string $action, array $payload): string
    {
        $id = bin2hex(random_bytes(16));
        $request = [
            'id' => $id,
            'action' => $action,
            'payload' => $payload,
            'queued_at' => time(),
        ];

        $path = self::ROOT . '/requests/' . $id . '.json';
        $encoded = json_encode($request, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($encoded === false || @file_put_contents($path, $encoded . "\n") === false) {
            throw new \RuntimeException('Could not queue the VPS request. Is the helper running?');
        }
        @chmod($path, 0660);

        return $id;
    }

    private function assertAvailable(): void
    {
        if (!$this->available()) {
            throw new \RuntimeException('The Venom VPS helper is not installed. Run: sudo php artisan venom:vps:install-helper');
        }
    }

    private function isUuid(string $uuid): bool
    {
        return (bool) preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/', $uuid);
    }

    private function readJson(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) @file_get_contents($path), true);

        return is_array($decoded) ? $decoded : null;
    }
}
