<?php

namespace Pterodactyl\Services\Servers;

use Pterodactyl\Models\Server;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\URL;

class ServerBackgroundService
{
    public const DIRECTORY = 'backgrounds/servers';

    public const MAX_BYTES = 8 * 1024 * 1024;

    /**
     * Store an uploaded image for a server and return the public path.
     */
    public function upload(Server $server, UploadedFile $file): string
    {
        if ($file->getSize() > self::MAX_BYTES) {
            throw new \InvalidArgumentException('The background image must be smaller than 8 MB.');
        }

        $mime = strtolower((string) $file->getMimeType());
        $extensions = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
        ];

        if (!isset($extensions[$mime])) {
            throw new \InvalidArgumentException('The background must be a JPEG, PNG, WebP or GIF image.');
        }

        $directory = public_path(self::DIRECTORY);
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('Could not create the server background directory.');
        }

        $filename = sprintf('%s-%s.%s', $server->uuid, bin2hex(random_bytes(8)), $extensions[$mime]);
        $file->move($directory, $filename);

        $path = '/' . self::DIRECTORY . '/' . $filename;
        $this->forgetOldFile($server->background);
        $server->forceFill(['background' => $path])->save();

        return $path;
    }

    /**
     * Accept a safe public URL (https/http or a local /backgrounds path).
     */
    public function setUrl(Server $server, string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            throw new \InvalidArgumentException('The background URL is empty.');
        }

        $isLocal = str_starts_with($url, '/backgrounds/') && !str_contains($url, '..');
        $isRemote = (bool) preg_match('#^https?://[^\s"\'<>]+$#i', $url);

        if (!$isLocal && !$isRemote) {
            throw new \InvalidArgumentException('Use an http(s) URL or a path inside /backgrounds/.');
        }

        $this->forgetOldFile($server->background);
        $server->forceFill(['background' => $url])->save();

        return $url;
    }

    public function clear(Server $server): void
    {
        $this->forgetOldFile($server->background);
        $server->forceFill(['background' => null])->save();
    }

    /**
     * Return a browser-safe URL for the transformer.
     */
    public function url(?string $background): ?string
    {
        if (!$background) {
            return null;
        }

        if (preg_match('#^https?://#i', $background)) {
            return $background;
        }

        return URL::to($background);
    }

    private function forgetOldFile(?string $background): void
    {
        if (!$background || !str_starts_with($background, '/' . self::DIRECTORY . '/')) {
            return;
        }

        $path = public_path(ltrim($background, '/'));
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
