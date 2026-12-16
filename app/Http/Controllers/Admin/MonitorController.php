<?php

namespace Pterodactyl\Http\Controllers\Admin;

use Illuminate\View\View;
use Illuminate\Http\JsonResponse;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Services\Nodes\NodeMetricsService;

class MonitorController extends Controller
{
    public function __construct(private NodeMetricsService $metrics)
    {
    }

    public function index(): View
    {
        return view('admin.monitor.index', [
            'overview' => $this->metrics->overview(),
        ]);
    }

    public function data(): JsonResponse
    {
        return new JsonResponse($this->metrics->data());
    }
}
