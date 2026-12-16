<?php

namespace Pterodactyl\Http\Controllers\Api\Client;

use Illuminate\Http\JsonResponse;
use Pterodactyl\Services\Vps\VpsFileService;
use Pterodactyl\Http\Requests\Api\Client\ClientApiRequest;

/**
 * SFTP-backed file manager for Linux VPS instances.
 */
class VpsFileController extends ClientApiController
{
    public function __construct(private VpsFileService $files)
    {
        parent::__construct();
    }

    public function index(ClientApiRequest $request, string $uuid): JsonResponse
    {
        return $this->respond(function () use ($request, $uuid) {
            return $this->files->listing($request->user(), $uuid, (string) $request->query('path', '/'));
        });
    }

    public function upload(ClientApiRequest $request, string $uuid): JsonResponse
    {
        $data = $request->validate([
            'file' => 'required|file|max:1048576',
            'path' => 'nullable|string|max:1024',
        ]);

        return $this->respond(function () use ($request, $uuid, $data) {
            $file = $request->file('file');

            if ($file->getSize() > VpsFileService::MAX_UPLOAD_BYTES) {
                throw new \InvalidArgumentException('That file is larger than the 1 GB upload limit.');
            }

            return $this->files->upload(
                $request->user(),
                $uuid,
                (string) ($data['path'] ?? '/home/venom'),
                (string) $file->getRealPath(),
                $file->getClientOriginalName()
            );
        });
    }

    public function mkdir(ClientApiRequest $request, string $uuid): JsonResponse
    {
        $data = $request->validate([
            'path' => 'nullable|string|max:1024',
            'name' => 'required|string|max:255',
        ]);

        return $this->respond(function () use ($request, $uuid, $data) {
            return $this->files->makeDirectory(
                $request->user(),
                $uuid,
                (string) ($data['path'] ?? '/home/venom'),
                $data['name']
            );
        });
    }

    public function rename(ClientApiRequest $request, string $uuid): JsonResponse
    {
        $data = $request->validate([
            'path' => 'required|string|max:1024',
            'name' => 'required|string|max:255',
        ]);

        return $this->respond(function () use ($request, $uuid, $data) {
            return $this->files->rename($request->user(), $uuid, $data['path'], $data['name']);
        });
    }

    public function destroy(ClientApiRequest $request, string $uuid)
    {
        $data = $request->validate(['path' => 'required|string|max:1024']);

        return $this->respond(function () use ($request, $uuid, $data) {
            return $this->files->delete($request->user(), $uuid, $data['path']);
        });
    }

    public function download(ClientApiRequest $request, string $uuid)
    {
        try {
            $file = $this->files->download($request->user(), $uuid, (string) $request->query('path', ''));
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        } catch (\Throwable $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 502);
        }

        return response()->download($file['path'], $file['name'])->deleteFileAfterSend(true);
    }

    private function respond(callable $callback): JsonResponse
    {
        try {
            return new JsonResponse($callback());
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        } catch (\Throwable $exception) {
            report($exception);

            return new JsonResponse(['error' => $exception->getMessage()], 502);
        }
    }
}
