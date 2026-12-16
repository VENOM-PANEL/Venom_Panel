<?php

namespace Pterodactyl\Services\Vps;

use Pterodactyl\Models\VpsPlan;
use Pterodactyl\Models\VpsOsImage;

class VpsCatalogService
{
    public function ensureDefaults(): void
    {
        if (VpsPlan::query()->count() === 0) {
            foreach (UserVpsService::PLANS as $key => $plan) {
                VpsPlan::query()->create([
                    'key' => $key,
                    'name' => $plan['label'],
                    'memory_mb' => $plan['memory_mb'],
                    'vcpu' => $plan['vcpu'],
                    'disk_gb' => $plan['disk_gb'],
                    'description' => $plan['description'],
                    'visible' => true,
                    'sort_order' => $plan['memory_mb'],
                ]);
            }
        }

        $icons = [
            'debian-12' => 'https://cdn.jsdelivr.net/gh/devicons/devicon/icons/debian/debian-original.svg',
            'debian-11' => 'https://cdn.jsdelivr.net/gh/devicons/devicon/icons/debian/debian-original.svg',
            'ubuntu-24.04' => 'https://assets.ubuntu.com/v1/29985a98-ubuntu-logo32.png',
            'ubuntu-22.04' => 'https://assets.ubuntu.com/v1/29985a98-ubuntu-logo32.png',
            'ubuntu-20.04' => 'https://assets.ubuntu.com/v1/29985a98-ubuntu-logo32.png',
            'centos-stream-9' => 'https://cdn.jsdelivr.net/gh/devicons/devicon/icons/centos/centos-original.svg',
            'fedora-43' => 'https://cdn.jsdelivr.net/gh/devicons/devicon/icons/fedora/fedora-original.svg',
            'arch-linux' => 'https://cdn.jsdelivr.net/gh/devicons/devicon/icons/archlinux/archlinux-original.svg',
            'windows-11' => 'https://upload.wikimedia.org/wikipedia/commons/8/87/Windows_logo_-_2021.svg',
        ];
        $sort = 0;
        foreach (UserVpsService::IMAGES as $key => $image) {
            $sort += 10;
            VpsOsImage::query()->firstOrCreate(['key' => $key], [
                'name' => $image['label'],
                'os_type' => $image['os'],
                'image_key' => $key,
                'image_url' => $key === 'windows-11' ? RealVpsService::WINDOWS_IMAGE_URL : null,
                'min_memory_mb' => $image['min_memory_mb'],
                'min_disk_gb' => $image['min_disk_gb'],
                'icon' => $icons[$key] ?? null,
                'description' => $image['description'],
                'visible' => true,
                'sort_order' => $sort,
            ]);
        }
    }

    /** @return array<int, array> */
    public function plans(bool $onlyVisible = false): array
    {
        $this->ensureDefaults();
        $query = VpsPlan::query()->orderBy('sort_order')->orderBy('memory_mb');
        if ($onlyVisible) $query->where('visible', true);
        $nodes = \Pterodactyl\Models\Node::query()->with('location')->get()->keyBy('id');
        return $query->get()->map(function (VpsPlan $p) use ($nodes) {
            $node = $p->node_id ? $nodes->get($p->node_id) : null;
            return [
                'id' => $p->id,
                'key' => $p->key,
                'node_id' => $p->node_id,
                'node' => $node ? $node->name . ' · ' . ($node->location?->short ?: 'node') : null,
                'label' => $p->name,
                'memory_mb' => $p->memory_mb,
                'vcpu' => $p->vcpu,
                'disk_gb' => $p->disk_gb,
                'description' => $p->description ?? '',
                'price_cents' => $p->price_cents,
                'currency' => $p->currency,
                'visible' => (bool) $p->visible,
                'sort_order' => $p->sort_order,
            ];
        })->all();
    }

    /** @return array<int, array> */
    public function images(bool $onlyVisible = false): array
    {
        $this->ensureDefaults();
        $query = VpsOsImage::query()->orderBy('sort_order')->orderBy('id');
        if ($onlyVisible) $query->where('visible', true);
        return $query->get()->map(fn (VpsOsImage $i) => [
            'id' => $i->id,
            'key' => $i->key,
            'label' => $i->name,
            'os' => $i->os_type,
            'image' => $i->image_key,
            'image_url' => $i->image_url,
            'min_memory_mb' => $i->min_memory_mb,
            'min_disk_gb' => $i->min_disk_gb,
            'icon' => $i->icon,
            'description' => $i->description ?? '',
            'visible' => (bool) $i->visible,
            'sort_order' => $i->sort_order,
        ])->all();
    }
}
