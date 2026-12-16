<?php

namespace Pterodactyl\Services\Vps;

use Pterodactyl\Models\VpsInstance;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\URL;

class VpsBackgroundService
{
    public const DIRECTORY = 'backgrounds/vps';

    public const MAX_BYTES = 16 * 1024 * 1024;

    public function upload(VpsInstance $instance, UploadedFile $file): string
    {
        if ($file->getSize() > self::MAX_BYTES) {
            throw new \InvalidArgumentException('The background image must be smaller than 16 MB.');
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
            throw new \RuntimeException('Could not create the VPS background directory.');
        }

        $filename = sprintf('%s-%s.%s', $instance->uuid, bin2hex(random_bytes(8)), $extensions[$mime]);
        $file->move($directory, $filename);

        $path = '/' . self::DIRECTORY . '/' . $filename;
        $this->forgetOldFile($instance->background);
        $instance->forceFill(['background' => $path])->save();

        return $path;
    }

    public function setUrl(VpsInstance $instance, string $url): string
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

        $this->forgetOldFile($instance->background);
        $instance->forceFill(['background' => $url])->save();

        return $url;
    }

    public function clear(VpsInstance $instance): void
    {
        $this->forgetOldFile($instance->background);
        $instance->forceFill(['background' => null])->save();
    }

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
