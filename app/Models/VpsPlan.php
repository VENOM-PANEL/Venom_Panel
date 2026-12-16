<?php

namespace Pterodactyl\Models;

class VpsPlan extends Model
{
    public const RESOURCE_NAME = 'vps_plan';

    protected $table = 'vps_plans';

    protected $fillable = [
        'key', 'node_id', 'name', 'memory_mb', 'vcpu', 'disk_gb', 'price_cents', 'currency', 'description', 'visible', 'sort_order',
    ];

    protected $casts = [
        'node_id' => 'integer',
        'memory_mb' => 'integer',
        'vcpu' => 'integer',
        'disk_gb' => 'integer',
        'price_cents' => 'integer',
        'visible' => 'boolean',
        'sort_order' => 'integer',
    ];
}
