<?php

namespace Pterodactyl\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $server_id
 * @property string $provider
 * @property string|null $target_host
 * @property int|null $target_port
 * @property string $status
 * @property string|null $address
 * @property string|null $logs
 * @property \Carbon\Carbon|null $started_at
 * @property \Carbon\Carbon|null $stopped_at
 */
class ServerRoute extends Model
{
    public const RESOURCE_NAME = 'server_route';

    protected $table = 'server_routes';

    protected $fillable = [
        'server_id',
        'provider',
        'target_host',
        'target_port',
        'status',
        'address',
        'logs',
        'started_at',
        'stopped_at',
    ];

    protected $casts = [
        'server_id' => 'integer',
        'target_port' => 'integer',
        'started_at' => 'datetime',
        'stopped_at' => 'datetime',
    ];

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}
