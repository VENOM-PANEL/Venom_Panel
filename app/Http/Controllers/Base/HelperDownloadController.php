<?php

namespace Pterodactyl\Http\Controllers\Base;

use Pterodactyl\Http\Controllers\Controller;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serves the standalone node helper files so agent.py can install the full
 * Venom stack on a fresh machine without needing a copy of the panel source.
 *
 * These files contain no secrets. They are versioned with the panel and can be
 * fetched from any host that can reach the panel.
 */
class HelperDownloadController extends Controller
{
    public const FILES = [
        'venom-vpsd.py' => ['scripts/venom-vpsd.py', 'text/x-python'],
        'venom-vpsd.service' => ['scripts/venom-vpsd.service', 'text/plain'],
        'venom-vnc.service' => ['scripts/venom-vnc.service', 'text/plain'],
        'agent.py' => ['agent.py', 'text/x-python'],
        'agent-update.sh' => ['scripts/agent-update.sh', 'text/x-shellscript'],
        'agent-diag.sh' => ['scripts/agent-diag.sh', 'text/x-shellscript'],
        'agent-fix-nginx.sh' => ['scripts/agent-fix-nginx.sh', 'text/x-shellscript'],
        'agent-fix-port.sh' => ['scripts/agent-fix-port.sh', 'text/x-shellscript'],
        'agent-fix-port.sh' => ['scripts/agent-fix-port.sh', 'text/x-shellscript'],
    ];

    /** Short alias for the agent download, handy on minimal terminals. */
    public function agent(): BinaryFileResponse
    {
        return $this->__invoke('agent.py');
    }

    /** Short alias for the one-word agent updater script. */
    public function updater(): BinaryFileResponse
    {
        return $this->__invoke('agent-update.sh');
    }

    public function diag(): BinaryFileResponse
    {
        return $this->__invoke('agent-diag.sh');
    }

    public function fixNginx(): BinaryFileResponse
    {
        return $this->__invoke('agent-fix-nginx.sh');
    }

    public function fixPort(): BinaryFileResponse
    {
        return $this->__invoke('agent-fix-port.sh');
    }

    public function __invoke(string $file): BinaryFileResponse
    {
        if (!isset(self::FILES[$file])) {
            abort(404);
        }

        [$relative, $mime] = self::FILES[$file];
        $path = base_path($relative);
        if (!is_file($path)) {
            abort(404, 'That helper file is not available on this panel.');
        }

        return response()->file($path, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'attachment; filename="' . $file . '"',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }
}
