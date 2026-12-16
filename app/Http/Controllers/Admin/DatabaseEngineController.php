<?php

namespace Pterodactyl\Http\Controllers\Admin;

use Illuminate\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Services\Databases\DatabaseEngineService;

class DatabaseEngineController extends Controller
{
    public function __construct(private DatabaseEngineService $engines)
    {
    }

    public function index(): View
    {
        return view('admin.database-engines.index', [
            'status' => $this->engines->status(),
            'hosts' => $this->engines->hosts(),
        ]);
    }

    public function data(): JsonResponse
    {
        return new JsonResponse([
            'status' => $this->engines->status(),
            'hosts' => $this->engines->hosts(),
        ]);
    }

    public function install(Request $request): JsonResponse
    {
        $data = $request->validate([
            'engine' => 'required|string|in:mariadb,postgresql,redis',
        ]);

        try {
            return new JsonResponse($this->engines->queueInstall((string) $data['engine']), 202);
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        }
    }

    public function request(string $id): JsonResponse
    {
        try {
            return new JsonResponse($this->engines->requestStatus($id));
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        }
    }
}
