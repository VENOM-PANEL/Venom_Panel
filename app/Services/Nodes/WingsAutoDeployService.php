<?php

namespace Pterodactyl\Services\Nodes;

use Pterodactyl\Models\Node;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Talks to the privileged Wings deploy helper.
 *
 * The panel process only ever *writes a request file* and *reads status /
 * log files*. It never runs a privileged command itself. The actual install is
 * performed by `venom-wings-deploy` running as root under systemd.
 *
 * @see scripts/venom-wings-deploy.py
 */
class WingsAutoDeployService
{
    public const REQUEST_DIR = '/var/lib/venom/deploy/requests';
    public const STATUS_DIR = '/var/lib/venom/deploy/status';
    public const HELPER_BIN = '/usr/local/sbin/venom-wings-deploy';
    public const HELPER_UNIT = '/etc/systemd/system/venom-wings-deploy.service';

    /**
     * Is the root helper installed and is the request directory writable?
     */
    public function helperInstalled(): bool
    {
        return is_file(self::HELPER_BIN)
            && is_file(self::HELPER_UNIT)
            && is_dir(self::REQUEST_DIR)
            && is_writable(self::REQUEST_DIR);
    }

    /**
     * Human-readable reason the helper is not usable (or null when it is).
     */
    public function helperProblem(): ?string
    {
        if (!is_file(self::HELPER_BIN)) {
            return 'The Wings deploy helper is not installed. Run: sudo php artisan venom:wings:install-helper';
        }
        if (!is_file(self::HELPER_UNIT)) {
            return 'The Wings deploy service unit is missing. Run: sudo php artisan venom:wings:install-helper';
        }
        if (!is_dir(self::REQUEST_DIR) || !is_writable(self::REQUEST_DIR)) {
            return 'The request directory is not writable by the web user. Run: sudo php artisan venom:wings:install-helper';
        }

        return null;
    }

    /**
     * The host the panel is configured to run on.
     */
    public function panelHost(): string
    {
        return (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: '');
    }

    /**
     * Does this node point at the machine running the panel?
     *
     * The one-click installer only installs Wings on the panel host, so we must
     * not run it for a node that lives on a different machine.
     */
    public function isLocalNode(Node $node): bool
    {
        $fqdn = strtolower(trim((string) $node->fqdn));
        if (in_array($fqdn, ['127.0.0.1', 'localhost', '::1'], true)) {
            return true;
        }

        $host = strtolower($this->panelHost());

        return $host !== '' && $fqdn === $host;
    }

    /**
     * Queue a deployment for the given node.
     *
     * @return array{request_id: string, node_id: int, queued_at: string}
     */
    public function queue(Node $node, ?string $requestedBy = null): array
    {
        if (($problem = $this->helperProblem()) !== null) {
            throw new RuntimeException($problem);
        }

        $requestId = bin2hex(random_bytes(16));
        $config = $node->getConfiguration();

        // Always point Wings at the canonical panel URL, no matter which host
        // the administrator used to open the panel.
        $panelUrl = rtrim((string) config('app.url'), '/');
        if ($panelUrl !== '') {
            $config['remote'] = $panelUrl;
        }

        $configYaml = Yaml::dump($config, 4, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);

        $payload = [
            'request_id' => $requestId,
            'node_id' => $node->id,
            'node_name' => $node->name,
            'panel_url' => $config['remote'],
            'fqdn' => $node->fqdn,
            'daemon_port' => (int) $node->daemonListen,
            'sftp_port' => (int) $node->daemonSFTP,
            'scheme' => $node->scheme,
            'behind_proxy' => (bool) $node->behind_proxy,
            'ssl' => (bool) ($config['api']['ssl']['enabled'] ?? false),
            'data_dir' => $node->daemonBase,
            'config_yaml' => $configYaml,
            'install_docker' => true,
            'requested_by' => $requestedBy ?? 'system',
            'created_at' => time(),
        ];

        $this->writeRequest($requestId, $payload);

        return [
            'request_id' => $requestId,
            'node_id' => $node->id,
            'queued_at' => gmdate('c'),
        ];
    }

    /**
     * Read the status file for a request, if the helper has written one yet.
     */
    public function status(string $requestId): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $requestId)) {
            return null;
        }

        $path = self::STATUS_DIR . '/' . $requestId . '.json';
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            return null;
        }

        return $decoded;
    }

    /**
     * Return the tail of a request's log.
     */
    public function log(string $requestId, int $lines = 200): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $requestId)) {
            return '';
        }

        $path = self::STATUS_DIR . '/' . $requestId . '.log';
        if (!is_file($path) || !is_readable($path)) {
            return '';
        }

        $lines = max(1, min($lines, 1000));
        $content = (string) file_get_contents($path);

        return implode("\n", array_slice(preg_split('/\r?\n/', rtrim($content)), -$lines));
    }

    /**
     * Write the request JSON atomically so the watcher never sees a partial file.
     */
    private function writeRequest(string $requestId, array $payload): void
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            throw new RuntimeException('Could not encode the deployment request.');
        }

        $target = self::REQUEST_DIR . '/' . $requestId . '.json';
        $tmp = @tempnam(self::REQUEST_DIR, '.req.');
        if ($tmp === false) {
            throw new RuntimeException('Could not create a temporary request file.');
        }

        try {
            if (@file_put_contents($tmp, $json . "\n") === false) {
                throw new RuntimeException('Could not write the deployment request.');
            }
            @chmod($tmp, 0640);
            if (!@rename($tmp, $target)) {
                throw new RuntimeException('Could not publish the deployment request.');
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }
}
