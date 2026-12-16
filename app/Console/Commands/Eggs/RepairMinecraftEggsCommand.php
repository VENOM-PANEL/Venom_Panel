<?php

namespace Pterodactyl\Console\Commands\Eggs;

use Illuminate\Console\Command;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Nest;
use Pterodactyl\Services\Eggs\MinecraftEggRepairService;

class RepairMinecraftEggsCommand extends Command
{
    protected $signature = 'venom:eggs:repair-minecraft';

    protected $description = 'Repair the Minecraft eggs whose installer still uses the retired PaperMC v2 API (invalid/corrupt server.jar).';

    public function handle(MinecraftEggRepairService $repair): int
    {
        $nest = Nest::query()->where('name', 'Minecraft')->first();
        if (!$nest) {
            $this->warn('The Minecraft nest does not exist yet; nothing to repair.');

            return self::SUCCESS;
        }

        $results = $repair->repair($nest);

        foreach ($results as $name => $state) {
            $state === 'updated'
                ? $this->info(sprintf('  repaired %s', $name))
                : $this->line(sprintf('  %s (%s)', $name, $state));
        }

        $updated = count(array_filter($results, fn (string $state) => $state === 'updated'));
        $this->info(sprintf('Minecraft egg repair complete: %d egg(s) updated, %d checked.', $updated, count($results)));

        return self::SUCCESS;
    }
}
