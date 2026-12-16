<?php

namespace Pterodactyl\Http\Controllers\Admin;

use Illuminate\Support\Str;
use Illuminate\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Pterodactyl\Models\VpsPlan;
use Pterodactyl\Models\VpsOsImage;
use Pterodactyl\Models\Node;
use Pterodactyl\Services\Vps\RealVpsService;
use Pterodactyl\Services\Vps\VpsCatalogService;
use Pterodactyl\Contracts\Repository\SettingsRepositoryInterface;
use Pterodactyl\Http\Controllers\Controller;

/**
 * Admin management of the client VPS catalogue.
 *
 * Plans and operating-system images are stored in the database so an
 * administrator can add, edit, hide or remove them without touching code.
 * OS icons can be uploaded here and are served from /vps-icons.
 */
class VpsCatalogController extends Controller
{
    public function __construct(
        private VpsCatalogService $catalog,
        private RealVpsService $vps,
        private SettingsRepositoryInterface $settings,
    )
    {
    }

    public function index(): View
    {
        $this->catalog->ensureDefaults();

        return view('admin.vps.catalog', [
            'capabilities' => $this->vps->capabilities(),
            'plans' => $this->catalog->plans(),
            'images' => $this->catalog->images(),
            'nodes' => $this->nodes(),
            'deploy_enabled' => $this->deployEnabled(),
        ]);
    }

    public function data(): JsonResponse
    {
        return new JsonResponse([
            'plans' => $this->catalog->plans(),
            'images' => $this->catalog->images(),
            'nodes' => $this->nodes(),
            'capabilities' => $this->vps->capabilities(),
            'deploy_enabled' => $this->deployEnabled(),
        ]);
    }

    /** @return array<int, array{id: int, name: string, location: string}> */
    private function nodes(): array
    {
        return Node::query()->with('location')->orderBy('id')->get()->map(fn (Node $node) => [
            'id' => $node->id,
            'name' => $node->name,
            'location' => $node->location?->short ?: 'node',
        ])->all();
    }

    public function savePlan(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => 'nullable|integer|exists:vps_plans,id',
            'key' => 'required|string|max:64|regex:/^[a-z0-9][a-z0-9._-]{0,63}$/',
            'node_id' => 'nullable|integer|exists:nodes,id',
            'name' => 'required|string|max:64',
            'memory_mb' => 'required|integer|min:256|max:1048576',
            'vcpu' => 'required|integer|min:1|max:128',
            'disk_gb' => 'required|integer|min:5|max:4096',
            'price' => 'nullable|numeric|min:0|max:100000',
            'currency' => 'nullable|string|max:8',
            'description' => 'nullable|string|max:191',
            'visible' => 'sometimes|boolean',
            'sort_order' => 'nullable|integer|min:0|max:100000',
        ]);

        $id = $data['id'] ?? null;
        $duplicate = VpsPlan::query()->where('key', $data['key'])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists();
        if ($duplicate) {
            return new JsonResponse(['error' => 'Another plan already uses that key.'], 422);
        }

        $payload = [
            'key' => $data['key'],
            'node_id' => isset($data['node_id']) && $data['node_id'] !== '' ? (int) $data['node_id'] : null,
            'name' => $data['name'],
            'memory_mb' => (int) $data['memory_mb'],
            'vcpu' => (int) $data['vcpu'],
            'disk_gb' => (int) $data['disk_gb'],
            'price_cents' => isset($data['price']) && $data['price'] !== null ? (int) round(((float) $data['price']) * 100) : null,
            'currency' => strtoupper($data['currency'] ?? 'USD') ?: 'USD',
            'description' => $data['description'] ?? null,
            'visible' => (bool) ($data['visible'] ?? true),
            'sort_order' => (int) ($data['sort_order'] ?? $data['memory_mb']),
        ];

        $plan = $id ? VpsPlan::query()->findOrFail($id) : new VpsPlan();
        $plan->fill($payload)->save();

        return new JsonResponse(['ok' => true, 'plan' => $plan->fresh()]);
    }

    public function deletePlan(int $id): JsonResponse
    {
        $plan = VpsPlan::query()->findOrFail($id);
        $plan->delete();

        return new JsonResponse(['ok' => true]);
    }

    public function saveImage(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => 'nullable|integer|exists:vps_os_images,id',
            'key' => 'required|string|max:64|regex:/^[a-z0-9][a-z0-9._-]{0,63}$/',
            'name' => 'required|string|max:64',
            'os_type' => 'required|in:linux,windows',
            'image' => 'required|string|max:64|regex:/^[a-z0-9][a-z0-9._-]{0,63}$/',
            'image_url' => 'nullable|string|max:2048',
            'min_memory_mb' => 'required|integer|min:256|max:1048576',
            'min_disk_gb' => 'required|integer|min:5|max:4096',
            'icon' => 'nullable|string|max:2048',
            'description' => 'nullable|string|max:191',
            'visible' => 'sometimes|boolean',
            'sort_order' => 'nullable|integer|min:0|max:100000',
            'icon_file' => 'nullable|file|max:1024|mimes:png,jpg,jpeg,svg,webp,gif',
        ]);

        $id = $data['id'] ?? null;
        $duplicate = VpsOsImage::query()->where('key', $data['key'])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists();
        if ($duplicate) {
            return new JsonResponse(['error' => 'Another operating system already uses that key.'], 422);
        }

        $imageUrl = trim((string) ($data['image_url'] ?? ''));
        if ($imageUrl !== '' && !preg_match('#^https://#i', $imageUrl)) {
            return new JsonResponse(['error' => 'The cloud image URL must start with https://.'], 422);
        }
        if ($data['os_type'] === 'windows' && $imageUrl === '' && $data['image'] === 'windows-11') {
            $imageUrl = RealVpsService::WINDOWS_IMAGE_URL;
        }

        $icon = trim((string) ($data['icon'] ?? ''));
        if ($request->hasFile('icon_file')) {
            $file = $request->file('icon_file');
            $extension = strtolower($file->getClientOriginalExtension() ?: 'png');
            if (!in_array($extension, ['png', 'jpg', 'jpeg', 'svg', 'webp', 'gif'], true)) {
                return new JsonResponse(['error' => 'Upload a PNG, JPG, SVG, WEBP or GIF icon.'], 422);
            }
            $directory = public_path('vps-icons');
            if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
                return new JsonResponse(['error' => 'Could not create the icon directory.'], 500);
            }
            $filename = 'os-' . Str::slug($data['key']) . '-' . Str::lower(Str::random(8)) . '.' . $extension;
            $file->move($directory, $filename);
            @chmod($directory . '/' . $filename, 0644);
            $icon = '/vps-icons/' . $filename;
        }

        $payload = [
            'key' => $data['key'],
            'name' => $data['name'],
            'os_type' => $data['os_type'],
            'image_key' => $data['image'],
            'image_url' => $imageUrl !== '' ? $imageUrl : null,
            'min_memory_mb' => (int) $data['min_memory_mb'],
            'min_disk_gb' => (int) $data['min_disk_gb'],
            'icon' => $icon !== '' ? $icon : null,
            'description' => $data['description'] ?? null,
            'visible' => (bool) ($data['visible'] ?? true),
            'sort_order' => (int) ($data['sort_order'] ?? 0),
        ];

        $image = $id ? VpsOsImage::query()->findOrFail($id) : new VpsOsImage();
        $previousIcon = $image->icon;
        $image->fill($payload)->save();

        if ($previousIcon && $previousIcon !== $image->icon && str_starts_with($previousIcon, '/vps-icons/')) {
            $oldPath = public_path(ltrim($previousIcon, '/'));
            if (is_file($oldPath)) {
                @unlink($oldPath);
            }
        }

        return new JsonResponse(['ok' => true, 'image' => $image->fresh()]);
    }

    public function deleteImage(int $id): JsonResponse
    {
        $image = VpsOsImage::query()->findOrFail($id);
        if ($image->icon && str_starts_with($image->icon, '/vps-icons/')) {
            $path = public_path(ltrim($image->icon, '/'));
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $image->delete();

        return new JsonResponse(['ok' => true]);
    }

    private function deployEnabled(): bool
    {
        return filter_var($this->settings->get('settings::vps_deploy_enabled', '1'), FILTER_VALIDATE_BOOLEAN);
    }

    public function toggleDeploy(Request $request): JsonResponse
    {
        $enabled = $request->boolean('enabled');
        $this->settings->set('settings::vps_deploy_enabled', $enabled ? '1' : '0');

        return new JsonResponse(['ok' => true, 'deploy_enabled' => $enabled]);
    }
}
