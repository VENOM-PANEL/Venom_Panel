<?php

namespace Pterodactyl\Console\Commands\Eggs;

use Throwable;
use Illuminate\Console\Command;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Nest;
use Illuminate\Support\Arr;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Services\Nests\NestCreationService;
use Pterodactyl\Services\Eggs\MinecraftEggRepairService;
use Pterodactyl\Services\Eggs\Sharing\EggImporterService;
use Pterodactyl\Services\Eggs\Sharing\EggUpdateImporterService;

class SyncEggCatalogCommand extends Command
{
    protected $signature = 'venom:eggs:sync
                            {--only= : Comma separated nest keys to sync (e.g. minecraft,gta,bots)}
                            {--ref= : Git ref to download from (defaults to the catalog value)}
                            {--dry-run : List what would be downloaded without importing}
                            {--no-custom : Skip the bundled Venom web-app eggs}
                            {--no-builtin : Skip the bundled fixed eggs (SA-MP/open.mp, Windows 11 VM)}';

    protected $description = 'Download and import the Venom hosting egg catalog (games, bots, web apps, Node.js, databases, storage and more).';

    public function __construct(
        private EggImporterService $importer,
        private EggUpdateImporterService $updater,
        private NestCreationService $nestCreationService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $catalogPath = database_path('Seeders/eggs-catalog.json');
        if (!is_file($catalogPath)) {
            $this->error('Egg catalog manifest is missing: ' . $catalogPath);

            return self::FAILURE;
        }

        $catalog = json_decode((string) file_get_contents($catalogPath), true);
        if (!is_array($catalog) || !isset($catalog['eggs']) || !is_array($catalog['eggs'])) {
            $this->error('Egg catalog manifest is not valid JSON.');

            return self::FAILURE;
        }

        $only = collect(explode(',', (string) $this->option('only')))
            ->map(fn ($value) => trim(strtolower($value)))
            ->filter()
            ->all();

        $ref = (string) ($this->option('ref') ?: Arr::get($catalog, 'ref', 'master'));
        $baseUrl = rtrim((string) Arr::get($catalog, 'base_url', 'https://raw.githubusercontent.com/parkervcp/eggs/master/'), '/') . '/';
        if ($this->option('ref')) {
            $baseUrl = preg_replace('#/eggs/[^/]+/$#', '/eggs/' . $ref . '/', $baseUrl) ?: $baseUrl;
        }

        $nests = [];
        foreach ((array) Arr::get($catalog, 'nests', []) as $key => $definition) {
            if ($only && !in_array(strtolower((string) $key), $only, true)) {
                continue;
            }

            $nests[$key] = $this->ensureNest((string) $key, (array) $definition);
        }

        $entries = array_values(array_filter((array) $catalog['eggs'], function (array $entry) use ($only) {
            return !$only || in_array(strtolower((string) ($entry['nest'] ?? '')), $only, true);
        }));

        if ($entries === [] && $this->option('no-custom') && $this->option('no-builtin')) {
            $this->warn('No eggs matched the requested filters.');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            '%s %d catalog egg(s)%s across %d nest(s) from %s',
            $this->option('dry-run') ? 'Would import' : 'Importing',
            count($entries),
            $this->option('no-custom') ? '' : ' + bundled Venom web-app eggs',
            count($nests),
            $baseUrl
        ));

        $stats = [];
        $failures = [];

        foreach ($entries as $index => $entry) {
            $path = (string) ($entry['path'] ?? '');
            $nestKey = (string) ($entry['nest'] ?? 'games');
            if ($path === '' || !isset($nests[$nestKey])) {
                continue;
            }

            $url = $baseUrl . ltrim($path, '/');
            $number = $index + 1;

            if ($this->option('dry-run')) {
                $this->line(sprintf('  [%3d/%3d] %s -> %s', $number, count($entries), $path, $nestKey));
                continue;
            }

            try {
                $body = Http::timeout(90)
                    ->retry(2, 750)
                    ->withHeaders(['User-Agent' => 'Venom-Egg-Sync/1.0'])
                    ->get($url)
                    ->throw()
                    ->body();

                $this->importEggBody($body, $path, $nests[$nestKey]);
                $stats[$nestKey] = ($stats[$nestKey] ?? 0) + 1;
            } catch (Throwable $exception) {
                $failures[] = [$path, $exception->getMessage()];
            }

            if ($number % 25 === 0) {
                $this->line(sprintf('  … %d/%d processed', $number, count($entries)));
            }
        }

        if (!$this->option('no-custom')) {
            $customDir = database_path('Seeders/eggs/venom');
            if (is_dir($customDir)) {
                foreach (glob($customDir . '/*.json') ?: [] as $file) {
                    $nestKey = $this->customNestKey($file);
                    if ($only && !in_array($nestKey, $only, true)) {
                        continue;
                    }

                    if (!isset($nests[$nestKey])) {
                        // Custom eggs are only imported when their nest is part of the run.
                        continue;
                    }

                    if ($this->option('dry-run')) {
                        $this->line('  [custom] ' . basename($file) . ' -> ' . $nestKey);
                        continue;
                    }

                    try {
                        $this->importEggBody((string) file_get_contents($file), basename($file), $nests[$nestKey]);
                        $stats[$nestKey] = ($stats[$nestKey] ?? 0) + 1;
                    } catch (Throwable $exception) {
                        $failures[] = [basename($file), $exception->getMessage()];
                    }
                }
            }
        }

        if (!$this->option('no-builtin')) {
            $builtinDir = database_path('Seeders/eggs/builtin');
            if (is_dir($builtinDir)) {
                foreach (glob($builtinDir . '/*.json') ?: [] as $file) {
                    $nestKey = $this->builtinNestKey($file);
                    if ($only && !in_array($nestKey, $only, true)) {
                        continue;
                    }

                    if (!isset($nests[$nestKey])) {
                        continue;
                    }

                    if ($this->option('dry-run')) {
                        $this->line('  [builtin] ' . basename($file) . ' -> ' . $nestKey);
                        continue;
                    }

                    try {
                        $this->importEggBody((string) file_get_contents($file), basename($file), $nests[$nestKey]);
                        $stats[$nestKey] = ($stats[$nestKey] ?? 0) + 1;
                    } catch (Throwable $exception) {
                        $failures[] = [basename($file), $exception->getMessage()];
                    }
                }
            }
        }

        if ($this->option('dry-run')) {
            $this->info('Dry run complete — nothing was written.');

            return self::SUCCESS;
        }

        $this->newLine();
        foreach ($nests as $key => $nest) {
            $this->line(sprintf('  %-12s %-32s %d egg(s)', $key, $nest->name, $stats[$key] ?? 0));
        }

        if ($failures !== []) {
            $this->newLine();
            $this->warn(sprintf('%d egg(s) could not be imported:', count($failures)));
            foreach (array_slice($failures, 0, 15) as [$path, $message]) {
                $this->line('  - ' . $path . ': ' . $message);
            }
            if (count($failures) > 15) {
                $this->line(sprintf('  … and %d more', count($failures) - 15));
            }
        }

        // The upstream catalog still ships PaperMC v2 installers, which now
        // download an error page instead of a jar. Re-apply the v3 patches so a
        // fresh sync can never reintroduce "Invalid or corrupt jarfile".
        try {
            $minecraft = Nest::query()->where('name', 'Minecraft')->first();
            if ($minecraft) {
                $repaired = app(MinecraftEggRepairService::class)->repair($minecraft);
                $count = count(array_filter($repaired, fn (string $state) => $state === 'updated'));
                $this->line(sprintf('  %-12s %-32s %d egg(s) repaired', 'minecraft', 'PaperMC v3 installers', $count));
            }
        } catch (Throwable $exception) {
            $this->newLine();
            $this->warn('PaperMC egg repair failed: ' . $exception->getMessage());
            $this->line('  Retry with: php artisan venom:eggs:repair-minecraft');
        }

        $this->newLine();
        $this->info('Egg catalog sync finished.');

        return self::SUCCESS;
    }

    private function ensureNest(string $key, array $definition): Nest
    {
        $name = (string) Arr::get($definition, 'name', ucfirst($key));
        $author = (string) Arr::get($definition, 'author', 'eggs@venom.local');
        $description = (string) Arr::get($definition, 'description', '');

        $nest = Nest::query()->where('name', $name)->first();
        if ($nest) {
            return $nest;
        }

        return $this->nestCreationService->handle([
            'name' => $name,
            'description' => $description,
        ], $author);
    }

    private function importEggBody(string $body, string $name, Nest $nest): void
    {
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \RuntimeException('invalid JSON: ' . $exception->getMessage());
        }

        if (!is_array($decoded) || !isset($decoded['name'], $decoded['startup'], $decoded['docker_images'])) {
            throw new \RuntimeException('not a valid egg (missing name/startup/docker_images)');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'venom-egg-');
        if ($tmp === false) {
            throw new \RuntimeException('could not create a temporary file');
        }

        try {
            file_put_contents($tmp, $body);
            $upload = new UploadedFile($tmp, $name, 'application/json', null, true);
            $author = (string) ($decoded['author'] ?? 'unknown@venom.local');

            $existing = Egg::query()
                ->where('nest_id', $nest->id)
                ->where('name', (string) $decoded['name'])
                ->where('author', $author)
                ->first();

            if ($existing instanceof Egg) {
                $this->updater->handle($existing, $upload);
            } else {
                $this->importer->handle($upload, $nest->id);
            }
        } finally {
            @unlink($tmp);
        }
    }

    private function customNestKey(string $file): string
    {
        return match (basename($file)) {
            'egg-php-webapp.json', 'egg-static-webapp.json' => 'webapps',
            'egg-nodejs-webapp.json' => 'nodejs',
            'egg-linux-vps.json' => 'vps',
            default => 'webapps',
        };
    }

    private function builtinNestKey(string $file): string
    {
        return match (basename($file)) {
            'egg-samp-openmp.json' => 'gta',
            'egg-windows-11-qemu.json' => 'windows',
            default => 'games',
        };
    }
}
