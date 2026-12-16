@extends('layouts.admin')

@section('title')
    {{ $row->name ?? 'Virtual Machine' }}
@endsection

@section('content-header')
    <h1>{{ $row->name ?? 'Virtual Machine' }}<small>{{ $uuid }}</small></h1>
    <ol class="breadcrumb">
        <li><a href="{{ route('admin.index') }}">Admin</a></li>
        <li><a href="{{ route('admin.vps') }}">Virtual Machines</a></li>
        <li class="active">{{ $row->name ?? 'VPS' }}</li>
    </ol>
@endsection

@section('content')
    @php
        $live = $instance;
        $state = $live['state'] ?? ($row->action === 'destroy' ? 'destroying' : 'provisioning');
        $running = $state === 'running';
        $os = $live['os'] ?? ($row->os ?? 'linux');
        $memory = $live['memory_mb'] ?? ($row->memory_mb ?? null);
        $vcpu = $live['vcpu'] ?? ($row->vcpu ?? null);
        $disk = $live['disk_gb'] ?? ($row->disk_gb ?? null);
        $hostname = $live['hostname'] ?? ($row->hostname ?? null);
        $name = $row->name ?? ($live['name'] ?? 'VPS');
        $helperReady = (bool) ($capabilities['available'] ?? false);
    @endphp

    <style>
        .vd-grid { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); gap: 16px; }
        @media (max-width: 1100px) { .vd-grid { grid-template-columns: 1fr; } }
        .vd-panel { border: 1px solid rgba(255,255,255,.08); background: #08110c; }
        .vd-panel-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; border-bottom: 1px solid rgba(255,255,255,.08); padding: 12px 14px; }
        .vd-panel-head h3 { margin: 0; font-size: 11px; letter-spacing: .18em; text-transform: uppercase; color: #cfe6d8; font-weight: 700; }
        .vd-panel-body { padding: 14px; }
        .vd-hero { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; border: 1px solid rgba(255,255,255,.08); background: #0b1510; padding: 14px 16px; margin-bottom: 16px; position: relative; overflow: hidden; }
        .vd-hero:before { content: ''; position: absolute; inset: 0 auto 0 0; width: 3px; background: #8ce600; }
        .vd-hero.stopped:before { background: #64748b; }
        .vd-hero.error:before { background: #ef4444; }
        .vd-hero h2 { margin: 0; font-size: 20px; color: #f4f8f5; }
        .vd-hero .meta { margin-top: 3px; font-size: 10px; color: #718076; letter-spacing: .06em; }
        .vd-pill { border: 1px solid rgba(255,255,255,.16); padding: 2px 8px; font-size: 9px; font-weight: 700; letter-spacing: .12em; text-transform: uppercase; }
        .vd-pill.running { color: #a8f07a; border-color: rgba(140,230,0,.4); background: rgba(140,230,0,.08); }
        .vd-pill.stopped { color: #94a3b8; border-color: rgba(148,163,184,.3); }
        .vd-pill.error { color: #fca5a5; border-color: rgba(239,68,68,.4); background: rgba(239,68,68,.08); }
        .vd-meters { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; }
        .vd-meter { border: 1px solid rgba(255,255,255,.06); padding: 12px; }
        .vd-meter-label { font-size: 9px; letter-spacing: .16em; text-transform: uppercase; color: #7b8a80; font-weight: 700; }
        .vd-meter-value { margin-top: 6px; font-size: 22px; color: #eef8f1; font-weight: 600; }
        .vd-meter-sub { margin-top: 3px; font-size: 10px; color: #6d7f74; }
        .vd-bar { height: 4px; background: rgba(255,255,255,.06); margin-top: 8px; overflow: hidden; }
        .vd-bar span { display: block; height: 100%; background: #8ce600; transition: width .6s; }
        .vd-bar.ram span { background: #38bdf8; }
        .vd-bar.disk span { background: #fbbf24; }
        .vd-specs { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 10px; }
        .vd-spec { border: 1px solid rgba(255,255,255,.06); padding: 10px 12px; }
        .vd-spec-label { font-size: 8px; letter-spacing: .16em; text-transform: uppercase; color: #6d7f74; font-weight: 700; }
        .vd-spec-value { margin-top: 4px; font-size: 13px; color: #dfeee5; }
        .vd-code { display: block; background: #040705; border: 1px solid rgba(255,255,255,.06); padding: 9px 10px; font-family: monospace; font-size: 11px; color: #b8e986; word-break: break-all; }
        .vd-terminal { height: 300px; overflow: auto; background: #040705; border: 1px solid rgba(255,255,255,.06); padding: 10px; font-family: monospace; font-size: 11px; color: #cfd8d2; white-space: pre-wrap; word-break: break-word; }
        .vd-terminal .cmd { color: #8ce600; }
        .vd-terminal .err { color: #fca5a5; }
        .vd-terminal .meta { color: #6d7f74; }
        .vd-input { width: 100%; border: 1px solid rgba(255,255,255,.1); background: #040705; color: #e5efe9; padding: 8px 10px; font-family: monospace; font-size: 12px; outline: none; }
        .vd-input:focus { border-color: rgba(140,230,0,.5); }
        .vd-form-row { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 10px; }
        .vd-form-row label { display: block; font-size: 9px; letter-spacing: .14em; text-transform: uppercase; color: #7b8a80; font-weight: 700; margin-bottom: 4px; }
        .vd-form-row input { width: 100%; border: 1px solid rgba(255,255,255,.1); background: #040705; color: #e5efe9; padding: 7px 9px; font-size: 12px; outline: none; }
        .vd-actions { display: flex; flex-wrap: wrap; gap: 6px; }
        .vd-note { font-size: 10px; color: #6d7f74; line-height: 1.5; }
        .vd-alert { display: none; border-left: 2px solid #8ce600; background: rgba(140,230,0,.06); padding: 9px 12px; font-size: 11px; color: #cfe6d8; margin-bottom: 12px; }
        .vd-alert.bad { border-left-color: #ef4444; background: rgba(239,68,68,.07); color: #fca5a5; }
        .vd-alert.warn { border-left-color: #fbbf24; background: rgba(251,191,36,.07); color: #fcd34d; }
    </style>

    <div class="vd-alert" id="vdAlert"></div>
    <div class="vd-alert bad" id="vdHelper" style="{{ $helperReady ? 'display:none;' : 'display:block;' }}">
        The VPS helper is not available. Start <code>venom-vpsd</code> on this node before managing virtual machines.
    </div>

    <div class="vd-hero {{ $state === 'running' ? '' : $state }}">
        <div style="min-width:0;flex:1;">
            <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">
                <h2>{{ $name }}</h2>
                <span class="vd-pill {{ $state }}" id="vdState">{{ $state }}</span>
                <span class="meta" style="margin-top:0;" id="vdAccel">{{ strtoupper($live['accel'] ?? 'auto') }}</span>
            </div>
            <div class="meta">
                <span id="vdHostname">{{ $hostname ?: '—' }}</span> · {{ strtoupper($os) }} ·
                <span id="vdImage">{{ $live['image'] ?? ($row->image ?? '') }}</span> ·
                owner <span id="vdOwner">{{ $row?->user?->username ?? 'admin' }}</span>
            </div>
        </div>
        <div class="vd-actions">
            <button class="btn btn-sm btn-success vd-action" data-action="start" {{ $running ? 'disabled' : '' }}>
                <i class="fa fa-play"></i> Start
            </button>
            <button class="btn btn-sm btn-default vd-action" data-action="stop" {{ $running ? '' : 'disabled' }}>
                <i class="fa fa-stop"></i> Stop
            </button>
            <button class="btn btn-sm btn-default vd-action" data-action="reboot" {{ $running ? '' : 'disabled' }}>
                <i class="fa fa-refresh"></i> Restart
            </button>
            <button class="btn btn-sm btn-default vd-action" data-action="reinstall">
                <i class="fa fa-hdd-o"></i> Reinstall
            </button>
            <button class="btn btn-sm btn-danger vd-action" data-action="destroy">
                <i class="fa fa-trash"></i> Delete
            </button>
        </div>
        <div style="width:100%;display:flex;flex-wrap:wrap;gap:6px;align-items:center;">
            <span class="vd-note" style="margin:0;">Reinstall image</span>
            <select id="vdReinstallImage" class="form-control input-sm" style="max-width:280px;background:#040705;color:#e5efe9;border:1px solid rgba(255,255,255,.1);">
                @foreach ($images as $image)
                    <option value="{{ $image['key'] }}"
                            {{ ($live['image'] ?? ($row->image ?? '')) === $image['key'] ? 'selected' : '' }}
                            {{ (int) ($disk ?? 0) > 0 && (int) $disk < (int) $image['min_disk_gb'] ? 'disabled' : '' }}>
                        {{ $image['label'] }} · {{ $image['os'] }} · min {{ $image['min_disk_gb'] }} GB
                    </option>
                @endforeach
            </select>
        </div>
    </div>

    <div class="vd-grid">
        <div>
            <div class="vd-panel" style="margin-bottom:16px;">
                <div class="vd-panel-head">
                    <h3>Live resources</h3>
                    <span class="vd-note" id="vdStatsMeta">waiting for sample…</span>
                </div>
                <div class="vd-panel-body">
                    <div class="vd-meters">
                        <div class="vd-meter">
                            <div class="vd-meter-label">CPU</div>
                            <div class="vd-meter-value" id="vdCpu">—</div>
                            <div class="vd-meter-sub" id="vdLoad">load — / — / —</div>
                            <div class="vd-bar"><span id="vdCpuBar" style="width:0;"></span></div>
                        </div>
                        <div class="vd-meter">
                            <div class="vd-meter-label">Memory</div>
                            <div class="vd-meter-value" id="vdMem">—</div>
                            <div class="vd-meter-sub" id="vdMemSub">—</div>
                            <div class="vd-bar ram"><span id="vdMemBar" style="width:0;"></span></div>
                        </div>
                        <div class="vd-meter">
                            <div class="vd-meter-label">Disk</div>
                            <div class="vd-meter-value" id="vdDisk">—</div>
                            <div class="vd-meter-sub" id="vdDiskSub">—</div>
                            <div class="vd-bar disk"><span id="vdDiskBar" style="width:0;"></span></div>
                        </div>
                        <div class="vd-meter">
                            <div class="vd-meter-label">Network</div>
                            <div class="vd-meter-value" id="vdNet">—</div>
                            <div class="vd-meter-sub" id="vdNetSub">in / out per second</div>
                        </div>
                    </div>

                    <div class="vd-specs" style="margin-top:14px;">
                        <div class="vd-spec">
                            <div class="vd-spec-label">vCPU</div>
                            <div class="vd-spec-value" id="vdVcpu">{{ $vcpu ?? '—' }}</div>
                        </div>
                        <div class="vd-spec">
                            <div class="vd-spec-label">RAM plan</div>
                            <div class="vd-spec-value" id="vdRamPlan">{{ $memory ? $memory . ' MB' : '—' }}</div>
                        </div>
                        <div class="vd-spec">
                            <div class="vd-spec-label">Disk plan</div>
                            <div class="vd-spec-value" id="vdDiskPlan">{{ $disk ? $disk . ' GB' : '—' }}</div>
                        </div>
                        <div class="vd-spec">
                            <div class="vd-spec-label">Uptime</div>
                            <div class="vd-spec-value" id="vdUptime">—</div>
                        </div>
                        <div class="vd-spec">
                            <div class="vd-spec-label">SSH port</div>
                            <div class="vd-spec-value" id="vdSsh">{{ $live['ssh_port'] ?? '—' }}</div>
                        </div>
                        <div class="vd-spec">
                            <div class="vd-spec-label">VNC port</div>
                            <div class="vd-spec-value" id="vdVnc">{{ $live['vnc_port'] ?? '—' }}</div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="vd-panel" style="margin-bottom:16px;">
                <div class="vd-panel-head">
                    <h3>Console</h3>
                    <span class="vd-note" id="vdScreenModeNote">Interactive terminal · serial boot log · keyboard input</span>
                </div>
                <div class="vd-panel-body">
                    <div style="display:flex;gap:6px;margin-bottom:8px;flex-wrap:wrap;align-items:center;">
                        <button class="btn btn-sm btn-success" id="vdScreenOpen"><i class="fa fa-desktop"></i> Open console</button>
                        <button class="btn btn-sm btn-default" id="vdScreenReconnect" title="Reconnect"><i class="fa fa-refresh"></i></button>
                        <button class="btn btn-sm btn-default" id="vdScreenCad" title="Send Ctrl+C / Ctrl+Alt+Del"><i class="fa fa-keyboard-o"></i></button>
                        <button class="btn btn-sm btn-default" id="vdScreenClear" title="Clear terminal"><i class="fa fa-eraser"></i></button>
                        <button class="btn btn-sm btn-default" id="vdScreenFull" title="Fullscreen"><i class="fa fa-expand"></i></button>
                        <span class="vd-note" id="vdScreenStatus" style="align-self:center;"></span>
                    </div>
                    <div style="background:#030504;border:1px solid rgba(140,230,0,0.18);">
                        <iframe id="vdScreen" title="VPS console"
                                style="display:block;width:100%;height:460px;border:0;background:#030504;"
                                allow="clipboard-read; clipboard-write; fullscreen"></iframe>
                    </div>
                    <p class="vd-note" style="margin-top:8px;">Click or tap the console, then type. Linux login: <code>venom</code>. It opens automatically when the VPS is running.</p>
                </div>
            </div>

            <div class="vd-panel" style="margin-bottom:16px;">
                <div class="vd-panel-head">
                    <h3>Guest console</h3>
                    <span class="vd-note">Runs commands over SSH as <code>venom</code> (Linux guests)</span>
                </div>
                <div class="vd-panel-body">
                    <div class="vd-terminal" id="vdTerminal">
                        <span class="meta">Type a command below and press Enter. The guest must be running.</span>
                    </div>
                    <div style="display:flex;gap:6px;margin-top:8px;">
                        <input id="vdCommand" class="vd-input" placeholder="uptime" autocomplete="off" spellcheck="false"
                               {{ $running && $os === 'linux' ? '' : 'disabled' }}>
                        <button class="btn btn-sm btn-success" id="vdRun" {{ $running && $os === 'linux' ? '' : 'disabled' }}>
                            <i class="fa fa-terminal"></i> Run
                        </button>
                        <button class="btn btn-sm btn-default" id="vdClearConsole" type="button">Clear</button>
                    </div>
                    <div class="vd-actions" style="margin-top:8px;">
                        @foreach (['uptime', 'free -h', 'df -h', 'ls -la', 'whoami', 'ip addr'] as $quick)
                            <button class="btn btn-xs btn-default vd-quick" data-command="{{ $quick }}"
                                    {{ $running && $os === 'linux' ? '' : 'disabled' }}>{{ $quick }}</button>
                        @endforeach
                    </div>
                </div>
            </div>

            <div class="vd-panel">
                <div class="vd-panel-head">
                    <h3>Serial console</h3>
                    <button class="btn btn-xs btn-default" id="vdRefreshSerial"><i class="fa fa-refresh"></i></button>
                </div>
                <div class="vd-terminal" id="vdSerial">{{ $live['serial_tail'] ?? 'No serial output yet.' }}</div>
            </div>
        </div>

        <div>
            <div class="vd-panel" style="margin-bottom:16px;">
                <div class="vd-panel-head">
                    <h3>Edit machine</h3>
                    <span class="vd-note">CPU/RAM changes need a stopped VM</span>
                </div>
                <div class="vd-panel-body">
                    <form id="vdForm">
                        <div class="vd-form-row">
                            <div>
                                <label>Display name</label>
                                <input name="name" value="{{ $name }}" maxlength="64">
                            </div>
                            <div>
                                <label>Hostname</label>
                                <input name="hostname" value="{{ $hostname }}" maxlength="64">
                            </div>
                            <div>
                                <label>Memory (MB)</label>
                                <input name="memory_mb" type="number" min="256" value="{{ $memory }}">
                            </div>
                            <div>
                                <label>vCPU</label>
                                <input name="vcpu" type="number" min="1" value="{{ $vcpu }}">
                            </div>
                        </div>
                        <div style="margin-top:12px;display:flex;align-items:center;justify-content:space-between;gap:10px;">
                            <label style="margin:0;font-size:11px;color:#cfd8d2;font-weight:400;">
                                <input type="checkbox" name="autostart" value="1" {{ !empty($live['autostart']) ? 'checked' : '' }}>
                                Start on node boot
                            </label>
                            <button class="btn btn-sm btn-success" type="submit"><i class="fa fa-save"></i> Save changes</button>
                        </div>
                        <p class="vd-note" style="margin-top:10px;">
                            Disk size is fixed after creation. Reinstall to change the operating system image.
                        </p>
                    </form>
                </div>
            </div>

            <div class="vd-panel" style="margin-bottom:16px;">
                <div class="vd-panel-head"><h3>Allocations</h3></div>
                <div class="vd-panel-body">
                    <p class="vd-note" style="margin-top:0;">SSH / RDP</p>
                    <code class="vd-code" id="vdEndpoint">{{ $hostname ?: $uuid }} — port {{ $live['ssh_port'] ?? $live['rdp_port'] ?? '—' }}</code>
                    <p class="vd-note" style="margin-top:10px;">VNC (bind to loopback)</p>
                    <code class="vd-code" id="vdVncEndpoint">127.0.0.1:{{ $live['vnc_port'] ?? '—' }}</code>
                    <p class="vd-note" style="margin-top:10px;">VNC password</p>
                    <code class="vd-code" id="vdVncPass">{{ $live['vnc_password'] ?? '—' }}</code>
                </div>
            </div>

            <div class="vd-panel">
                <div class="vd-panel-head"><h3>Panel record</h3></div>
                <div class="vd-panel-body">
                    <p class="vd-note" style="margin-top:0;">UUID</p>
                    <code class="vd-code">{{ $uuid }}</code>
                    <p class="vd-note" style="margin-top:10px;">Created</p>
                    <code class="vd-code">{{ $row?->created_at?->toDayDateTimeString() ?? '—' }}</code>
                    <p class="vd-note" style="margin-top:10px;">Owner</p>
                    <code class="vd-code">{{ $row?->user?->username ?? '—' }}</code>
                    <p class="vd-note" style="margin-top:10px;">Helper</p>
                    <code class="vd-code">{{ ($capabilities['version'] ?? 'unknown') . ' · ' . ($capabilities['mode'] ?? '') }}</code>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('footer-scripts')
    @parent
    <script>
        (function () {
            var uuid = @json($uuid);
            var dataUrl = @json(route('admin.vps.data'));
            var statsUrl = @json(route('admin.vps.stats', $uuid));
            var consoleUrl = @json(route('admin.vps.console', $uuid));
            var screenTokenUrl = @json(route('admin.vps.console-token', $uuid));
            var updateUrl = @json(route('admin.vps.update', $uuid));
            var actionUrl = @json(url('/admin/vps/' . $uuid));
            var statusUrl = @json(url('/admin/vps/operations'));
            var listUrl = @json(route('admin.vps'));
            var token = $('meta[name="_token"]').attr('content');
            var consoleHistory = [];
            var consoleIndex = -1;
            var screenOpenedFor = '';
            var screenMode = 'serial';
            var currentInstance = null;

            function esc(value) {
                return $('<div>').text(value === null || value === undefined ? '' : value).html();
            }

            function bytes(value) {
                if (value === null || value === undefined || Number(value) < 0) return '—';
                value = Number(value);
                if (value === 0) return '0 B';
                var units = ['B', 'KB', 'MB', 'GB', 'TB'];
                var i = 0;
                while (value >= 1024 && i < units.length - 1) { value /= 1024; i++; }
                return (i === 0 ? Math.round(value) : value.toFixed(value >= 100 ? 0 : 1)) + ' ' + units[i];
            }

            function rate(value) { return value === null || value === undefined ? '—' : bytes(value) + '/s'; }

            function uptime(seconds) {
                seconds = Number(seconds || 0);
                if (seconds <= 0) return '—';
                var d = Math.floor(seconds / 86400), h = Math.floor((seconds % 86400) / 3600), m = Math.floor((seconds % 3600) / 60);
                if (d) return d + 'd ' + h + 'h';
                if (h) return h + 'h ' + m + 'm';
                return m + 'm';
            }

            function pct(used, total) {
                if (used === null || used === undefined || !total || total <= 0) return null;
                return Math.max(0, Math.min(100, (Number(used) / Number(total)) * 100));
            }

            function alertBox(kind, message) {
                var box = $('#vdAlert').removeClass('bad warn');
                if (kind === 'error') box.addClass('bad');
                if (kind === 'warn') box.addClass('warn');
                box.text(message).show();
                if (message) window.setTimeout(function () { box.fadeOut(); }, 7000);
            }

            function instanceFrom(data) {
                return (data.instances || []).filter(function (item) { return item.uuid === uuid; })[0];
            }

            function applyInstance(instance) {
                if (!instance) return;
                currentInstance = instance;
                var state = (instance.state || 'unknown').toLowerCase();
                $('#vdState').text(state).attr('class', 'vd-pill ' + state);
                $('#vdAccel').text((instance.accel || 'auto').toUpperCase());
                $('#vdHostname').text(instance.hostname || '—');
                $('#vdImage').text(instance.image || '');
                $('#vdVcpu').text(instance.vcpu || '—');
                $('#vdRamPlan').text(instance.memory_mb ? instance.memory_mb + ' MB' : '—');
                $('#vdDiskPlan').text(instance.disk_gb ? instance.disk_gb + ' GB' : '—');
                $('#vdSsh').text(instance.ssh_port || instance.rdp_port || '—');
                $('#vdVnc').text(instance.vnc_port || '—');
                $('#vdVncEndpoint').text('127.0.0.1:' + (instance.vnc_port || '—'));
                $('#vdVncPass').text(instance.vnc_password || '—');
                $('#vdEndpoint').text((instance.hostname || uuid) + ' — port ' + (instance.ssh_port || instance.rdp_port || '—'));
                $('#vdUptime').text(uptime(instance.uptime_seconds));
                $('#vdSerial').text(instance.serial_tail || 'No serial output yet.');
                var running = state === 'running';
                if (running) {
                    openScreen(false);
                } else {
                    screenOpenedFor = '';
                    $('#vdScreenStatus').text('VPS is ' + state + '.');
                }
                $('.vd-action[data-action="start"]').prop('disabled', running);
                $('.vd-action[data-action="stop"], .vd-action[data-action="reboot"]').prop('disabled', !running);
                $('#vdCommand, #vdRun, .vd-quick').prop('disabled', !running || instance.os === 'windows');
            }

            function applyStats(stats) {
                if (!stats) return;
                var cpu = stats.cpu_percent;
                var memPct = pct(stats.memory_used_bytes, stats.memory_total_bytes);
                var diskPct = pct(stats.disk_used_bytes, stats.disk_total_bytes);
                $('#vdCpu').text(cpu === null || cpu === undefined ? '—' : Math.round(cpu) + '%');
                $('#vdCpuBar').css('width', (cpu || 0) + '%');
                $('#vdLoad').text('load ' + (stats.load_1 === null || stats.load_1 === undefined ? '—' : Number(stats.load_1).toFixed(2)) +
                    ' / ' + (stats.load_5 === null || stats.load_5 === undefined ? '—' : Number(stats.load_5).toFixed(2)) +
                    ' / ' + (stats.load_15 === null || stats.load_15 === undefined ? '—' : Number(stats.load_15).toFixed(2)));
                $('#vdMem').text(memPct === null ? '—' : Math.round(memPct) + '%');
                $('#vdMemBar').css('width', (memPct || 0) + '%');
                $('#vdMemSub').text(bytes(stats.memory_used_bytes) + ' / ' + bytes(stats.memory_total_bytes));
                $('#vdDisk').text(diskPct === null ? '—' : Math.round(diskPct) + '%');
                $('#vdDiskBar').css('width', (diskPct || 0) + '%');
                $('#vdDiskSub').text(bytes(stats.disk_used_bytes) + ' / ' + bytes(stats.disk_total_bytes));
                $('#vdNet').text(rate(stats.network_rx_bps));
                $('#vdNetSub').text('in · ' + rate(stats.network_tx_bps) + ' out');
                $('#vdUptime').text(uptime(stats.guest_uptime_seconds));
                $('#vdStatsMeta').text((stats.available ? 'guest metrics' : 'host fallback') + ' · ' + new Date(stats.sampled_at * 1000).toLocaleTimeString());
            }

            function refresh() {
                $.getJSON(dataUrl).done(function (data) { applyInstance(instanceFrom(data)); }).fail(function () {});
                $.getJSON(statsUrl).done(applyStats).fail(function () {});
            }

            function pollOperation(id, done) {
                var timer = setInterval(function () {
                    $.getJSON(statusUrl + '/' + id).done(function (data) {
                        if (!data.done) return;
                        clearInterval(timer);
                        if (data.ok === false) {
                            alertBox('error', data.error || data.message || 'The operation failed.');
                        } else {
                            alertBox('ok', data.message || 'Operation completed.');
                        }
                        refresh();
                        if (done) done(data);
                    }).fail(function () {
                        clearInterval(timer);
                        alertBox('error', 'Could not read the operation status.');
                    });
                }, 2000);
            }

            $('.vd-action').on('click', function () {
                var action = $(this).data('action');
                if (action === 'destroy' && !window.confirm('Delete this virtual machine, its disk and all backups?')) return;
                if (action === 'reinstall' && !window.confirm('Reinstall this virtual machine? The disk will be wiped.')) return;
                $(this).prop('disabled', true);
                var payload = { _token: token };
                if (action === 'reinstall') {
                    payload.image = $('#vdReinstallImage').val();
                }
                $.ajax({
                    type: 'POST',
                    url: actionUrl + '/' + action,
                    data: payload
                }).done(function (data) {
                    alertBox('ok', data.message || 'Operation queued.');
                    pollOperation(data.operation, function (status) {
                        if (action === 'destroy' && status.ok !== false) window.location.href = listUrl;
                    });
                }).fail(function (xhr) {
                    alertBox('error', (xhr.responseJSON && xhr.responseJSON.error) || 'Could not queue that action.');
                    refresh();
                });
            });

            $('#vdRefreshSerial').on('click', refresh);

            $('#vdForm').on('submit', function (event) {
                event.preventDefault();
                var payload = {
                    _token: token,
                    _method: 'PATCH',
                    name: $('input[name="name"]').val(),
                    hostname: $('input[name="hostname"]').val(),
                    memory_mb: $('input[name="memory_mb"]').val(),
                    vcpu: $('input[name="vcpu"]').val()
                };
                if ($('input[name="autostart"]').is(':checked')) payload.autostart = 1;
                $.ajax({ type: 'POST', url: updateUrl, data: payload })
                    .done(function (data) {
                        alertBox(data.warning ? 'warn' : 'ok', data.warning || 'Machine updated.');
                        refresh();
                    })
                    .fail(function (xhr) {
                        alertBox('error', (xhr.responseJSON && xhr.responseJSON.error) || 'Could not update this machine.');
                    });
            });

            function postScreenMessage(message) {
                var frame = document.getElementById('vdScreen');
                if (frame && frame.contentWindow) frame.contentWindow.postMessage(message, '*');
            }

            function postScreenHistory() {
                if (screenMode !== 'serial' || !currentInstance) return;
                var frame = document.getElementById('vdScreen');
                if (frame && frame.contentWindow) {
                    frame.contentWindow.postMessage(
                        { type: 'venom-history', text: currentInstance.serial_tail || '' },
                        '*'
                    );
                }
            }

            function openScreen(force) {
                var state = ($('#vdState').text() || '').toLowerCase();
                if (state !== 'running') {
                    $('#vdScreenStatus').text('Start the VPS to open the console.');
                    return;
                }
                if (!force && screenOpenedFor === 'running') return;

                screenOpenedFor = 'running';
                $('#vdScreenStatus').text('Preparing the console…');
                $.ajax({ type: 'POST', url: screenTokenUrl, data: { _token: token } })
                    .done(function (data) {
                        screenMode = data.mode === 'vnc' ? 'vnc' : 'serial';
                        var params;
                        if (screenMode === 'vnc') {
                            params = new URLSearchParams({
                                path: data.path || 'vnc-ws',
                                token: data.token,
                                password: data.password
                            });
                            $('#vdScreen').attr('src', '/novnc/vnc_venom.html#' + params.toString());
                            $('#vdScreenModeNote').text('Live VNC screen · boot output · keyboard input');
                        } else {
                            params = new URLSearchParams({
                                path: data.path || 'console-ws',
                                token: data.token
                            });
                            $('#vdScreen').attr('src', '/console/venom-terminal.html#' + params.toString());
                            $('#vdScreenModeNote').text('Interactive terminal · serial boot log · keyboard input');
                        }
                        $('#vdScreenStatus').text('Connected · ' + Math.round((data.expires_in || 0) / 60) + ' min ticket');
                    })
                    .fail(function (xhr) {
                        screenOpenedFor = '';
                        $('#vdScreenStatus').text((xhr.responseJSON && xhr.responseJSON.error) || 'Could not open the console.');
                    });
            }

            $('#vdScreenOpen, #vdScreenReconnect').on('click', function () { openScreen(true); });
            $('#vdScreenCad').on('click', function () {
                if (screenMode === 'vnc') {
                    postScreenMessage('ctrl-alt-del');
                } else {
                    postScreenMessage({ type: 'venom-input', text: '\u0003' });
                }
            });
            $('#vdScreenClear').on('click', function () { postScreenMessage({ type: 'venom-clear' }); });
            $('#vdScreenFull').on('click', function () {
                var frame = document.getElementById('vdScreen');
                if (frame && frame.requestFullscreen) frame.requestFullscreen().catch(function () {});
            });
            $('#vdScreen').on('load', function () { postScreenHistory(); });
            window.addEventListener('message', function (event) {
                if (event.data && event.data.type === 'venom-console-ready') postScreenHistory();
            });

            function appendConsole(text, cls) {
                var node = $('<div>').addClass(cls || '').text(text);
                $('#vdTerminal').append(node);
                var box = document.getElementById('vdTerminal');
                box.scrollTop = box.scrollHeight;
            }

            function runCommand(command) {
                command = (command || '').trim();
                if (!command) return;
                appendConsole('$ ' + command, 'cmd');
                consoleHistory.unshift(command);
                consoleHistory = consoleHistory.slice(0, 50);
                consoleIndex = -1;
                $('#vdCommand').val('').prop('disabled', true);
                $('#vdRun').prop('disabled', true);
                $.ajax({ type: 'POST', url: consoleUrl, data: { _token: token, command: command } })
                    .done(function (data) {
                        if (data.output) appendConsole(data.output);
                        appendConsole('exit ' + (data.exit_code === null ? '?' : data.exit_code) + ' · ' + data.duration_ms + ' ms', 'meta');
                    })
                    .fail(function (xhr) {
                        appendConsole((xhr.responseJSON && xhr.responseJSON.error) || 'The command could not be executed.', 'err');
                    })
                    .always(function () {
                        $('#vdCommand').prop('disabled', false).focus();
                        $('#vdRun').prop('disabled', false);
                    });
            }

            $('#vdRun').on('click', function () { runCommand($('#vdCommand').val()); });
            $('.vd-quick').on('click', function () { runCommand($(this).data('command')); });
            $('#vdClearConsole').on('click', function () { $('#vdTerminal').empty(); });
            $('#vdCommand').on('keydown', function (event) {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    runCommand($(this).val());
                } else if (event.key === 'ArrowUp') {
                    event.preventDefault();
                    var next = Math.min(consoleHistory.length - 1, consoleIndex + 1);
                    if (next >= 0 && consoleHistory[next]) { consoleIndex = next; $(this).val(consoleHistory[next]); }
                } else if (event.key === 'ArrowDown') {
                    event.preventDefault();
                    consoleIndex--;
                    $(this).val(consoleIndex >= 0 ? (consoleHistory[consoleIndex] || '') : '');
                }
            });

            refresh();
            setInterval(refresh, 4000);
        })();
    </script>
@endsection
