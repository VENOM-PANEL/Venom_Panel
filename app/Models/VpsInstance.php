<?php

namespace Pterodactyl\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ownership record for a real QEMU virtual machine created from the client area.
 *
 * The VM itself lives in the root-owned Venom VPS helper; this table only maps
 * the helper UUID to the panel user so each user sees and controls their own VMs.
 *
 * @property int $id
 * @property string $uuid
 * @property int $user_id
 * @property string $name
 * @property string $hostname
 * @property string $os
 * @property string $image
 * @property int $memory_mb
 * @property int $vcpu
 * @property int $disk_gb
 * @property string|null $operation
 * @property string|null $action
 */
class VpsInstance extends Model
{
    public const RESOURCE_NAME = 'vps_instance';

    protected $table = 'vps_instances';

    protected $fillable = [
        'uuid',
        'user_id',
        'node_id',
        'name',
        'hostname',
        'ssh_username',
        'os',
        'image',
        'background',
        'memory_mb',
        'vcpu',
        'disk_gb',
        'operation',
        'action',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'node_id' => 'integer',
        'memory_mb' => 'integer',
        'vcpu' => 'integer',
        'disk_gb' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }
}
