<?php

namespace Pterodactyl\Models;

class VpsOsImage extends Model
{
    public const RESOURCE_NAME = 'vps_os_image';

    protected $table = 'vps_os_images';

    protected $fillable = [
        'key', 'name', 'os_type', 'image_key', 'image_url', 'min_memory_mb', 'min_disk_gb', 'icon', 'description', 'visible', 'sort_order',
    ];

    protected $casts = [
        'min_memory_mb' => 'integer',
        'min_disk_gb' => 'integer',
        'visible' => 'boolean',
        'sort_order' => 'integer',
    ];
}
