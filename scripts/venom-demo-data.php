<?php
/**
 * Venom demo data: creates a node + allocation + server so client server pages can be
 * reviewed without Wings. Safe to re-run (skips if the demo server already exists).
 *
 * Run from the panel root: php scripts/venom-demo-data.php
 */

require __DIR__ . '/../vendor/autoload.php';

$app = require_once __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Str;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Nodes\NodeCreationService;

if (Server::where('name', 'Venom Demo SMP')->exists()) {
    echo "demo server already exists\n";
    exit(0);
}

$owner = User::where('root_admin', true)->first() ?? User::firstOrFail();

if (!Egg::query()->exists()) {
    fwrite(STDERR, "No eggs found. Run `php artisan db:seed --force` before seeding demo data.\n");
    exit(1);
}

$location = Location::firstOrCreate(
    ['short' => 'venom'],
    ['long' => 'Venom Demo Location']
);

$node = Node::where('name', 'Venom Demo Node')->first();
if (!$node) {
    $node = app(NodeCreationService::class)->handle([
        'public' => true,
        'name' => 'Venom Demo Node',
        'location_id' => $location->id,
        'description' => 'Local demo node used for UI review (no Wings daemon).',
        'fqdn' => 'node.venom.local',
        'scheme' => 'http',
        'behind_proxy' => false,
        'memory' => 8192,
        'memory_overallocate' => 0,
        'disk' => 51200,
        'disk_overallocate' => 0,
        'upload_size' => 100,
        'daemonBase' => '/var/lib/pterodactyl/volumes',
        'daemonSFTP' => 2022,
        'daemonListen' => 8080,
        'maintenance_mode' => false,
    ]);
}

$allocation = Allocation::firstOrCreate(
    ['node_id' => $node->id, 'ip' => '127.0.0.1', 'port' => 25565],
    ['alias' => 'demo.venom.local']
);

$egg = Egg::query()->where('name', 'Paper')->first() ?? Egg::query()->firstOrFail();
$uuid = (string) Str::uuid();

$server = Server::create([
    'external_id' => null,
    'uuid' => $uuid,
    'uuidShort' => substr($uuid, 0, 8),
    'node_id' => $node->id,
    'name' => 'Venom Demo SMP',
    'description' => 'A demo Paper server used to review the Venom interface.',
    'status' => null,
    'skip_scripts' => true,
    'owner_id' => $owner->id,
    'memory' => 2048,
    'swap' => 0,
    'disk' => 10240,
    'io' => 500,
    'cpu' => 100,
    'threads' => null,
    'oom_disabled' => true,
    'allocation_id' => $allocation->id,
    'nest_id' => $egg->nest_id,
    'egg_id' => $egg->id,
    'startup' => $egg->startup,
    'image' => 'ghcr.io/pterodactyl/yolks:java_17',
    'database_limit' => 5,
    'allocation_limit' => 5,
    'backup_limit' => 5,
]);

$server->installed_at = now();
$server->save();

$allocation->update(['server_id' => $server->id]);

foreach ($egg->variables as $variable) {
    \Pterodactyl\Models\ServerVariable::create([
        'server_id' => $server->id,
        'variable_id' => $variable->id,
        'variable_value' => $variable->default_value ?? '',
    ]);
}

echo "demo server created: id={$server->id} uuid={$server->uuid} name={$server->name}\n";
