<?php

namespace Pterodactyl\Services\Minecraft;

use Throwable;
use Pterodactyl\Models\Server;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Pterodactyl\Repositories\Wings\DaemonFileRepository;

class MinecraftService
{
    /**
     * Keys exposed by the panel configuration editor. Keeping this list
     * explicit prevents a user from rewriting unknown or unsafe properties.
     */
    public const EDITABLE_PROPERTIES = [
        'motd',
        'server-name',
        'max-players',
        'difficulty',
        'gamemode',
        'force-gamemode',
        'pvp',
        'online-mode',
        'white-list',
        'enforce-whitelist',
        'view-distance',
        'simulation-distance',
        'spawn-protection',
        'enable-command-block',
        'allow-flight',
        'allow-nether',
        'hardcore',
        'level-name',
        'level-seed',
        'player-idle-timeout',
        'op-permission-level',
        'function-permission-level',
        'resource-pack',
        'resource-pack-prompt',
        'require-resource-pack',
        'hide-online-players',
    ];

    public function __construct(private DaemonFileRepository $files)
    {
    }

    public function isMinecraft(Server $server): bool
    {
        $server->loadMissing('egg.nest');

        $needle = strtolower(implode(' ', [
            (string) $server->egg?->name,
            (string) $server->egg?->nest?->name,
        ]));

        foreach (['minecraft', 'paper', 'purpur', 'spigot', 'bukkit', 'forge', 'fabric', 'quilt', 'bedrock', 'velocity', 'waterfall', 'bungeecord', 'folia'] as $keyword) {
            if (str_contains($needle, $keyword)) {
                return true;
            }
        }

        return false;
    }

    public function loader(Server $server): string
    {
        $server->loadMissing('egg');

        $name = strtolower((string) $server->egg?->name);

        foreach (['paper', 'purpur', 'folia', 'spigot', 'velocity', 'waterfall', 'bungeecord', 'forge', 'fabric', 'quilt', 'bedrock'] as $loader) {
            if (str_contains($name, $loader)) {
                return $loader === 'bungeecord' ? 'bungeecord' : $loader;
            }
        }

        return 'paper';
    }

    /**
     * Search Modrinth for plugins compatible with the server loader.
     */
    public function searchPlugins(Server $server, string $query): array
    {
        $loader = $this->loader($server);
        $facets = [['project_type:plugin']];

        if (in_array($loader, ['paper', 'purpur', 'folia', 'spigot'], true)) {
            // Paper plugins are also compatible with Spigot/Purpur/Folia.
            $facets[] = ['categories:paper'];
        } elseif ($loader === 'velocity') {
            $facets[] = ['categories:velocity'];
        } elseif ($loader === 'bungeecord') {
            $facets[] = ['categories:bungeecord'];
        }

        $response = Http::timeout(20)
            ->withHeaders(['User-Agent' => 'Venom-Panel/1.0 (Minecraft plugin browser)'])
            ->get('https://api.modrinth.com/v2/search', [
                'query' => Str::limit(trim($query), 100, ''),
                'limit' => 20,
                'index' => 'relevance',
                'facets' => json_encode($facets),
            ]);

        if (!$response->successful()) {
            throw new \RuntimeException('Modrinth search failed with HTTP ' . $response->status() . '.');
        }

        return collect($response->json('hits', []))
            ->map(fn (array $hit) => [
                'id' => (string) ($hit['project_id'] ?? ''),
                'slug' => (string) ($hit['slug'] ?? ''),
                'title' => (string) ($hit['title'] ?? 'Unknown plugin'),
                'description' => (string) ($hit['description'] ?? ''),
                'author' => (string) ($hit['author'] ?? ''),
                'downloads' => (int) ($hit['downloads'] ?? 0),
                'icon_url' => $hit['icon_url'] ?? null,
                'categories' => array_values((array) ($hit['categories'] ?? [])),
            ])
            ->filter(fn (array $hit) => $hit['id'] !== '')
            ->values()
            ->all();
    }

    /**
     * Download the latest compatible plugin version into /plugins.
     */
    public function installPlugin(Server $server, string $projectId, ?string $projectSlug = null): array
    {
        $project = $projectSlug ?: $projectId;
        if (!preg_match('/^[A-Za-z0-9_.-]{1,120}$/', $project)) {
            throw new \InvalidArgumentException('Invalid Modrinth project identifier.');
        }

        $loader = $this->loader($server);
        $response = Http::timeout(30)
            ->withHeaders(['User-Agent' => 'Venom-Panel/1.0 (Minecraft plugin browser)'])
            ->get('https://api.modrinth.com/v2/project/' . rawurlencode($project) . '/version');

        if (!$response->successful()) {
            throw new \RuntimeException('Could not load plugin versions from Modrinth (HTTP ' . $response->status() . ').');
        }

        $versions = collect($response->json() ?? []);
        $compatible = $versions->first(function (array $version) use ($loader) {
            $loaders = array_map('strtolower', (array) ($version['loaders'] ?? []));

            if (in_array($loader, ['paper', 'purpur', 'folia', 'spigot'], true)) {
                return (bool) array_intersect($loaders, ['paper', 'purpur', 'folia', 'spigot', 'bukkit']);
            }

            return in_array($loader, $loaders, true);
        });

        $version = $compatible ?: $versions->first();
        if (!$version) {
            throw new \RuntimeException('This plugin has no downloadable versions.');
        }

        $file = collect((array) ($version['files'] ?? []))
            ->first(fn (array $candidate) => ($candidate['primary'] ?? false) && str_ends_with(strtolower((string) ($candidate['filename'] ?? '')), '.jar'))
            ?: collect((array) ($version['files'] ?? []))->first(fn (array $candidate) => str_ends_with(strtolower((string) ($candidate['filename'] ?? '')), '.jar'));

        if (!$file || empty($file['url'])) {
            throw new \RuntimeException('The selected plugin version has no .jar download.');
        }

        $filename = basename((string) $file['filename']);
        if (!str_ends_with(strtolower($filename), '.jar')) {
            throw new \RuntimeException('The selected plugin file is not a .jar archive.');
        }

        $this->ensureDirectory($server, '/plugins');

        $this->files->setServer($server)->pull((string) $file['url'], '/plugins', [
            'filename' => $filename,
            'foreground' => true,
        ]);

        return [
            'filename' => $filename,
            'version' => (string) ($version['version_number'] ?? $version['name'] ?? 'unknown'),
            'project' => (string) ($version['project_id'] ?? $project),
            'loader' => $loader,
        ];
    }

    public function installedPlugins(Server $server): array
    {
        try {
            $entries = $this->files->setServer($server)->getDirectory('/plugins');
        } catch (Throwable) {
            return [];
        }

        return collect($entries)
            ->filter(fn (array $entry) => str_ends_with(strtolower((string) ($entry['name'] ?? '')), '.jar'))
            ->map(fn (array $entry) => [
                'name' => (string) $entry['name'],
                'size' => (int) ($entry['size'] ?? 0),
                'modified' => $entry['modified_at'] ?? null,
            ])
            ->sortBy('name')
            ->values()
            ->all();
    }

    public function players(Server $server): array
    {
        $cache = $this->readJson($server, '/usercache.json') ?? [];
        $whitelist = $this->readJson($server, '/whitelist.json') ?? [];
        $ops = $this->readJson($server, '/ops.json') ?? [];
        $bans = $this->readJson($server, '/banned-players.json') ?? [];

        $players = [];

        $touch = function (string $uuid, string $name) use (&$players) {
            $key = strtolower($uuid ?: $name);
            if ($key === '') {
                return;
            }

            $players[$key] ??= [
                'uuid' => $uuid,
                'name' => $name,
                'whitelisted' => false,
                'operator' => false,
                'banned' => false,
                'ban_reason' => null,
                'last_seen' => null,
            ];

            if ($name !== '' && $players[$key]['name'] === '') {
                $players[$key]['name'] = $name;
            }
        };

        foreach ((array) $cache as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $touch((string) ($entry['uuid'] ?? ''), (string) ($entry['name'] ?? ''));
            $key = strtolower((string) ($entry['uuid'] ?? $entry['name'] ?? ''));
            if (isset($players[$key])) {
                $players[$key]['last_seen'] = $entry['expiresOn'] ?? $players[$key]['last_seen'];
            }
        }

        foreach ((array) $whitelist as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $uuid = (string) ($entry['uuid'] ?? '');
            $name = (string) ($entry['name'] ?? '');
            $touch($uuid, $name);
            $key = strtolower($uuid ?: $name);
            if ($key !== '' && isset($players[$key])) {
                $players[$key]['whitelisted'] = true;
            }
        }

        foreach ((array) $ops as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $uuid = (string) ($entry['uuid'] ?? '');
            $name = (string) ($entry['name'] ?? '');
            $touch($uuid, $name);
            $key = strtolower($uuid ?: $name);
            if ($key !== '' && isset($players[$key])) {
                $players[$key]['operator'] = true;
            }
        }

        foreach ((array) $bans as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $uuid = (string) ($entry['uuid'] ?? '');
            $name = (string) ($entry['name'] ?? '');
            $touch($uuid, $name);
            $key = strtolower($uuid ?: $name);
            if ($key !== '' && isset($players[$key])) {
                $players[$key]['banned'] = true;
                $players[$key]['ban_reason'] = $entry['reason'] ?? null;
            }
        }

        return collect($players)->sortBy('name')->values()->all();
    }

    /**
     * Apply a whitelist/op/ban action. The underlying JSON files are written
     * back to the server through Wings so the change survives restarts.
     */
    public function updatePlayer(Server $server, string $action, string $name, ?string $uuid = null, ?string $reason = null): array
    {
        $name = trim($name);
        if (!preg_match('/^[A-Za-z0-9_]{1,32}$/', $name)) {
            throw new \InvalidArgumentException('Player names may only contain letters, numbers and underscores (max 32 characters).');
        }

        $uuid = $uuid ?: $this->resolveUuid($name);
        if (!$uuid) {
            throw new \RuntimeException('Could not resolve that player name to a Minecraft UUID. Try again or provide the UUID.');
        }

        $whitelist = $this->readJson($server, '/whitelist.json') ?? [];
        $ops = $this->readJson($server, '/ops.json') ?? [];
        $bans = $this->readJson($server, '/banned-players.json') ?? [];

        $matches = fn (array $entry) => strtolower((string) ($entry['uuid'] ?? '')) === strtolower($uuid)
            || strtolower((string) ($entry['name'] ?? '')) === strtolower($name);

        switch ($action) {
            case 'whitelist_add':
                if (!collect($whitelist)->contains($matches)) {
                    $whitelist[] = ['uuid' => $uuid, 'name' => $name];
                }
                $this->writeJson($server, '/whitelist.json', $whitelist);
                break;
            case 'whitelist_remove':
                $whitelist = array_values(array_filter($whitelist, fn ($entry) => !$matches((array) $entry)));
                $this->writeJson($server, '/whitelist.json', $whitelist);
                break;
            case 'op_add':
                if (!collect($ops)->contains($matches)) {
                    $ops[] = [
                        'uuid' => $uuid,
                        'name' => $name,
                        'level' => 4,
                        'bypassesPlayerLimit' => false,
                    ];
                }
                $this->writeJson($server, '/ops.json', $ops);
                break;
            case 'op_remove':
                $ops = array_values(array_filter($ops, fn ($entry) => !$matches((array) $entry)));
                $this->writeJson($server, '/ops.json', $ops);
                break;
            case 'ban':
                $bans = array_values(array_filter($bans, fn ($entry) => !$matches((array) $entry)));
                $bans[] = [
                    'uuid' => $uuid,
                    'name' => $name,
                    'created' => gmdate('Y-m-d H:i:s O'),
                    'source' => 'Venom Panel',
                    'expires' => 'forever',
                    'reason' => Str::limit((string) ($reason ?: 'Banned by an operator.'), 255, ''),
                ];
                $this->writeJson($server, '/banned-players.json', $bans);
                break;
            case 'unban':
                $bans = array_values(array_filter($bans, fn ($entry) => !$matches((array) $entry)));
                $this->writeJson($server, '/banned-players.json', $bans);
                break;
            default:
                throw new \InvalidArgumentException('Unknown player action.');
        }

        return $this->players($server);
    }

    public function properties(Server $server): array
    {
        $content = $this->readText($server, '/server.properties') ?? '';
        $properties = [];

        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, '!')) {
                continue;
            }

            $position = strpos($line, '=');
            if ($position === false) {
                continue;
            }

            $properties[trim(substr($line, 0, $position))] = trim(substr($line, $position + 1));
        }

        return collect(self::EDITABLE_PROPERTIES)
            ->mapWithKeys(fn (string $key) => [$key => $properties[$key] ?? null])
            ->all();
    }

    public function updateProperties(Server $server, array $values): array
    {
        $content = $this->readText($server, '/server.properties') ?? '';
        $allowed = array_flip(self::EDITABLE_PROPERTIES);
        $updated = [];

        $lines = preg_split('/\R/', $content) ?: [];
        $seen = [];

        foreach ($lines as $index => $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || str_starts_with($trimmed, '!')) {
                continue;
            }

            $position = strpos($trimmed, '=');
            if ($position === false) {
                continue;
            }

            $key = trim(substr($trimmed, 0, $position));
            if (!isset($allowed[$key]) || !array_key_exists($key, $values)) {
                continue;
            }

            $lines[$index] = $key . '=' . $this->escapeProperty((string) $values[$key]);
            $seen[$key] = true;
            $updated[$key] = (string) $values[$key];
        }

        foreach ($values as $key => $value) {
            if (!isset($allowed[$key]) || isset($seen[$key])) {
                continue;
            }

            $lines[] = $key . '=' . $this->escapeProperty((string) $value);
            $updated[$key] = (string) $value;
        }

        $this->files->setServer($server)->putContent('/server.properties', implode("\n", $lines) . "\n");

        return $this->properties($server);
    }

    private function escapeProperty(string $value): string
    {
        // server.properties uses Java property escaping. Newlines would break
        // the file, and backslashes must be escaped before other characters.
        $value = str_replace(["\\", "\r", "\n", "\t"], ["\\\\", '', '\\n', '\\t'], $value);

        return $value;
    }

    private function resolveUuid(string $name): ?string
    {
        try {
            $response = Http::timeout(10)
                ->withHeaders(['User-Agent' => 'Venom-Panel/1.0'])
                ->get('https://api.mojang.com/users/profiles/minecraft/' . rawurlencode($name));

            if ($response->successful() && is_string($response->json('id')) && strlen($response->json('id')) === 32) {
                return $this->dashUuid($response->json('id'));
            }
        } catch (Throwable) {
            // Fall through to the offline-mode fallback below.
        }

        // Offline-mode servers derive a deterministic UUID from the name. This
        // keeps the feature usable on cracked/private servers without Mojang.
        $hash = md5('OfflinePlayer:' . $name);
        $hash[12] = '3';
        $hash[16] = dechex((hexdec($hash[16]) & 0x3) | 0x8);

        return $this->dashUuid($hash);
    }

    private function dashUuid(string $uuid): string
    {
        $uuid = strtolower(str_replace('-', '', $uuid));

        return implode('-', [
            substr($uuid, 0, 8),
            substr($uuid, 8, 4),
            substr($uuid, 12, 4),
            substr($uuid, 16, 4),
            substr($uuid, 20, 12),
        ]);
    }

    private function ensureDirectory(Server $server, string $path): void
    {
        try {
            $this->files->setServer($server)->createDirectory(basename($path), dirname($path) ?: '/');
        } catch (Throwable) {
            // The directory already existing is the common case and Wings
            // returns an error for it; ignore it.
        }
    }

    private function readText(Server $server, string $path): ?string
    {
        try {
            return $this->files->setServer($server)->getContent($path, 8 * 1024 * 1024);
        } catch (Throwable) {
            return null;
        }
    }

    private function readJson(Server $server, string $path): ?array
    {
        $content = $this->readText($server, $path);
        if ($content === null || trim($content) === '') {
            return null;
        }

        $decoded = json_decode($content, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function writeJson(Server $server, string $path, array $data): void
    {
        $this->files->setServer($server)->putContent(
            $path,
            json_encode(array_values($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
        );
    }
}
