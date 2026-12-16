<?php

namespace Pterodactyl\Services\Vps;

/**
 * SFTP-shaped adapter for guests on remote nodes.
 *
 * The node's QEMU SSH port is bound to its own loopback interface, so the
 * panel cannot open a direct SFTP connection. Instead, short commands are run
 * inside the guest through the node API and file contents are moved as
 * base64. The methods below mirror the small subset of phpseclib's SFTP
 * client used by VpsFileService.
 */
class RemoteSftpAdapter
{
    public function __construct(
        private RealVpsService $backend,
        private string $uuid,
    ) {
    }

    /** @return array<string, int>|false */
    public function stat(string $path): array|false
    {
        $result = $this->run('stat -c "%F|%s|%Y|%a" -- ' . $this->quote($path));
        if ($result['exit_code'] !== 0) {
            return false;
        }

        $parts = explode('|', trim($result['stdout']));
        if (count($parts) < 4) {
            return false;
        }

        $kind = strtolower($parts[0]);
        $type = str_contains($kind, 'directory') ? 2 : (str_contains($kind, 'symbolic link') ? 3 : 1);

        return [
            'type' => $type,
            'size' => (int) $parts[1],
            'mtime' => (int) $parts[2],
            'mode' => (int) octdec($parts[3]),
        ];
    }

    /** @return array<string, array<string, int|string>> */
    public function rawlist(string $path): array
    {
        $dir = $this->quote($path);
        $command = 'for f in ' . $dir . '/* ' . $dir . '/.[!.]* ' . $dir . '/..?*; do '
            . '[ -e "$f" ] || [ -L "$f" ] || continue; '
            . 'printf "%s\\t" "$(basename -- "$f")"; '
            . 'stat -c "%F|%s|%Y|%a" -- "$f"; done';
        $result = $this->run($command);
        if ($result['exit_code'] !== 0) {
            return [];
        }

        $entries = [];
        foreach (explode("\n", $result['stdout']) as $line) {
            $parts = explode("\t", $line, 2);
            if (count($parts) !== 2 || $parts[0] === '') {
                continue;
            }
            $meta = explode('|', trim($parts[1]));
            if (count($meta) < 4) {
                continue;
            }
            $kind = strtolower($meta[0]);
            $entries[$parts[0]] = [
                'filename' => $parts[0],
                'type' => str_contains($kind, 'directory') ? 2 : (str_contains($kind, 'symbolic link') ? 3 : 1),
                'size' => (int) $meta[1],
                'mtime' => (int) $meta[2],
                'mode' => (int) octdec($meta[3]),
            ];
        }

        return $entries;
    }

    public function get(string $remote, string $local): bool
    {
        $encoded = $this->backend->guestRead($this->uuid, $remote);
        $content = base64_decode($encoded, true);
        if ($content === false) {
            return false;
        }

        return @file_put_contents($local, $content) !== false;
    }

    public function put(string $remote, string $local, int $mode = 0): bool
    {
        $content = @file_get_contents($local);
        if ($content === false) {
            return false;
        }
        if (strlen($content) > 64 * 1024 * 1024) {
            throw new \RuntimeException('Remote uploads are limited to 64 MB per file.');
        }

        $this->backend->guestWrite($this->uuid, $remote, base64_encode($content));

        return true;
    }

    public function mkdir(string $path): bool
    {
        return $this->run('mkdir -p -- ' . $this->quote($path))['exit_code'] === 0;
    }

    public function rename(string $source, string $target): bool
    {
        return $this->run('mv -- ' . $this->quote($source) . ' ' . $this->quote($target))['exit_code'] === 0;
    }

    public function delete(string $path, bool $recursive = false): bool
    {
        $command = $recursive
            ? 'rm -rf -- ' . $this->quote($path)
            : 'rm -f -- ' . $this->quote($path);

        return $this->run($command)['exit_code'] === 0;
    }

    public function rmdir(string $path): bool
    {
        return $this->run('rmdir -- ' . $this->quote($path))['exit_code'] === 0;
    }

    /** @return array<string, int>|false */
    public function statvfs(string $path): array|false
    {
        $result = $this->run('df -B1 -- ' . $this->quote($path));
        if ($result['exit_code'] !== 0) {
            return false;
        }
        $lines = array_values(array_filter(explode("\n", $result['stdout']), fn ($line) => trim($line) !== ''));
        if (count($lines) < 2) {
            return false;
        }
        $fields = preg_split('/\s+/', trim(end($lines))) ?: [];

        return [
            'bsize' => 1,
            'bavail' => (int) ($fields[3] ?? 0),
        ];
    }

    /** @return array{output: string, stdout: string, exit_code: int|null} */
    private function run(string $command): array
    {
        $result = $this->backend->guestExec($this->uuid, $command);

        return [
            'output' => $result['output'],
            'stdout' => $result['stdout'] ?? $result['output'],
            'exit_code' => $result['exit_code'],
        ];
    }

    private function quote(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }
}
