<?php

namespace Pterodactyl\Services\Databases;

use Throwable;
use Illuminate\Support\Str;
use Pterodactyl\Models\DatabaseHost;
use Pterodactyl\Services\Databases\Hosts\HostCreationService;

/**
 * Queues whitelisted database engine installs for the root services helper and
 * registers a successful local MariaDB install as a panel database host.
 */
class DatabaseEngineService
{
    public const ROOT = '/var/lib/venom/services';

    public const ENGINES = ['mariadb', 'postgresql', 'redis'];

    public function __construct(private HostCreationService $hosts)
    {
    }

    public function status(): array
    {
        $state = $this->readJson(self::ROOT . '/state.json');
        if (!is_array($state)) {
            return [
                'available' => is_dir(self::ROOT . '/requests'),
                'updated' => null,
                'engines' => [],
            ];
        }

        $state['available'] = is_dir(self::ROOT . '/requests');

        return $state;
    }

    public function hosts(): array
    {
        return DatabaseHost::query()
            ->withCount('databases')
            ->orderBy('id')
            ->get()
            ->map(fn (DatabaseHost $host) => [
                'id' => $host->id,
                'name' => $host->name,
                'host' => $host->host,
                'port' => $host->port,
                'username' => $host->username,
                'databases' => $host->databases_count,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{id: string, engine: string}
     */
    public function queueInstall(string $engine): array
    {
        if (!in_array($engine, self::ENGINES, true)) {
            throw new \InvalidArgumentException('Unsupported database engine.');
        }

        $directory = self::ROOT . '/requests';
        if (!is_dir($directory)) {
            throw new \RuntimeException('The Venom services helper is not installed. Run: sudo php artisan venom:services:install-helper');
        }
        if (!is_writable($directory)) {
            throw new \RuntimeException('The services request directory is not writable by the panel. Re-run the install helper command.');
        }

        $id = bin2hex(random_bytes(16));
        $request = [
            'id' => $id,
            'action' => 'install',
            'engine' => $engine,
            'queued_at' => time(),
        ];

        if ($engine === 'mariadb') {
            $request['database'] = 'venom_panel';
            $request['username'] = 'venom_panel';
            $request['password'] = Str::random(40);
        }

        $path = $directory . '/' . $id . '.json';
        $encoded = json_encode($request, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($encoded === false || @file_put_contents($path, $encoded . "\n") === false) {
            throw new \RuntimeException('Could not write the services request file.');
        }
        @chmod($path, 0660);

        return ['id' => $id, 'engine' => $engine];
    }

    /**
     * @return array{id: string, done: bool, ok: bool, message: string, host?: array, result?: array}
     */
    public function requestStatus(string $id): array
    {
        if (!preg_match('/^[a-f0-9]{16,64}$/', $id)) {
            throw new \InvalidArgumentException('Invalid request id.');
        }

        $result = $this->readJson(self::ROOT . '/status/' . $id . '.json');
        if (!is_array($result)) {
            return ['id' => $id, 'done' => false, 'ok' => false, 'message' => 'Installing…'];
        }

        $response = [
            'id' => $id,
            'done' => true,
            'ok' => (bool) ($result['ok'] ?? false),
            'message' => (string) ($result['message'] ?? ''),
            'result' => array_diff_key($result, ['password' => true]),
        ];

        if ($response['ok'] && ($result['engine'] ?? '') === 'mariadb') {
            try {
                $host = $this->registerMariaDbHost($result);
                $response['host'] = [
                    'id' => $host->id,
                    'name' => $host->name,
                    'host' => $host->host,
                    'port' => $host->port,
                ];
            } catch (Throwable $exception) {
                $response['ok'] = false;
                $response['message'] = 'MariaDB is running, but the panel host could not be registered: ' . $exception->getMessage();
            }
        }

        // The status file contains the generated password; remove it once the
        // credentials have been handed to the panel and encrypted in the DB.
        if ($response['done']) {
            @unlink(self::ROOT . '/status/' . $id . '.json');
        }

        return $response;
    }

    private function registerMariaDbHost(array $result): DatabaseHost
    {
        $host = (string) ($result['host'] ?? '127.0.0.1');
        $port = (int) ($result['port'] ?? 3306);
        $username = (string) ($result['username'] ?? 'venom_panel');
        $password = (string) ($result['password'] ?? '');

        if ($password === '') {
            throw new \RuntimeException('The helper did not return the database password.');
        }

        $existing = DatabaseHost::query()->where('host', $host)->where('port', $port)->first();
        if ($existing) {
            return $existing;
        }

        return $this->hosts->handle([
            'name' => 'Local MariaDB',
            'host' => $host,
            'port' => $port,
            'username' => $username,
            'password' => $password,
            'node_id' => null,
        ]);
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
