<?php

namespace Pterodactyl\Services\Ai;

use Throwable;
use Illuminate\Support\Str;
use Pterodactyl\Models\Task;
use Pterodactyl\Models\User;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Database;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Permission;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Helpers\Utilities;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Services\Backups\InitiateBackupService;
use Pterodactyl\Services\Backups\DeleteBackupService;
use Pterodactyl\Services\Backups\DownloadLinkService;
use Pterodactyl\Services\Databases\DeployServerDatabaseService;
use Pterodactyl\Services\Databases\DatabaseManagementService;
use Pterodactyl\Services\Databases\DatabasePasswordService;
use Pterodactyl\Services\Servers\ReinstallServerService;
use Pterodactyl\Services\Servers\ServerBackgroundService;
use Pterodactyl\Services\Routing\ServerRoutingService;
use Pterodactyl\Services\Minecraft\MinecraftService;
use Pterodactyl\Services\Vps\VpsAccessService;
use Pterodactyl\Services\Vps\RealVpsService;
use Pterodactyl\Services\Allocations\FindAssignableAllocationService;
use Pterodactyl\Repositories\Eloquent\ServerVariableRepository;
use Pterodactyl\Repositories\Wings\DaemonPowerRepository;
use Pterodactyl\Repositories\Wings\DaemonFileRepository;
use Pterodactyl\Repositories\Wings\DaemonServerRepository;
use Pterodactyl\Repositories\Wings\DaemonCommandRepository;
use Pterodactyl\Repositories\Wings\DaemonBackupRepository;
use Pterodactyl\Exceptions\Http\Server\FileSizeTooLargeException;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;

/**
 * The set of real actions the AI assistant can perform on a server.
 *
 * Every tool re-checks the calling user's permissions and returns a structured
 * result instead of throwing, so the model can explain failures and recover.
 */
class AiToolRegistry
{
    public function __construct(
        private AiSettingsService $settings,
        private DaemonFileRepository $files,
        private DaemonCommandRepository $commands,
        private DaemonPowerRepository $power,
        private DaemonServerRepository $daemon,
        private DaemonBackupRepository $daemonBackups,
        private InitiateBackupService $backups,
        private DeleteBackupService $deleteBackup,
        private DownloadLinkService $downloadLinks,
        private DeployServerDatabaseService $deployDatabase,
        private DatabaseManagementService $databases,
        private DatabasePasswordService $databasePasswords,
        private ReinstallServerService $reinstall,
        private FindAssignableAllocationService $allocations,
        private ServerVariableRepository $variables,
        private VpsAccessService $vps,
        private RealVpsService $realVps,
        private ServerRoutingService $routing,
        private ServerBackgroundService $backgrounds,
        private MinecraftService $minecraft,
    ) {
    }

    /**
     * Tool schemas in OpenAI "tools" format.
     */
    public function definitions(): array
    {
        return [
            $this->tool('server_info', 'Get basic information about this server: name, egg, startup command, limits, allocations, current state and (if permitted) startup variables. Call this first when you need context.', []),
            $this->tool('server_logs', 'Read the newest server logs and crash reports (logs/latest.log, logs/*.log, crash-reports/*.txt and common log paths). Use this to diagnose crashes or startup failures. Returns the tail of each file.', [
                'file' => ['type' => 'string', 'description' => 'Optional exact log file path, e.g. "/logs/latest.log". Omit to auto-discover the newest logs.'],
                'lines' => ['type' => 'integer', 'description' => 'Number of trailing lines to return per file (20-500). Default 200.'],
            ]),
            $this->tool('get_resources', 'Get live CPU, memory, disk and network usage for the server from the daemon.', []),
            $this->tool('list_files', 'List files and folders in a directory. Paths are relative to the server root, e.g. "/" or "/plugins".', [
                'directory' => ['type' => 'string', 'description' => 'Directory to list. Default "/".'],
            ], ['directory']),
            $this->tool('read_file', 'Read the UTF-8 text contents of a file. Fails for binary files and very large files.', [
                'file' => ['type' => 'string', 'description' => 'File path, e.g. "/server.properties".'],
            ], ['file']),
            $this->tool('write_file', 'Create or overwrite a text file with the given contents. Use this to edit configs, scripts or plugin files. Read the file first if you need to preserve existing content.', [
                'file' => ['type' => 'string', 'description' => 'File path, e.g. "/server.properties".'],
                'content' => ['type' => 'string', 'description' => 'Full new file contents.'],
            ], ['file', 'content']),
            $this->tool('create_directory', 'Create a new directory inside the server.', [
                'name' => ['type' => 'string', 'description' => 'New directory name (no slashes).'],
                'directory' => ['type' => 'string', 'description' => 'Parent directory. Default "/".'],
            ], ['name']),
            $this->tool('rename_files', 'Rename or move one or more files/folders.', [
                'root' => ['type' => 'string', 'description' => 'Directory that contains the entries. Default "/".'],
                'files' => [
                    'type' => 'array',
                    'description' => 'Entries to rename/move.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'from' => ['type' => 'string', 'description' => 'Current path relative to root.'],
                            'to' => ['type' => 'string', 'description' => 'New path relative to root.'],
                        ],
                        'required' => ['from', 'to'],
                    ],
                ],
            ], ['files']),
            $this->tool('delete_files', 'Permanently delete files or folders. Only use after the user explicitly asked to delete them; explain the impact first.', [
                'root' => ['type' => 'string', 'description' => 'Directory that contains the entries. Default "/".'],
                'files' => [
                    'type' => 'array',
                    'description' => 'Paths relative to root to delete.',
                    'items' => ['type' => 'string'],
                ],
            ], ['files']),
            $this->tool('send_command', 'Send a command to the running game server console (the same input you would type in the console). The server must be running.', [
                'command' => ['type' => 'string', 'description' => 'Console command, without a leading slash unless the game requires it.'],
            ], ['command']),
            $this->tool('power_action', 'Change the server power state. Actions: start, stop, restart, kill.', [
                'action' => ['type' => 'string', 'enum' => Task::POWER_ACTIONS, 'description' => 'Power action to perform.'],
            ], ['action']),
            $this->tool('list_backups', 'List existing backups for this server.', []),
            $this->tool('create_backup', 'Create a new backup of the server. This can take a while and may be rate limited.', [
                'name' => ['type' => 'string', 'description' => 'Optional backup name.'],
            ]),
            $this->tool('delete_backup', 'Delete an existing backup permanently. Only use after the user explicitly asked to delete that backup.', [
                'uuid' => ['type' => 'string', 'description' => 'Backup UUID from list_backups.'],
            ], ['uuid']),
            $this->tool('restore_backup', 'Restore a completed backup over the server files. This stops the server first and can overwrite files.', [
                'uuid' => ['type' => 'string', 'description' => 'Backup UUID from list_backups.'],
                'truncate' => ['type' => 'boolean', 'description' => 'Delete existing files before restoring. Default false.'],
            ], ['uuid']),
            $this->tool('download_file', 'Download a file from an HTTP(S) URL directly into the server, for example a plugin .jar, mod, world or config. Max 64 MB.', [
                'url' => ['type' => 'string', 'description' => 'Direct download URL.'],
                'file' => ['type' => 'string', 'description' => 'Destination path, e.g. "/plugins/Plugin.jar".'],
            ], ['url', 'file']),
            $this->tool('search_plugins', 'Search Modrinth for Minecraft plugins (Paper/Spigot/Bukkit) so the user can pick one.', [
                'query' => ['type' => 'string', 'description' => 'Plugin name or keyword, e.g. "LuckPerms".'],
            ], ['query']),
            $this->tool('install_plugin', 'Install the latest compatible release of a Modrinth plugin into /plugins. Use search_plugins first if the exact slug is unknown.', [
                'project' => ['type' => 'string', 'description' => 'Modrinth project slug or id, e.g. "luckperms".'],
                'directory' => ['type' => 'string', 'description' => 'Destination directory. Default "/plugins".'],
                'game_version' => ['type' => 'string', 'description' => 'Optional Minecraft version; detected from startup variables when omitted.'],
            ], ['project']),
            $this->tool('update_startup_variable', 'Change an editable startup variable (egg variable) such as SERVER_JARFILE, MINECRAFT_VERSION or BUILD_NUMBER. A restart is usually required.', [
                'key' => ['type' => 'string', 'description' => 'Environment variable name, e.g. "MINECRAFT_VERSION".'],
                'value' => ['type' => 'string', 'description' => 'New value.'],
            ], ['key', 'value']),
            $this->tool('reinstall_server', 'Re-run the server install script. This can overwrite server files. Only use when the user explicitly asks to reinstall.', []),
            $this->tool('list_databases', 'List databases belonging to this server.', []),
            $this->tool('create_database', 'Create a new database for this server and return its credentials.', [
                'name' => ['type' => 'string', 'description' => 'Short database name (letters, numbers, dashes/underscores).'],
                'remote' => ['type' => 'string', 'description' => 'Allowed remote host. Default "%".'],
            ], ['name']),
            $this->tool('delete_database', 'Delete a database belonging to this server. Only after the user explicitly asks.', [
                'id' => ['type' => 'integer', 'description' => 'Database id from list_databases.'],
            ], ['id']),
            $this->tool('rotate_database_password', 'Generate a new password for a database and return the new credentials.', [
                'id' => ['type' => 'integer', 'description' => 'Database id from list_databases.'],
            ], ['id']),
            $this->tool('list_allocations', 'List the network allocations assigned to this server.', []),
            $this->tool('create_allocation', 'Assign an additional available network allocation to this server.', []),
            $this->tool('delete_allocation', 'Remove an additional allocation from this server. The primary allocation cannot be removed.', [
                'id' => ['type' => 'integer', 'description' => 'Allocation id from list_allocations.'],
            ], ['id']),
            $this->tool('set_primary_allocation', 'Make one of the server allocations the primary address.', [
                'id' => ['type' => 'integer', 'description' => 'Allocation id from list_allocations.'],
            ], ['id']),
            $this->tool('list_schedules', 'List the server schedules (cron jobs) and their tasks.', []),
            $this->tool('create_schedule', 'Create a cron schedule with one or more tasks. Cron fields use standard 5-field cron syntax; use "*" for every value. Tasks run in order at their time_offset seconds. Actions: power (payload start/stop/restart/kill), command (payload is the console command) or backup (no payload).', [
                'name' => ['type' => 'string', 'description' => 'Schedule name.'],
                'minute' => ['type' => 'string', 'description' => 'Cron minute, e.g. "0" or "*/15". Default "0".'],
                'hour' => ['type' => 'string', 'description' => 'Cron hour. Default "*".'],
                'day_of_month' => ['type' => 'string', 'description' => 'Cron day of month. Default "*".'],
                'month' => ['type' => 'string', 'description' => 'Cron month. Default "*".'],
                'day_of_week' => ['type' => 'string', 'description' => 'Cron day of week. Default "*".'],
                'only_when_online' => ['type' => 'boolean', 'description' => 'Skip the schedule when the server is offline. Default false.'],
                'tasks' => [
                    'type' => 'array',
                    'description' => 'Ordered task list (1-10).',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'action' => ['type' => 'string', 'enum' => ['power', 'command', 'backup']],
                            'payload' => ['type' => 'string', 'description' => 'Power action or console command. Empty for backup.'],
                            'time_offset' => ['type' => 'integer', 'description' => 'Seconds after the schedule time (0-900).'],
                        ],
                        'required' => ['action'],
                    ],
                ],
            ], ['name', 'tasks']),
            $this->tool('delete_schedule', 'Delete a server schedule permanently. Only after the user explicitly asks.', [
                'id' => ['type' => 'integer', 'description' => 'Schedule id from list_schedules.'],
            ], ['id']),
            $this->tool('vps_host', 'Get the real VPS host capabilities (KVM or noKVM/TCG acceleration, CPU, RAM, free disk, cached images) and every virtual machine on this node. Use this before creating or managing a real VPS.', []),
            $this->tool('vps_create', 'Create a real QEMU virtual machine on this node and boot it. On a KVM node it uses hardware acceleration; on a noKVM node it falls back to TCG emulation. Linux images use cloud-init and SSH; Windows uses VNC/RDP. This is an admin-only action and may download a large image.', [
                'name' => ['type' => 'string', 'description' => 'VM name, 1-64 letters/numbers/spaces/dot/dash/underscore.'],
                'os' => ['type' => 'string', 'enum' => ['linux', 'windows'], 'description' => 'Guest operating system.'],
                'image' => ['type' => 'string', 'enum' => RealVpsService::OS_IMAGES, 'description' => 'Image key: debian-12, ubuntu-24.04, ubuntu-22.04 or windows-11.'],
                'image_url' => ['type' => 'string', 'description' => 'Required for Windows unless the Windows image is already cached: https URL to a qcow2, or a .zip/.7z containing one.'],
                'memory_mb' => ['type' => 'integer', 'description' => 'RAM in MB. Minimum 512, must fit the node.'],
                'vcpu' => ['type' => 'integer', 'description' => 'vCPU count.'],
                'disk_gb' => ['type' => 'integer', 'description' => 'Disk size in GB (10-500).'],
                'ssh_key' => ['type' => 'string', 'description' => 'Optional SSH public key for Linux cloud-init.'],
                'password' => ['type' => 'string', 'description' => 'Optional root/VNC password; generated when omitted.'],
            ], ['name', 'os', 'image']),
            $this->tool('vps_control', 'Start, stop, reboot, reinstall or destroy a real virtual machine. Destroy and reinstall erase the disk. Only use after the user explicitly asks.', [
                'uuid' => ['type' => 'string', 'description' => 'VM UUID from vps_host.'],
                'action' => ['type' => 'string', 'enum' => RealVpsService::ACTIONS, 'description' => 'Action to perform.'],
            ], ['uuid', 'action']),
            $this->tool('vps_operation', 'Check a queued VPS operation (create, start, stop, reboot, reinstall, destroy, image pull). Returns state, message, result and error.', [
                'id' => ['type' => 'string', 'description' => 'Operation id returned by vps_create, vps_control or vps_pull_image.'],
            ], ['id']),
            $this->tool('vps_pull_image', 'Download and cache a VPS base image without creating a VM. Use this to pre-seed a large Windows image. Admin-only.', [
                'image' => ['type' => 'string', 'description' => 'Image key, e.g. windows-11 or a custom key.'],
                'image_url' => ['type' => 'string', 'description' => 'Optional https URL to a qcow2 or an archive containing one.'],
            ], ['image']),
            $this->tool('vps_status', 'Get the Linux VPS tunnel status, public sshx/tmate links and recent tunnel logs. Use this before starting a tunnel so you can tell the user what is already running.', []),
            $this->tool('vps_tunnel', 'Start or stop an sshx or tmate tunnel inside the Linux VPS and return its public link. sshx is a browser terminal; tmate is an SSH/web terminal.', [
                'provider' => ['type' => 'string', 'enum' => VpsAccessService::PROVIDERS, 'description' => 'Tunnel provider.'],
                'action' => ['type' => 'string', 'enum' => ['start', 'stop'], 'description' => 'Start or stop the tunnel.'],
            ], ['provider', 'action']),
            $this->tool('vps_exec', 'Run a shell command inside the Linux VPS container as its unprivileged user and return stdout, stderr and the exit code. Commands run in /home/container and time out after 5 minutes. Use this for package installs, service setup, git clones and anything else the VPS should do.', [
                'command' => ['type' => 'string', 'description' => 'Shell command to run, e.g. "uname -a" or "nohup ./bot &".'],
            ], ['command']),
            $this->tool('routing_status', 'Get the public routing/tunnel state for this server (pinggy/bore TCP route or Minekube Connect address).', []),
            $this->tool('routing_start', 'Start a public route for this server. Use provider "pinggy" (recommended, 60-minute free tunnel), "bore" for another TCP tunnel, or "minekube" for a Minecraft Connect address. The server must be running for pinggy/bore.', [
                'provider' => ['type' => 'string', 'enum' => ServerRoutingService::PROVIDERS, 'description' => 'Routing provider.'],
            ], ['provider']),
            $this->tool('routing_stop', 'Stop the active public route for this server.', []),
            $this->tool('set_background', 'Set the dashboard background image for this server from an https URL. The card on the dashboard will show only the server name, CPU, RAM and disk over it.', [
                'url' => ['type' => 'string', 'description' => 'Public http(s) image URL.'],
            ], ['url']),
            $this->tool('clear_background', 'Remove the custom dashboard background for this server.', []),
            $this->tool('minecraft_properties', 'Read the editable server.properties values (MOTD, difficulty, player limits, online mode, etc.). Only available for Minecraft servers.', []),
            $this->tool('update_minecraft_properties', 'Update one or more editable server.properties values. A restart applies most changes. Only available for Minecraft servers. Example: {"motd":"My server","max-players":"20"}.', [
                'properties' => [
                    'type' => 'object',
                    'description' => 'Map of server.properties keys to new string values.',
                    'additionalProperties' => ['type' => 'string'],
                ],
            ], ['properties']),
        ];
    }

    /**
     * Execute a tool call for the given server/user.
     *
     * @return array{ok: bool, summary: string, data?: mixed}
     */
    public function execute(string $name, array $args, Server $server, User $user): array
    {
        try {
            return match ($name) {
                'server_info' => $this->serverInfo($server, $user),
                'server_logs' => $this->serverLogs($server, $user, $args),
                'get_resources' => $this->resources($server),
                'list_files' => $this->listFiles($server, $user, $args),
                'read_file' => $this->readFile($server, $user, $args),
                'write_file' => $this->writeFile($server, $user, $args),
                'create_directory' => $this->createDirectory($server, $user, $args),
                'rename_files' => $this->renameFiles($server, $user, $args),
                'delete_files' => $this->deleteFiles($server, $user, $args),
                'send_command' => $this->sendCommand($server, $user, $args),
                'power_action' => $this->powerAction($server, $user, $args),
                'list_backups' => $this->listBackups($server, $user),
                'create_backup' => $this->createBackup($server, $user, $args),
                'delete_backup' => $this->deleteBackup($server, $user, $args),
                'restore_backup' => $this->restoreBackup($server, $user, $args),
                'download_file' => $this->downloadFile($server, $user, $args),
                'search_plugins' => $this->searchPlugins($args),
                'install_plugin' => $this->installPlugin($server, $user, $args),
                'update_startup_variable' => $this->updateStartupVariable($server, $user, $args),
                'reinstall_server' => $this->reinstallServer($server, $user),
                'list_databases' => $this->listDatabases($server, $user),
                'create_database' => $this->createDatabase($server, $user, $args),
                'delete_database' => $this->deleteDatabase($server, $user, $args),
                'rotate_database_password' => $this->rotateDatabasePassword($server, $user, $args),
                'list_allocations' => $this->listAllocations($server, $user),
                'create_allocation' => $this->createAllocation($server, $user),
                'delete_allocation' => $this->deleteAllocation($server, $user, $args),
                'set_primary_allocation' => $this->setPrimaryAllocation($server, $user, $args),
                'list_schedules' => $this->listSchedules($server, $user),
                'create_schedule' => $this->createSchedule($server, $user, $args),
                'delete_schedule' => $this->deleteSchedule($server, $user, $args),
                'vps_host' => $this->vpsHost($server, $user),
                'vps_create' => $this->vpsCreate($server, $user, $args),
                'vps_control' => $this->vpsControl($server, $user, $args),
                'vps_operation' => $this->vpsOperation($server, $user, $args),
                'vps_pull_image' => $this->vpsPullImage($server, $user, $args),
                'vps_status' => $this->vpsStatus($server, $user),
                'vps_tunnel' => $this->vpsTunnel($server, $user, $args),
                'vps_exec' => $this->vpsExec($server, $user, $args),
                'routing_status' => $this->routingStatus($server, $user),
                'routing_start' => $this->routingStart($server, $user, $args),
                'routing_stop' => $this->routingStop($server, $user),
                'set_background' => $this->setBackground($server, $user, $args),
                'clear_background' => $this->clearBackground($server, $user),
                'minecraft_properties' => $this->minecraftProperties($server, $user),
                'update_minecraft_properties' => $this->updateMinecraftProperties($server, $user, $args),
                default => $this->fail("Unknown tool '{$name}'."),
            };
        } catch (Throwable $exception) {
            return $this->error($exception);
        }
    }

    private function serverInfo(Server $server, User $user): array
    {
        $server->loadMissing(['egg', 'nest', 'node', 'allocations']);

        $data = [
            'name' => $server->name,
            'uuid' => $server->uuid,
            'description' => $server->description,
            'node' => $server->node?->name,
            'nest' => $server->nest?->name,
            'egg' => $server->egg?->name,
            'startup' => $server->startup,
            'docker_image' => $server->image,
            'limits' => [
                'memory_mb' => $server->memory,
                'disk_mb' => $server->disk,
                'cpu_percent' => $server->cpu,
                'swap_mb' => $server->swap,
                'io_weight' => $server->io,
                'threads' => $server->threads,
            ],
            'feature_limits' => [
                'databases' => $server->database_limit,
                'allocations' => $server->allocation_limit,
                'backups' => $server->backup_limit,
            ],
            'allocations' => $server->allocations
                ->map(fn ($allocation) => $allocation->ip . ':' . $allocation->port)
                ->values()
                ->all(),
            'state' => 'unknown',
        ];

        try {
            $details = $this->daemon->setServer($server)->getDetails();
            $data['state'] = (string) ($details['state'] ?? 'unknown');
            $data['resources'] = $details['utilization'] ?? null;
        } catch (Throwable) {
            // The daemon is offline/unavailable; static info is still useful.
        }

        if ($user->can(Permission::ACTION_STARTUP_READ, $server)) {
            $data['variables'] = $server->variables
                ->map(fn ($variable) => [
                    'name' => $variable->name,
                    'env' => $variable->env_variable,
                    'value' => $variable->server_value,
                ])
                ->values()
                ->all();
        }

        return $this->ok('Retrieved server information.', $data);
    }

    private function serverLogs(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_FILE_READ_CONTENT]);

        $lines = (int) ($args['lines'] ?? 200);
        $lines = max(20, min(500, $lines));
        $requested = trim((string) ($args['file'] ?? ''));

        $candidates = [];
        if ($requested !== '') {
            $candidates[] = $this->path($requested, 'file');
        } else {
            $candidates = [
                '/logs/latest.log',
                '/logs/current.log',
                '/proxy.log',
                '/server.log',
                '/console.log',
                '/output_log.txt',
                '/log.txt',
            ];

            foreach (['/logs', '/crash-reports', '/log'] as $directory) {
                try {
                    $entries = $this->files->setServer($server)->getDirectory($directory);
                } catch (Throwable) {
                    continue;
                }

                usort($entries, fn ($a, $b) => strcmp(
                    (string) ($b['modified_at'] ?? ''),
                    (string) ($a['modified_at'] ?? '')
                ));

                foreach (array_slice($entries, 0, 8) as $entry) {
                    if (!is_array($entry) || empty($entry['is_file'])) {
                        continue;
                    }

                    $name = (string) ($entry['name'] ?? '');
                    $isCrash = str_contains($directory, 'crash');
                    if ($isCrash) {
                        if (!preg_match('/\.(txt|log)$/i', $name)) {
                            continue;
                        }
                    } elseif (!preg_match('/\.log$/i', $name)) {
                        continue;
                    }

                    $candidates[] = rtrim($directory, '/') . '/' . $name;
                }
            }
        }

        $found = [];
        $errors = [];
        foreach (array_values(array_unique($candidates)) as $path) {
            if (count($found) >= 8) {
                break;
            }

            try {
                $content = $this->files->setServer($server)->getContent($path, 4194304);
            } catch (FileSizeTooLargeException) {
                $errors[$path] = 'larger than 4 MB';
                continue;
            } catch (Throwable) {
                $errors[$path] = 'not readable';
                continue;
            }

            if (preg_match('//u', $content) !== 1) {
                $errors[$path] = 'binary or not UTF-8';
                continue;
            }

            $content = str_replace(["\r\n", "\r"], "\n", $content);
            $all = explode("\n", $content);
            $tail = implode("\n", array_slice($all, -$lines));
            $found[$path] = mb_substr($tail, -120000);
        }

        if ($found === []) {
            return $this->fail('No readable log files were found. The server may not have written logs yet, or only compressed logs exist.');
        }

        Activity::event('server:file.read')->property('files', implode(', ', array_keys($found)))->log();

        return $this->ok(
            sprintf('Read %d log file%s.', count($found), count($found) === 1 ? '' : 's'),
            ['logs' => $found, 'errors' => $errors]
        );
    }

    private function resources(Server $server): array
    {
        $details = $this->daemon->setServer($server)->getDetails();
        $data = [
            'state' => $details['state'] ?? 'unknown',
            'is_suspended' => (bool) ($details['is_suspended'] ?? false),
            'resources' => $details['utilization'] ?? $details['resources'] ?? [],
        ];

        return $this->ok('Retrieved live resource usage.', $data);
    }

    private function listFiles(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_FILE_READ]);

        $directory = $this->path($args['directory'] ?? '/', 'directory');
        $entries = $this->files->setServer($server)->getDirectory($directory);

        $items = [];
        foreach ((array) $entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $items[] = [
                'name' => (string) ($entry['name'] ?? ''),
                'type' => !empty($entry['file']) ? 'file' : 'directory',
                'size' => (int) ($entry['size'] ?? 0),
                'mode' => (string) ($entry['mode'] ?? ''),
                'symlink' => (bool) ($entry['symlink'] ?? false),
                'modified' => (string) ($entry['modified'] ?? ''),
            ];
        }

        usort($items, function (array $a, array $b) {
            if ($a['type'] !== $b['type']) {
                return $a['type'] === 'directory' ? -1 : 1;
            }

            return strcasecmp($a['name'], $b['name']);
        });

        $truncated = count($items) > 250;
        $items = array_slice($items, 0, 250);

        return $this->ok(
            sprintf('Listed %d entr%s in %s.', count($items), count($items) === 1 ? 'y' : 'ies', $directory),
            ['directory' => $directory, 'entries' => $items, 'truncated' => $truncated]
        );
    }

    private function readFile(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_FILE_READ_CONTENT]);

        $path = $this->path($args['file'] ?? '', 'file');
        $limit = max(1024, (int) config('ai.max_file_read_bytes', 60000));

        try {
            $content = $this->files->setServer($server)->getContent($path, $limit);
        } catch (FileSizeTooLargeException) {
            return $this->fail(sprintf('File "%s" is larger than the %d byte read limit. Ask the user for a smaller target or a specific section.', $path, $limit));
        }

        $bytes = strlen($content);
        $truncated = false;
        if ($bytes > $limit) {
            $content = substr($content, 0, $limit);
            $truncated = true;
        }

        if (preg_match('//u', $content) !== 1) {
            return $this->fail(sprintf('File "%s" is binary or not valid UTF-8, so it cannot be edited as text.', $path));
        }

        Activity::event('server:file.read')->property('file', $path)->log();

        return $this->ok(
            sprintf('Read %d bytes from %s%s.', strlen($content), $path, $truncated ? ' (truncated)' : ''),
            ['file' => $path, 'content' => $content, 'bytes' => $bytes, 'truncated' => $truncated]
        );
    }

    private function writeFile(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_FILE_CREATE]);
        $this->requireFeature('allow_file_write', 'File writing');

        $path = $this->path($args['file'] ?? '', 'file');
        $content = $args['content'] ?? null;
        if (!is_string($content)) {
            return $this->fail('The "content" argument must be a string.');
        }

        $limit = max(1024, (int) config('ai.max_file_write_bytes', 300000));
        if (strlen($content) > $limit) {
            return $this->fail(sprintf('Refusing to write %d bytes; the limit is %d bytes.', strlen($content), $limit));
        }

        $this->files->setServer($server)->putContent($path, $content);
        Activity::event('server:file.write')->property('file', $path)->log();

        return $this->ok(
            sprintf('Wrote %d bytes to %s.', strlen($content), $path),
            ['file' => $path, 'bytes' => strlen($content)]
        );
    }

    private function createDirectory(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_FILE_CREATE]);
        $this->requireFeature('allow_file_write', 'File writing');

        $name = $this->simpleName($args['name'] ?? '', 'name');
        $directory = $this->path($args['directory'] ?? '/', 'directory');

        $this->files->setServer($server)->createDirectory($name, $directory);

        return $this->ok(sprintf('Created directory "%s" inside %s.', $name, $directory), ['name' => $name, 'directory' => $directory]);
    }

    private function renameFiles(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_FILE_UPDATE]);

        $root = $this->path($args['root'] ?? '/', 'root');
        $files = $args['files'] ?? null;
        if (!is_array($files) || empty($files) || count($files) > 50) {
            return $this->fail('The "files" argument must be an array of 1–50 {from,to} entries.');
        }

        $normalized = [];
        foreach ($files as $entry) {
            if (!is_array($entry)) {
                return $this->fail('Each rename entry must be an object with "from" and "to".');
            }
            $normalized[] = [
                'from' => $this->path($entry['from'] ?? '', 'from'),
                'to' => $this->path($entry['to'] ?? '', 'to'),
            ];
        }

        $this->files->setServer($server)->renameFiles($root, $normalized);

        return $this->ok(sprintf('Renamed/moved %d entr%s.', count($normalized), count($normalized) === 1 ? 'y' : 'ies'), ['files' => $normalized]);
    }

    private function deleteFiles(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_FILE_DELETE]);
        $this->requireFeature('allow_delete', 'Deleting files');

        $root = $this->path($args['root'] ?? '/', 'root');
        $files = $args['files'] ?? null;
        if (!is_array($files) || empty($files) || count($files) > 50) {
            return $this->fail('The "files" argument must be an array of 1–50 paths.');
        }

        $normalized = [];
        foreach ($files as $file) {
            if (!is_string($file) || trim($file) === '') {
                return $this->fail('Every delete entry must be a non-empty path string.');
            }
            $normalized[] = $this->path($file, 'files');
        }

        $this->files->setServer($server)->deleteFiles($root, $normalized);
        Activity::event('server:file.delete')->property('files', implode(', ', $normalized))->log();

        return $this->ok(sprintf('Deleted %d entr%s.', count($normalized), count($normalized) === 1 ? 'y' : 'ies'), ['files' => $normalized]);
    }

    private function sendCommand(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_CONTROL_CONSOLE]);
        $this->requireFeature('allow_command', 'Sending console commands');

        $command = $args['command'] ?? null;
        if (!is_string($command) || trim($command) === '' || strlen($command) > 1000) {
            return $this->fail('The "command" argument must be a non-empty string up to 1000 characters.');
        }

        $command = trim($command);
        $this->commands->setServer($server)->send($command);
        Activity::event('server:console.command')->property('command', $command)->log();

        return $this->ok('Command sent to the server console.', ['command' => $command]);
    }

    private function powerAction(Server $server, User $user, array $args): array
    {
        $this->requireFeature('allow_power', 'Power actions');

        $action = $args['action'] ?? null;
        if (!is_string($action) || !in_array($action, Task::POWER_ACTIONS, true)) {
            return $this->fail('The "action" argument must be one of: ' . implode(', ', Task::POWER_ACTIONS) . '.');
        }

        $permission = Task::permissionForAction(Task::ACTION_POWER, $action);
        if ($permission === null) {
            return $this->fail("Unsupported power action '{$action}'.");
        }

        $this->requirePermission($user, $server, [$permission]);

        $this->power->setServer($server)->send($action);
        Activity::event(strtolower("server:power.{$action}"))->log();

        return $this->ok("Sent power action '{$action}'.", ['action' => $action]);
    }

    private function listBackups(Server $server, User $user): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_BACKUP_READ]);

        $backups = $server->backups()
            ->orderByDesc('created_at')
            ->limit(30)
            ->get(['uuid', 'name', 'bytes', 'is_successful', 'is_locked', 'completed_at', 'created_at'])
            ->map(fn ($backup) => [
                'uuid' => $backup->uuid,
                'name' => $backup->name,
                'bytes' => $backup->bytes,
                'successful' => $backup->is_successful,
                'locked' => $backup->is_locked,
                'completed_at' => optional($backup->completed_at)->toIso8601String(),
                'created_at' => optional($backup->created_at)->toIso8601String(),
            ])
            ->values()
            ->all();

        return $this->ok(sprintf('Found %d backup%s.', count($backups), count($backups) === 1 ? '' : 's'), ['backups' => $backups]);
    }

    private function createBackup(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_BACKUP_CREATE]);

        $name = $args['name'] ?? null;
        if ($name !== null && (!is_string($name) || strlen($name) > 191)) {
            return $this->fail('The "name" argument must be a string up to 191 characters.');
        }

        $backup = $this->backups->handle($server, $name);
        Activity::event('server:backup.start')->property('name', $backup->name)->log();

        return $this->ok(
            sprintf('Backup "%s" has been queued.', $backup->name),
            ['uuid' => $backup->uuid, 'name' => $backup->name]
        );
    }

    private function deleteBackup(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_BACKUP_DELETE]);

        $backup = $this->findBackup($server, $args);
        $this->deleteBackup->handle($backup);
        Activity::event('server:backup.delete')->subject($backup)->property('name', $backup->name)->log();

        return $this->ok(sprintf('Deleted backup "%s".', $backup->name), ['uuid' => $backup->uuid]);
    }

    private function restoreBackup(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_BACKUP_RESTORE]);

        if (!is_null($server->status)) {
            return $this->fail('The server is busy (installing or restoring) and cannot restore a backup right now.');
        }

        $backup = $this->findBackup($server, $args);
        if (!$backup->is_successful || is_null($backup->completed_at)) {
            return $this->fail('That backup is not completed successfully, so it cannot be restored.');
        }

        $url = null;
        if ($backup->disk === Backup::ADAPTER_AWS_S3) {
            $url = $this->downloadLinks->handle($backup, $user);
        }

        $previous = $server->status;
        $server->update(['status' => Server::STATUS_RESTORING_BACKUP]);

        try {
            $this->daemonBackups->setServer($server)->restore($backup, $url, (bool) ($args['truncate'] ?? false));
        } catch (Throwable $exception) {
            $server->update(['status' => $previous]);

            throw $exception;
        }

        Activity::event('server:backup.restore')
            ->subject($backup)
            ->property(['name' => $backup->name, 'truncate' => (bool) ($args['truncate'] ?? false)])
            ->log();

        return $this->ok(sprintf('Restore of "%s" has started.', $backup->name), ['uuid' => $backup->uuid]);
    }

    private function downloadFile(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_FILE_CREATE]);
        $this->requireFeature('allow_file_write', 'File writing');

        $url = $this->httpUrl($args['url'] ?? null);
        $path = $this->path($args['file'] ?? '', 'file');
        $limit = $this->downloadLimit();

        $response = Http::timeout(120)
            ->withUserAgent('Venom-Panel-AI/1.0')
            ->get($url);

        if (!$response->successful()) {
            return $this->fail(sprintf('The download URL returned HTTP %d.', $response->status()));
        }

        $content = $response->body();
        if (strlen($content) > $limit) {
            return $this->fail(sprintf('The downloaded file is larger than the %d MB limit.', (int) ($limit / 1048576)));
        }

        $this->files->setServer($server)->putContent($path, $content);
        Activity::event('server:file.write')->property('file', $path)->log();

        return $this->ok(
            sprintf('Downloaded %d bytes to %s.', strlen($content), $path),
            ['file' => $path, 'bytes' => strlen($content), 'url' => $url]
        );
    }

    private function searchPlugins(array $args): array
    {
        $query = trim((string) ($args['query'] ?? ''));
        if ($query === '' || mb_strlen($query) > 100) {
            return $this->fail('The "query" argument must be 1–100 characters.');
        }

        $response = Http::timeout(20)
            ->withUserAgent('Venom-Panel-AI/1.0')
            ->get('https://api.modrinth.com/v2/search', [
                'query' => $query,
                'limit' => 10,
                'index' => 'relevance',
            ]);

        if (!$response->successful()) {
            return $this->fail(sprintf('Modrinth search failed with HTTP %d.', $response->status()));
        }

        $hits = [];
        foreach ((array) $response->json('hits', []) as $hit) {
            if (!is_array($hit)) {
                continue;
            }

            $hits[] = [
                'slug' => (string) ($hit['slug'] ?? ''),
                'title' => (string) ($hit['title'] ?? ''),
                'description' => (string) ($hit['description'] ?? ''),
                'downloads' => (int) ($hit['downloads'] ?? 0),
                'categories' => array_values((array) ($hit['categories'] ?? [])),
                'loaders' => array_values((array) ($hit['loaders'] ?? [])),
            ];
        }

        return $this->ok(sprintf('Found %d Modrinth project%s.', count($hits), count($hits) === 1 ? '' : 's'), ['results' => $hits]);
    }

    private function installPlugin(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_FILE_CREATE]);
        $this->requireFeature('allow_file_write', 'File writing');

        $project = trim((string) ($args['project'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_.-]{1,100}$/', $project)) {
            return $this->fail('The "project" argument must be a Modrinth slug or id.');
        }

        $directory = rtrim($this->path($args['directory'] ?? '/plugins', 'directory'), '/');
        if ($directory === '') {
            $directory = '';
        }

        $loaders = $this->minecraftLoaders($server);
        $gameVersion = trim((string) ($args['game_version'] ?? ''));
        if ($gameVersion === '') {
            $gameVersion = $this->detectMinecraftVersion($server);
        }

        $version = $this->resolveModrinthVersion($project, $loaders, $gameVersion);
        if ($version === null) {
            return $this->fail(sprintf('No compatible release was found for "%s" (%s).', $project, implode('/', $loaders)));
        }

        $file = null;
        foreach ((array) ($version['files'] ?? []) as $candidate) {
            if (is_array($candidate) && !empty($candidate['url'])) {
                if (!empty($candidate['primary'])) {
                    $file = $candidate;
                    break;
                }
                $file = $file ?? $candidate;
            }
        }

        if ($file === null) {
            return $this->fail('That Modrinth release has no downloadable file.');
        }

        $filename = basename((string) ($file['filename'] ?? ''));
        if ($filename === '' || !preg_match('/^[A-Za-z0-9._ +()-]+$/', $filename)) {
            return $this->fail('The release filename is not safe to write.');
        }

        $size = (int) ($file['size'] ?? 0);
        if ($size > $this->downloadLimit()) {
            return $this->fail(sprintf('That plugin is larger than the %d MB limit.', (int) ($this->downloadLimit() / 1048576)));
        }

        $response = Http::timeout(120)
            ->withUserAgent('Venom-Panel-AI/1.0')
            ->get((string) $file['url']);

        if (!$response->successful()) {
            return $this->fail(sprintf('The plugin download returned HTTP %d.', $response->status()));
        }

        $content = $response->body();
        if (strlen($content) > $this->downloadLimit()) {
            return $this->fail(sprintf('That plugin is larger than the %d MB limit.', (int) ($this->downloadLimit() / 1048576)));
        }

        $path = ($directory === '' ? '' : $directory) . '/' . $filename;
        $this->files->setServer($server)->putContent($path, $content);
        Activity::event('server:file.write')->property('file', $path)->log();

        return $this->ok(
            sprintf('Installed %s %s to %s.', (string) ($version['name'] ?? $project), (string) ($version['version_number'] ?? ''), $path),
            [
                'project' => $project,
                'version' => (string) ($version['version_number'] ?? ''),
                'file' => $path,
                'bytes' => strlen($content),
            ]
        );
    }

    private function updateStartupVariable(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_STARTUP_UPDATE]);

        $key = trim((string) ($args['key'] ?? ''));
        $value = $args['value'] ?? null;
        if ($key === '' || !is_scalar($value)) {
            return $this->fail('The "key" and "value" arguments are required.');
        }

        $value = (string) $value;
        $variable = $server->variables()->where('env_variable', $key)->first();
        if (!$variable) {
            return $this->fail(sprintf('There is no startup variable named "%s".', $key));
        }
        if (!$variable->user_viewable) {
            return $this->fail('That startup variable is not visible to users.');
        }
        if (!$variable->user_editable) {
            return $this->fail('That startup variable is read-only.');
        }

        $validator = validator(['value' => $value], ['value' => $variable->rules]);
        if ($validator->fails()) {
            return $this->fail('Invalid value: ' . $validator->errors()->first('value'));
        }

        $this->variables->updateOrCreate(
            ['server_id' => $server->id, 'variable_id' => $variable->id],
            ['variable_value' => $value]
        );

        Activity::event('server:startup.edit')
            ->subject($variable)
            ->property(['variable' => $key, 'new' => $value])
            ->log();

        return $this->ok(sprintf('Set %s to "%s". Restart the server to apply it.', $key, $value), ['key' => $key, 'value' => $value]);
    }

    private function reinstallServer(Server $server, User $user): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_SETTINGS_REINSTALL]);

        if (!$server->canBeReinstalled()) {
            return $this->fail('This server cannot be reinstalled right now.');
        }

        $this->reinstall->handle($server);
        Activity::event('server:reinstall')->log();

        return $this->ok('The server reinstall has started. Files may be replaced.');
    }

    private function listDatabases(Server $server, User $user): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_DATABASE_READ]);

        $databases = $server->databases()
            ->with('host')
            ->get()
            ->map(fn (Database $database) => [
                'id' => $database->id,
                'name' => $database->database,
                'username' => $database->username,
                'host' => $database->host?->name,
                'remote' => $database->remote,
                'max_connections' => $database->max_connections,
            ])
            ->values()
            ->all();

        return $this->ok(sprintf('Found %d database%s.', count($databases), count($databases) === 1 ? '' : 's'), ['databases' => $databases]);
    }

    private function createDatabase(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_DATABASE_CREATE]);

        $name = trim((string) ($args['name'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_-]{3,48}$/', $name)) {
            return $this->fail('The "name" argument must be 3–48 letters, numbers, dashes or underscores.');
        }

        $remote = trim((string) ($args['remote'] ?? '%'));
        if (!preg_match('/^[\w\-\/.%:]+$/', $remote)) {
            return $this->fail('The "remote" argument contains invalid characters.');
        }

        if (!is_null($server->database_limit) && $server->databases()->count() >= $server->database_limit) {
            return $this->fail('The database limit for this server has been reached.');
        }

        $database = $this->deployDatabase->handle($server, ['database' => $name, 'remote' => $remote]);
        Activity::event('server:database.create')->subject($database)->property('name', $database->database)->log();

        return $this->ok(
            sprintf('Created database "%s".', $database->database),
            [
                'id' => $database->id,
                'database' => $database->database,
                'username' => $database->username,
                'password' => $this->databasePassword($database),
                'host' => $database->host?->name,
                'remote' => $database->remote,
            ]
        );
    }

    private function deleteDatabase(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_DATABASE_DELETE]);

        $database = $this->findDatabase($server, $args);
        $this->databases->delete($database);
        Activity::event('server:database.delete')->subject($database)->property('name', $database->database)->log();

        return $this->ok(sprintf('Deleted database "%s".', $database->database), ['id' => $database->id]);
    }

    private function rotateDatabasePassword(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_DATABASE_UPDATE]);

        $database = $this->findDatabase($server, $args);
        $password = $this->databasePasswords->handle($database);
        Activity::event('server:database.rotate-password')->subject($database)->property('name', $database->database)->log();

        return $this->ok(
            sprintf('Rotated the password for "%s".', $database->database),
            ['id' => $database->id, 'database' => $database->database, 'username' => $database->username, 'password' => $password]
        );
    }

    private function listAllocations(Server $server, User $user): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_ALLOCATION_READ]);

        $allocations = $server->allocations()
            ->get()
            ->map(fn (Allocation $allocation) => [
                'id' => $allocation->id,
                'ip' => $allocation->ip,
                'port' => $allocation->port,
                'alias' => $allocation->ip_alias,
                'address' => $allocation->toString(),
                'primary' => $allocation->id === $server->allocation_id,
                'notes' => $allocation->notes,
            ])
            ->values()
            ->all();

        return $this->ok(sprintf('Found %d allocation%s.', count($allocations), count($allocations) === 1 ? '' : 's'), ['allocations' => $allocations]);
    }

    private function createAllocation(Server $server, User $user): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_ALLOCATION_CREATE]);

        if (!is_null($server->allocation_limit) && $server->allocations()->count() >= $server->allocation_limit) {
            return $this->fail('The allocation limit for this server has been reached.');
        }

        $allocation = $this->allocations->handle($server);
        Activity::event('server:allocation.create')->subject($allocation)->property('allocation', $allocation->toString())->log();

        return $this->ok(sprintf('Assigned allocation %s.', $allocation->toString()), ['id' => $allocation->id, 'address' => $allocation->toString()]);
    }

    private function deleteAllocation(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_ALLOCATION_DELETE]);

        $allocation = $this->findAllocation($server, $args);
        if ($allocation->id === $server->allocation_id) {
            return $this->fail('The primary allocation cannot be deleted. Set another allocation as primary first.');
        }

        Allocation::query()->whereKey($allocation->id)->update(['notes' => null, 'server_id' => null]);
        Activity::event('server:allocation.delete')->subject($allocation)->property('allocation', $allocation->toString())->log();

        return $this->ok(sprintf('Removed allocation %s.', $allocation->toString()), ['id' => $allocation->id]);
    }

    private function setPrimaryAllocation(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_ALLOCATION_UPDATE]);

        $allocation = $this->findAllocation($server, $args);
        $server->forceFill(['allocation_id' => $allocation->id])->save();
        Activity::event('server:allocation.primary')->subject($allocation)->property('allocation', $allocation->toString())->log();

        return $this->ok(sprintf('Set %s as the primary allocation.', $allocation->toString()), ['id' => $allocation->id]);
    }

    private function listSchedules(Server $server, User $user): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_SCHEDULE_READ]);

        $schedules = $server->schedules()
            ->with('tasks')
            ->orderBy('id')
            ->get()
            ->map(fn (Schedule $schedule) => [
                'id' => $schedule->id,
                'name' => $schedule->name,
                'cron' => trim(implode(' ', [
                    $schedule->cron_minute,
                    $schedule->cron_hour,
                    $schedule->cron_day_of_month,
                    $schedule->cron_month,
                    $schedule->cron_day_of_week,
                ])),
                'active' => (bool) $schedule->is_active,
                'only_when_online' => (bool) $schedule->only_when_online,
                'next_run_at' => optional($schedule->next_run_at)->toIso8601String(),
                'last_run_at' => optional($schedule->last_run_at)->toIso8601String(),
                'tasks' => $schedule->tasks->map(fn (Task $task) => [
                    'id' => $task->id,
                    'action' => $task->action,
                    'payload' => $task->payload,
                    'time_offset' => $task->time_offset,
                ])->values()->all(),
            ])
            ->values()
            ->all();

        return $this->ok(sprintf('Found %d schedule%s.', count($schedules), count($schedules) === 1 ? '' : 's'), ['schedules' => $schedules]);
    }

    private function createSchedule(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_SCHEDULE_CREATE]);

        $name = trim((string) ($args['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 191) {
            return $this->fail('The "name" argument must be 1-191 characters.');
        }

        $cron = [];
        foreach (['minute' => '0', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*'] as $key => $default) {
            $value = trim((string) ($args[$key] ?? $default));
            if ($value === '' || !preg_match('/^[0-9*,\-\/A-Za-z]+$/', $value)) {
                return $this->fail(sprintf('The "%s" cron field is invalid.', $key));
            }
            $cron[$key] = $value;
        }

        $tasks = $args['tasks'] ?? null;
        if (!is_array($tasks) || $tasks === [] || count($tasks) > 10) {
            return $this->fail('The "tasks" argument must contain 1-10 tasks.');
        }

        try {
            $nextRun = Utilities::getScheduleNextRunDate(
                $cron['minute'],
                $cron['hour'],
                $cron['day_of_month'],
                $cron['month'],
                $cron['day_of_week']
            );
        } catch (Throwable) {
            return $this->fail('The cron expression is not valid.');
        }

        $clean = [];
        foreach ($tasks as $task) {
            if (!is_array($task)) {
                return $this->fail('Every task must be an object.');
            }

            $action = (string) ($task['action'] ?? '');
            if (!in_array($action, [Task::ACTION_POWER, Task::ACTION_COMMAND, Task::ACTION_BACKUP], true)) {
                return $this->fail('Task actions must be power, command or backup.');
            }

            $payload = trim((string) ($task['payload'] ?? ''));
            if ($action === Task::ACTION_POWER) {
                if (!in_array($payload, Task::POWER_ACTIONS, true)) {
                    return $this->fail('Power task payloads must be start, stop, restart or kill.');
                }
            } elseif ($action === Task::ACTION_COMMAND) {
                if ($payload === '' || strlen($payload) > 1000) {
                    return $this->fail('Command task payloads must be 1-1000 characters.');
                }
            } else {
                $payload = '';
            }

            $permission = Task::permissionForAction($action, $payload);
            if ($permission !== null) {
                $this->requirePermission($user, $server, [$permission]);
            }

            $offset = (int) ($task['time_offset'] ?? 0);
            if ($offset < 0 || $offset > 900) {
                return $this->fail('time_offset must be between 0 and 900 seconds.');
            }

            $clean[] = [
                'action' => $action,
                'payload' => $payload,
                'time_offset' => $offset,
            ];
        }

        $schedule = DB::transaction(function () use ($server, $name, $cron, $clean, $args, $nextRun) {
            $schedule = Schedule::create([
                'server_id' => $server->id,
                'name' => $name,
                'cron_minute' => $cron['minute'],
                'cron_hour' => $cron['hour'],
                'cron_day_of_month' => $cron['day_of_month'],
                'cron_month' => $cron['month'],
                'cron_day_of_week' => $cron['day_of_week'],
                'is_active' => (bool) ($args['is_active'] ?? true),
                'only_when_online' => (bool) ($args['only_when_online'] ?? false),
                'next_run_at' => $nextRun,
            ]);

            foreach ($clean as $index => $task) {
                $schedule->tasks()->create($task + [
                    'sequence_id' => $index + 1,
                    'continue_on_failure' => false,
                    'is_queued' => false,
                ]);
            }

            return $schedule;
        });

        Activity::event('server:schedule.create')->subject($schedule)->property('name', $schedule->name)->log();

        return $this->ok(
            sprintf('Created schedule "%s" with %d task%s.', $schedule->name, count($clean), count($clean) === 1 ? '' : 's'),
            ['id' => $schedule->id, 'next_run_at' => optional($schedule->next_run_at)->toIso8601String()]
        );
    }

    private function deleteSchedule(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_SCHEDULE_DELETE]);

        $schedule = $server->schedules()->whereKey((int) ($args['id'] ?? 0))->first();
        if (!$schedule instanceof Schedule) {
            return $this->fail('No schedule with that id belongs to this server.');
        }

        $name = $schedule->name;
        $schedule->delete();
        Activity::event('server:schedule.delete')->subject($schedule)->property('name', $name)->log();

        return $this->ok(sprintf('Deleted schedule "%s".', $name), ['id' => (int) ($args['id'] ?? 0)]);
    }

    private function vpsHost(Server $server, User $user): array
    {
        if (!$user->root_admin) {
            return $this->fail('Only panel administrators can manage real virtual machines.');
        }

        $capabilities = $this->realVps->capabilities();

        return $this->ok('Retrieved real VPS host capabilities.', [
            'helper_installed' => $this->realVps->available(),
            'capabilities' => $capabilities,
            'instances' => $this->realVps->instances(),
        ]);
    }

    private function vpsCreate(Server $server, User $user, array $args): array
    {
        if (!$user->root_admin) {
            return $this->fail('Only panel administrators can create real virtual machines.');
        }

        $result = $this->realVps->create($args);

        return $this->ok('VPS provisioning queued.', [
            'operation' => $result['operation'],
            'uuid' => $result['uuid'],
            'next' => 'Call vps_operation with this operation id to follow progress. The first boot can take a while on noKVM nodes.',
        ]);
    }

    private function vpsControl(Server $server, User $user, array $args): array
    {
        if (!$user->root_admin) {
            return $this->fail('Only panel administrators can control real virtual machines.');
        }

        $uuid = (string) ($args['uuid'] ?? '');
        $action = (string) ($args['action'] ?? '');
        $operation = $this->realVps->action($uuid, $action);

        return $this->ok(sprintf('Queued %s for VPS %s.', $action, $uuid), [
            'operation' => $operation,
        ]);
    }

    private function vpsOperation(Server $server, User $user, array $args): array
    {
        if (!$user->root_admin) {
            return $this->fail('Only panel administrators can read VPS operations.');
        }

        return $this->ok('Retrieved VPS operation.', $this->realVps->status((string) ($args['id'] ?? '')));
    }

    private function vpsPullImage(Server $server, User $user, array $args): array
    {
        if (!$user->root_admin) {
            return $this->fail('Only panel administrators can download VPS images.');
        }

        $operation = $this->realVps->pullImage(
            (string) ($args['image'] ?? ''),
            (string) ($args['image_url'] ?? ''),
        );

        return $this->ok('Image download queued.', ['operation' => $operation]);
    }

    private function vpsStatus(Server $server, User $user): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_VPS_READ]);

        $status = $this->vps->status($server);
        if (!$status['is_vps']) {
            return $this->fail('This server is not a Linux VPS. It needs the Linux VPS (sshx + tmate) egg.');
        }

        return $this->ok('Retrieved VPS tunnel status.', $status);
    }

    private function vpsTunnel(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_VPS_TUNNEL]);

        $provider = (string) ($args['provider'] ?? '');
        $action = (string) ($args['action'] ?? 'start');
        if (!in_array($provider, VpsAccessService::PROVIDERS, true)) {
            return $this->fail('The provider must be sshx or tmate.');
        }
        if (!in_array($action, ['start', 'stop'], true)) {
            return $this->fail('The action must be start or stop.');
        }

        $status = $action === 'start'
            ? $this->vps->start($server, $provider)
            : $this->vps->stop($server, $provider);

        if ($action === 'start') {
            // The container needs a few seconds to download/connect. Poll until
            // the link appears so the model can hand it straight to the user.
            $deadline = microtime(true) + 70;
            do {
                usleep(1500000);
                $status = $this->vps->status($server);
                $tunnel = $status['providers'][$provider] ?? null;
                if (is_array($tunnel) && in_array($tunnel['status'], ['running', 'failed'], true)) {
                    break;
                }
            } while (microtime(true) < $deadline);
        }

        $tunnel = $status['providers'][$provider] ?? null;
        if (!is_array($tunnel)) {
            return $this->fail('The VPS did not report a tunnel status.');
        }

        if ($action === 'start' && $tunnel['status'] === 'failed') {
            return $this->fail('The tunnel failed: ' . ($tunnel['message'] ?: 'unknown error'));
        }

        $summary = $action === 'start'
            ? sprintf('%s is %s%s.', $provider, $tunnel['status'], $tunnel['url'] ? ' at ' . $tunnel['url'] : '')
            : sprintf('%s tunnel stopped.', $provider);

        return $this->ok($summary, ['provider' => $provider, 'tunnel' => $tunnel]);
    }

    private function vpsExec(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_VPS_EXEC]);
        $this->requireFeature('allow_command', 'Shell commands');

        $command = $args['command'] ?? null;
        if (!is_string($command) || trim($command) === '') {
            return $this->fail('The "command" argument is required.');
        }

        $id = $this->vps->exec($server, $command);
        $deadline = microtime(true) + 90;
        $result = ['done' => false, 'code' => null, 'output' => '', 'error' => ''];

        do {
            usleep(1200000);
            $result = $this->vps->execStatus($server, $id);
        } while (!$result['done'] && microtime(true) < $deadline);

        $output = (string) ($result['output'] ?? '');
        $error = (string) ($result['error'] ?? '');
        $limit = max(1000, (int) config('ai.max_tool_result_bytes', 80000));
        $truncated = false;
        if (strlen($output) > $limit) {
            $output = substr($output, -$limit);
            $truncated = true;
        }

        $data = [
            'id' => $id,
            'done' => (bool) $result['done'],
            'code' => $result['code'],
            'output' => $output,
            'error' => $error,
            'truncated' => $truncated,
        ];

        if (!$result['done']) {
            return $this->ok('The command is still running; ask again or check the VPS Access page for the final output.', $data);
        }

        return $this->ok(
            sprintf('Command finished with exit code %s.', $result['code'] ?? '?'),
            $data
        );
    }

    private function routingStatus(Server $server, User $user): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_ROUTING_READ]);

        return $this->ok('Retrieved routing status.', $this->routing->status($server));
    }

    private function routingStart(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_ROUTING_START]);

        $provider = (string) ($args['provider'] ?? '');
        if (!in_array($provider, ServerRoutingService::PROVIDERS, true)) {
            return $this->fail('The provider must be pinggy, bore or minekube.');
        }

        $status = $this->routing->start($server, $provider);

        return $this->ok(
            sprintf('Routing provider %s is %s%s.', $provider, $status['status'] ?? 'unknown', !empty($status['address']) ? ' at ' . $status['address'] : ''),
            $status
        );
    }

    private function routingStop(Server $server, User $user): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_ROUTING_STOP]);

        return $this->ok('Stopped the public route.', $this->routing->stop($server));
    }

    private function setBackground(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_SETTINGS_RENAME]);

        $url = (string) ($args['url'] ?? '');
        $path = $this->backgrounds->setUrl($server, $url);

        return $this->ok('Set the dashboard background.', ['background' => $this->backgrounds->url($path)]);
    }

    private function clearBackground(Server $server, User $user): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_SETTINGS_RENAME]);

        $this->backgrounds->clear($server);

        return $this->ok('Removed the dashboard background.', ['background' => null]);
    }

    private function minecraftProperties(Server $server, User $user): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_MINECRAFT_READ]);

        if (!$this->minecraft->isMinecraft($server)) {
            return $this->fail('This server is not a Minecraft server.');
        }

        return $this->ok('Read server.properties.', ['properties' => $this->minecraft->properties($server)]);
    }

    private function updateMinecraftProperties(Server $server, User $user, array $args): array
    {
        $this->requirePermission($user, $server, [Permission::ACTION_MINECRAFT_CONFIG]);

        if (!$this->minecraft->isMinecraft($server)) {
            return $this->fail('This server is not a Minecraft server.');
        }

        $values = $args['properties'] ?? null;
        if (!is_array($values) || $values === []) {
            return $this->fail('The "properties" argument must be a non-empty object of key/value pairs.');
        }

        if (count($values) > 50) {
            return $this->fail('Update at most 50 properties at once.');
        }

        $clean = [];
        foreach ($values as $key => $value) {
            if (!is_string($key) || !is_scalar($value)) {
                return $this->fail('Every property must have a string key and a scalar value.');
            }
            $clean[$key] = (string) $value;
        }

        $properties = $this->minecraft->updateProperties($server, $clean);

        return $this->ok('Updated server.properties. Restart the server to apply most changes.', ['properties' => $properties]);
    }

    private function findBackup(Server $server, array $args): Backup
    {
        $uuid = trim((string) ($args['uuid'] ?? ''));
        $backup = $server->backups()->where('uuid', $uuid)->first();
        if (!$backup) {
            throw new \InvalidArgumentException('No backup with that UUID exists for this server.');
        }

        return $backup;
    }

    private function findDatabase(Server $server, array $args): Database
    {
        $database = $server->databases()->whereKey((int) ($args['id'] ?? 0))->first();
        if (!$database) {
            throw new \InvalidArgumentException('No database with that id belongs to this server.');
        }

        return $database;
    }

    private function findAllocation(Server $server, array $args): Allocation
    {
        $allocation = $server->allocations()->whereKey((int) ($args['id'] ?? 0))->first();
        if (!$allocation) {
            throw new \InvalidArgumentException('No allocation with that id belongs to this server.');
        }

        return $allocation;
    }

    private function databasePassword(Database $database): string
    {
        try {
            return (string) decrypt($database->password);
        } catch (Throwable) {
            return '';
        }
    }

    private function httpUrl(mixed $value): string
    {
        $url = trim((string) $value);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException('The "url" argument must be a valid HTTP or HTTPS URL.');
        }

        return $url;
    }

    private function downloadLimit(): int
    {
        return max(1048576, (int) config('ai.max_download_bytes', 67108864));
    }

    /**
     * @return string[]
     */
    private function minecraftLoaders(Server $server): array
    {
        $text = strtolower(($server->egg?->name ?? '') . ' ' . ($server->nest?->name ?? ''));

        return match (true) {
            str_contains($text, 'purpur') => ['purpur', 'paper', 'spigot', 'bukkit'],
            str_contains($text, 'paper') => ['paper', 'spigot', 'bukkit'],
            str_contains($text, 'folia') => ['folia', 'paper', 'spigot', 'bukkit'],
            str_contains($text, 'velocity') => ['velocity'],
            str_contains($text, 'waterfall') => ['waterfall', 'bungeecord'],
            str_contains($text, 'bungee') => ['bungeecord'],
            str_contains($text, 'spigot') => ['spigot', 'bukkit'],
            default => ['paper', 'spigot', 'bukkit'],
        };
    }

    private function detectMinecraftVersion(Server $server): string
    {
        foreach (['MINECRAFT_VERSION', 'MC_VERSION', 'SERVER_VERSION', 'VERSION'] as $env) {
            $variable = $server->variables->firstWhere('env_variable', $env);
            $value = trim((string) ($variable->server_value ?? ''));
            if ($value !== '' && preg_match('/^\d+(\.\d+){0,3}$/', $value)) {
                return $value;
            }
        }

        return '';
    }

    private function resolveModrinthVersion(string $project, array $loaders, string $gameVersion): ?array
    {
        $url = 'https://api.modrinth.com/v2/project/' . rawurlencode($project) . '/version';

        $attempts = [];
        if ($gameVersion !== '') {
            $attempts[] = ['loaders' => json_encode($loaders), 'game_versions' => json_encode([$gameVersion])];
        }
        $attempts[] = ['loaders' => json_encode($loaders)];
        $attempts[] = [];

        foreach ($attempts as $query) {
            $response = Http::timeout(25)
                ->withUserAgent('Venom-Panel-AI/1.0')
                ->get($url, $query);

            if (!$response->successful()) {
                continue;
            }

            $versions = $response->json();
            if (is_array($versions) && !empty($versions) && is_array($versions[0] ?? null)) {
                return $versions[0];
            }
        }

        return null;
    }

    private function requirePermission(User $user, Server $server, array $permissions): void
    {
        foreach ($permissions as $permission) {
            if ($user->can($permission, $server)) {
                return;
            }
        }

        throw new \RuntimeException('You do not have permission to perform this action on this server.');
    }

    private function requireFeature(string $feature, string $label): void
    {
        if (!$this->settings->allows($feature)) {
            throw new \RuntimeException($label . ' are disabled for the AI assistant by the administrator.');
        }
    }

    private function path(mixed $value, string $field): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException("The \"{$field}\" argument is required.");
        }

        $value = str_replace('\\', '/', trim($value));
        if (str_contains($value, "\0") || preg_match('#(^|/)\.\.(/|$)#', $value)) {
            throw new \InvalidArgumentException("The \"{$field}\" argument contains an invalid path.");
        }

        return $value;
    }

    private function simpleName(mixed $value, string $field): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException("The \"{$field}\" argument is required.");
        }

        $value = trim($value);
        if (
            strlen($value) > 191
            || str_contains($value, '/')
            || str_contains($value, '\\')
            || str_contains($value, "\0")
            || $value === '.'
            || $value === '..'
        ) {
            throw new \InvalidArgumentException("The \"{$field}\" argument must be a simple file/folder name.");
        }

        return $value;
    }

    private function ok(string $summary, mixed $data = null): array
    {
        return ['ok' => true, 'summary' => $summary, 'data' => $data];
    }

    private function fail(string $summary): array
    {
        return ['ok' => false, 'summary' => $summary];
    }

    private function error(Throwable $exception): array
    {
        if ($exception instanceof \InvalidArgumentException) {
            return $this->fail($exception->getMessage());
        }

        if ($exception instanceof FileSizeTooLargeException) {
            return $this->fail('The file is too large to handle through the AI assistant.');
        }

        if ($exception instanceof DaemonConnectionException) {
            return $this->fail('The server daemon (Wings) is unreachable or returned an error. Check that the node is online and the server is installed.');
        }

        report($exception);

        return $this->fail('The action failed: ' . Str::limit($exception->getMessage(), 300));
    }

    private function tool(string $name, string $description, array $properties = [], array $required = []): array
    {
        $parameters = [
            'type' => 'object',
            'properties' => (object) $properties,
        ];

        if (!empty($required)) {
            $parameters['required'] = $required;
        }

        return [
            'type' => 'function',
            'function' => [
                'name' => $name,
                'description' => $description,
                'parameters' => $parameters,
            ],
        ];
    }
}
