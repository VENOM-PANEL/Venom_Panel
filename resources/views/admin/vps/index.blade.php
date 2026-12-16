@extends('layouts.admin')

@section('title')
    Virtual Machines
@endsection

@section('content-header')
    <h1>Virtual Machines<small>Real QEMU VPS on this node — KVM when available, TCG (noKVM) otherwise.</small></h1>
    <ol class="breadcrumb">
        <li><a href="{{ route('admin.index') }}">Admin</a></li>
        <li class="active">Virtual Machines</li>
    </ol>
@endsection

@section('content')
    @php
        $kvm = (bool) ($capabilities['kvm'] ?? false);
        $helperReady = (bool) ($capabilities['available'] ?? false);
    @endphp

    <style>
        .vm-hero { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; margin-bottom: 16px; }
        .vm-hero-card { position: relative; overflow: hidden; border: 1px solid rgba(255,255,255,.08); background: #0b1510; padding: 14px 16px; }
        .vm-hero-card:before { content: ''; position: absolute; inset: 0 auto 0 0; width: 2px; background: #8ce600; }
        .vm-hero-card.warn:before { background: #fbbf24; }
        .vm-hero-card.bad:before { background: #ef4444; }
        .vm-hero-label { font-size: 9px; letter-spacing: .18em; text-transform: uppercase; color: #7b8a80; font-weight: 700; }
        .vm-hero-value { margin-top: 5px; font-size: 20px; font-weight: 600; color: #f4f8f5; line-height: 1.15; }
        .vm-hero-sub { margin-top: 4px; font-size: 10px; color: #6f7d73; }
        .vm-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-bottom: 14px; }
        .vm-toolbar .spacer { flex: 1; }
        .vm-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(330px, 1fr)); gap: 14px; }
        .vm-card { position: relative; border: 1px solid rgba(255,255,255,.08); background: #08110c; overflow: hidden; }
        .vm-card:before { content: ''; position: absolute; inset: 0 auto 0 0; width: 2px; background: #8ce600; }
        .vm-card.stopped:before { background: #64748b; }
        .vm-card.error:before { background: #ef4444; }
        .vm-card.provisioning:before { background: #fbbf24; }
        .vm-card-head { display: flex; align-items: flex-start; gap: 10px; padding: 14px 16px 12px 18px; border-bottom: 1px solid rgba(255,255,255,.06); }
        .vm-card-head h3 { margin: 0 0 2px; font-size: 16px; color: #f4f8f5; }
        .vm-card-head .meta { font-size: 10px; color: #718076; }
        .vm-pill { margin-left: auto; border: 1px solid rgba(255,255,255,.12); padding: 2px 7px; font-size: 9px; font-weight: 700; text-transform: uppercase; letter-spacing: .1em; white-space: nowrap; }
        .vm-pill.running { border-color: rgba(140,230,0,.35); color: #b6f36a; background: rgba(140,230,0,.08); }
        .vm-pill.stopped { color: #94a3b8; }
        .vm-pill.error, .vm-pill.provisioning { border-color: rgba(251,191,36,.35); color: #fcd34d; background: rgba(251,191,36,.08); }
        .vm-specs { display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; padding: 12px 16px 10px 18px; }
        .vm-spec-label { font-size: 8px; letter-spacing: .14em; text-transform: uppercase; color: #718076; font-weight: 700; }
        .vm-spec-value { margin-top: 3px; font-size: 12px; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; color: #d7e3da; }
        .vm-endpoints { padding: 0 16px 12px 18px; font-size: 10px; color: #8fa398; line-height: 1.7; }
        .vm-endpoints code { color: #b6f36a; background: rgba(255,255,255,.05); padding: 1px 4px; }
        .vm-error { margin: 0 16px 12px 18px; padding: 8px 10px; border-left: 2px solid #ef4444; background: rgba(239,68,68,.08); color: #fca5a5; font-size: 11px; }
        .vm-actions { display: flex; flex-wrap: wrap; gap: 6px; padding: 10px 16px 12px 18px; border-top: 1px solid rgba(255,255,255,.06); }
        .vm-actions .btn { padding: 4px 9px; font-size: 10px; }
        .vm-empty { border: 1px dashed rgba(255,255,255,.14); padding: 30px 20px; text-align: center; color: #7b8a80; }
        .vm-log { margin: 0; max-height: 340px; overflow: auto; background: #050a07; color: #cfe3d5; font-size: 11px; line-height: 1.5; padding: 12px; white-space: pre-wrap; word-break: break-word; }
        .vm-form-note { font-size: 10px; color: #7b8a80; margin-top: 4px; }
        .vm-image-row { display: flex; align-items: center; gap: 8px; font-size: 11px; color: #a9bcb0; padding: 3px 0; }
        .vm-image-row .state { margin-left: auto; font-size: 9px; text-transform: uppercase; letter-spacing: .1em; }
    </style>

    @php
        $runningCount = collect($instances)->where('state', 'running')->count();
        $allocatedMemory = collect($instances)->sum('memory_mb');
        $allocatedDisk = collect($instances)->sum('disk_gb');
    @endphp
    <div class="vm-hero">
        <div class="vm-hero-card {{ $helperReady ? '' : 'bad' }}">
            <div class="vm-hero-label">VPS helper</div>
            <div class="vm-hero-value">{{ $helperReady ? 'Online' : 'Not installed' }}</div>
            <div class="vm-hero-sub">{{ $helperReady ? 'Request/status watcher is ready' : 'Run: php artisan venom:vps:install-helper' }}</div>
        </div>
        <div class="vm-hero-card {{ $kvm ? '' : 'warn' }}">
            <div class="vm-hero-label">Acceleration</div>
            <div class="vm-hero-value">{{ $kvm ? 'KVM' : 'noKVM / TCG' }}</div>
            <div class="vm-hero-sub">{{ $kvm ? 'Hardware virtualisation is available' : 'Software emulation — real VM, slower' }}</div>
        </div>
        <div class="vm-hero-card">
            <div class="vm-hero-label">Host CPU</div>
            <div class="vm-hero-value">{{ (int) ($capabilities['cpus'] ?? 0) }} vCPU</div>
            <div class="vm-hero-sub">{{ (int) ($capabilities['memory_mb'] ?? 0) }} MB RAM</div>
        </div>
        <div class="vm-hero-card">
            <div class="vm-hero-label">Free disk</div>
            <div class="vm-hero-value">{{ (float) ($capabilities['disk_free_gb'] ?? 0) }} GB</div>
            <div class="vm-hero-sub">{{ count($instances) }} VM{{ count($instances) === 1 ? '' : 's' }} · {{ $runningCount }} running · {{ (int) $allocatedMemory }} MB RAM · {{ (int) $allocatedDisk }} GB disk</div>
        </div>
    </div>

    <div class="box box-warning" id="vmQueueBox" style="border-color: rgba(251,191,36,.35);{{ count($queue ?? []) ? '' : ' display:none;' }}">
        <div class="box-header with-border">
            <h3 class="box-title">
                <i class="fa fa-hourglass-half"></i> Provisioning queue
                <small id="vmQueueCount">{{ count($queue ?? []) }} waiting · creates run one at a time</small>
            </h3>
        </div>
        <div class="box-body" id="vmQueueBody" style="padding: 10px 12px;">
            @foreach (($queue ?? []) as $index => $job)
                <div class="vm-up-queue-row" style="display:flex;align-items:center;gap:10px;padding:6px 0;border-bottom:1px solid rgba(255,255,255,.05);">
                    <span class="badge bg-yellow">{{ $index + 1 }}</span>
                    <span style="flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
                        {{ $job['name'] }}
                        <span class="text-muted" style="font-family:monospace;font-size:10px;">{{ substr($job['id'], 0, 10) }}</span>
                    </span>
                    <button type="button" class="btn btn-xs btn-danger vm-cancel-queue" data-op="{{ $job['id'] }}">Cancel</button>
                </div>
            @endforeach
        </div>
    </div>

    <div class="row">
        <div class="col-md-4">
            <div class="box box-primary">
                <div class="box-header with-border">
                    <h3 class="box-title">Create a real VPS</h3>
                </div>
                <form id="vmCreateForm"
                      data-host-memory="{{ (int) ($capabilities['memory_mb'] ?? 0) }}"
                      data-host-disk="{{ (float) ($capabilities['disk_free_gb'] ?? 0) }}">
                    <div class="box-body">
                        <div class="form-group">
                            <label for="vmName">Name</label>
                            <input type="text" id="vmName" name="name" class="form-control" placeholder="customer-web-01" required>
                        </div>
                        <div class="form-group">
                            <label for="vmHostname">Hostname</label>
                            <input type="text" id="vmHostname" name="hostname" class="form-control" placeholder="vps-web-01">
                            <div class="vm-form-note">Leave blank to generate one.</div>
                        </div>
                        <div class="form-group">
                            <label for="vmOwner">Assign to user</label>
                            <select id="vmOwner" name="user_id" class="form-control">
                                <option value="">Myself ({{ auth()->user()->username }})</option>
                                @foreach (($users ?? []) as $user)
                                    @if ($user->id !== auth()->id())
                                        <option value="{{ $user->id }}">{{ $user->username }} — {{ $user->email }}</option>
                                    @endif
                                @endforeach
                            </select>
                            <div class="vm-form-note">The selected user sees and controls this VPS in their client area.</div>
                        </div>
                        <div class="form-group">
                            <label for="vmUsername">Guest SSH username</label>
                            <input type="text" id="vmUsername" name="username" class="form-control" value="venom" maxlength="32">
                            <div class="vm-form-note">Used for Linux SSH/SFTP; reserved names are rejected.</div>
                        </div>
                        <div class="form-group">
                            <label for="vmNode">Node</label>
                            <select id="vmNode" name="node_id" class="form-control">
                                <option value="">Local node (panel host)</option>
                                @foreach (($nodes ?? []) as $node)
                                    <option value="{{ $node->id }}">{{ $node->name }} — {{ $node->fqdn }}</option>
                                @endforeach
                            </select>
                            <div class="vm-form-note">Remote nodes need agent.py 1.2.0+ (the VPS API is enabled automatically).</div>
                        </div>
                        <div class="form-group">
                            <label for="vmOs">Operating system</label>
                            <select id="vmOs" name="os" class="form-control">
                                <option value="linux" selected>Linux (cloud-init, SSH)</option>
                                <option value="windows">Windows (VNC/RDP)</option>
                            </select>
                            <div class="vm-form-note" id="vmOsNote"></div>
                        </div>
                        <div class="form-group">
                            <label for="vmImage">Image</label>
                            <select id="vmImage" name="image" class="form-control">
                                @foreach (($catalogue['images'] ?? []) as $image)
                                    <option value="{{ $image['image'] }}"
                                            data-os="{{ $image['os'] }}"
                                            data-url="{{ $image['image_url'] }}"
                                            {{ $image['image'] === 'debian-12' ? 'selected' : '' }}>
                                        {{ $image['label'] }}{{ $image['visible'] ? '' : ' (hidden)' }}
                                    </option>
                                @endforeach
                            </select>
                            <div class="vm-form-note">Managed in <a href="{{ route('admin.vps.catalog') }}">VPS Catalogue</a>.</div>
                        </div>
                        <div class="form-group" id="vmImageUrlGroup" style="display:none;">
                            <label for="vmImageUrl">Image URL</label>
                            <input type="url" id="vmImageUrl" name="image_url" class="form-control"
                                   placeholder="https://…/image.qcow2">
                            <div class="vm-form-note">A qcow2 file, or a .zip/.7z that contains one. Must be https and large enough (Windows images are 15–40 GB).</div>
                        </div>
                        <div class="row">
                            <div class="col-xs-6">
                                <div class="form-group">
                                    <label for="vmMemory">Memory (MB)</label>
                                    <input type="number" id="vmMemory" name="memory_mb" class="form-control" value="2048" min="512" step="256">
                                </div>
                            </div>
                            <div class="col-xs-6">
                                <div class="form-group">
                                    <label for="vmVcpu">vCPU</label>
                                    <input type="number" id="vmVcpu" name="vcpu" class="form-control" value="2" min="1">
                                </div>
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="vmDisk">Disk (GB)</label>
                            <input type="number" id="vmDisk" name="disk_gb" class="form-control" value="20" min="10" max="500">
                        </div>
                        <div class="form-group">
                            <label for="vmSshKey">SSH public key <span class="text-muted">(Linux, optional)</span></label>
                            <textarea id="vmSshKey" name="ssh_key" rows="3" class="form-control" placeholder="ssh-ed25519 AAAA…"></textarea>
                        </div>
                        <div class="form-group">
                            <label for="vmPassword">Root/VNC password <span class="text-muted">(optional)</span></label>
                            <input type="text" id="vmPassword" name="password" class="form-control" placeholder="Generate automatically">
                        </div>
                        <div id="vmCreateStatus" class="callout" style="display:none;"></div>
                    </div>
                    <div class="box-footer">
                        <button type="submit" id="vmCreateBtn" class="btn btn-primary">
                            <i class="fa fa-plus"></i> Provision VPS
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <div class="col-md-8">
            <div class="vm-toolbar">
                <span class="text-muted small" id="vmGenerated">Live data updates every 5 seconds.</span>
                <span class="spacer"></span>
                <a href="{{ route('admin.vps.agent') }}" class="btn btn-sm btn-default" title="Download the standalone node agent">
                    <i class="fa fa-download"></i> agent.py
                </a>
                <input type="text" id="vmSearch" class="form-control input-sm"
                       placeholder="Search name, host or UUID" style="max-width: 230px; display: inline-block;">
                <button type="button" class="btn btn-sm btn-default" id="vmRefresh"><i class="fa fa-refresh"></i> Refresh</button>
            </div>
            <div id="vmList" class="vm-grid">
                @forelse($instances as $instance)
                    @include('admin.vps.partials.card', ['instance' => $instance])
                @empty
                    <div class="vm-empty" style="grid-column: 1 / -1;">
                        <i class="fa fa-microchip" style="font-size: 26px; opacity: .5;"></i>
                        <p style="margin-top: 10px;">No virtual machines yet. Create one on the left; it will be provisioned by the root VPS helper.</p>
                    </div>
                @endforelse
            </div>
        </div>
    </div>

    <div class="modal fade" id="vmLogModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content" style="background:#0b1510;">
                <div class="modal-header">
                    <button type="button" class="close" data-dismiss="modal">&times;</button>
                    <h4 class="modal-title" id="vmLogTitle">Serial console</h4>
                </div>
                <div class="modal-body">
                    <pre class="vm-log" id="vmLogBody">Loading…</pre>
                </div>
            </div>
        </div>
    </div>

@endsection

@section('footer-scripts')
    @parent
    <script>
        (function () {
            var dataUrl = '{{ route('admin.vps.data') }}';
            var createUrl = '{{ route('admin.vps.store') }}';
            var statusUrl = '{{ url('/admin/vps/operations') }}';
            var actionBase = '{{ url('/admin/vps') }}';
            var csrf = '{{ csrf_token() }}';
            var operations = {};

            function esc(value) {
                return $('<div>').text(value === null || value === undefined ? '' : value).html();
            }

            function bytes(value) {
                var units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
                var index = 0;
                value = Number(value) || 0;
                while (value >= 1024 && index < units.length - 1) { value /= 1024; index++; }
                return (index === 0 ? value : value.toFixed(1)) + ' ' + units[index];
            }

            function uptime(seconds) {
                seconds = Number(seconds) || 0;
                if (seconds <= 0) { return ''; }
                var d = Math.floor(seconds / 86400);
                var h = Math.floor((seconds % 86400) / 3600);
                var m = Math.floor((seconds % 3600) / 60);
                if (d) { return d + 'd ' + h + 'h'; }
                if (h) { return h + 'h ' + m + 'm'; }
                return m + 'm';
            }

            function card(instance) {
                var state = (instance.state || 'unknown').toLowerCase();
                var cls = state === 'running' ? '' : state;
                var endpoints = '';
                if (instance.os === 'linux') {
                    endpoints += 'SSH <code>' + esc(instance.ssh_port || '—') + '</code> → guest :22';
                } else {
                    endpoints += 'RDP <code>' + esc(instance.rdp_port || '—') + '</code> → guest :3389';
                }
                endpoints += ' · VNC <code>127.0.0.1:' + esc(instance.vnc_port || '—') + '</code>';
                if (instance.vnc_password) {
                    endpoints += ' · password <code>' + esc(instance.vnc_password) + '</code>';
                }

                var actions = '';
                if (state === 'running') {
                    actions += '<button class="btn btn-xs btn-warning vm-action" data-action="stop" data-uuid="' + esc(instance.uuid) + '">Stop</button>';
                    actions += '<button class="btn btn-xs btn-default vm-action" data-action="reboot" data-uuid="' + esc(instance.uuid) + '">Reboot</button>';
                } else {
                    actions += '<button class="btn btn-xs btn-success vm-action" data-action="start" data-uuid="' + esc(instance.uuid) + '">Start</button>';
                }
                actions += '<button class="btn btn-xs btn-default vm-action" data-action="reinstall" data-uuid="' + esc(instance.uuid) + '">Reinstall</button>';
                actions += '<button class="btn btn-xs btn-default vm-log-btn" data-uuid="' + esc(instance.uuid) + '"><i class="fa fa-terminal"></i> Serial</button>';
                actions += '<a class="btn btn-xs btn-primary" href="' + actionBase + '/' + esc(instance.uuid) + '"><i class="fa fa-sliders"></i> Manage</a>';
                actions += '<button class="btn btn-xs btn-danger vm-action" data-action="destroy" data-uuid="' + esc(instance.uuid) + '">Delete</button>';

                return '' +
                    '<div class="vm-card ' + esc(cls) + '" data-vm-uuid="' + esc(instance.uuid) + '">' +
                        '<div class="vm-card-head">' +
                            '<div><h3><a href="' + actionBase + '/' + esc(instance.uuid) + '" style="color:inherit;text-decoration:none;">' + esc(instance.name || 'VPS') + '</a></h3>' +
                            '<div class="meta">' + esc(instance.hostname || '') + ' · ' + esc((instance.os || '').toUpperCase()) + ' · ' + esc(instance.image || '') + '</div></div>' +
                            '<span class="vm-pill ' + esc(state) + '">' + esc(state) + '</span>' +
                        '</div>' +
                        '<div class="vm-specs">' +
                            '<div><div class="vm-spec-label">CPU</div><div class="vm-spec-value">' + esc(instance.vcpu || '—') + ' vCPU</div></div>' +
                            '<div><div class="vm-spec-label">RAM</div><div class="vm-spec-value">' + esc(instance.memory_mb || '—') + ' MB</div></div>' +
                            '<div><div class="vm-spec-label">Disk</div><div class="vm-spec-value">' + esc(instance.disk_gb || '—') + ' GB</div></div>' +
                            '<div><div class="vm-spec-label">Accel</div><div class="vm-spec-value">' + esc((instance.accel || '—').toUpperCase()) + '</div></div>' +
                        '</div>' +
                        '<div class="vm-endpoints">' + endpoints +
                            '<br><span class="text-muted">Disk on host: ' + bytes(instance.disk_bytes) + '</span>' +
                            (instance.uptime_seconds || instance.memory_rss_mb
                                ? '<br><span class="text-muted">Up ' + esc(uptime(instance.uptime_seconds) || '—') +
                                  (instance.memory_rss_mb ? ' · ' + esc(instance.memory_rss_mb) + ' MB host RSS' : '') + '</span>'
                                : '') +
                        '</div>' +
                        (instance.error ? '<div class="vm-error">' + esc(instance.error) + '</div>' : '') +
                        '<div class="vm-actions">' + actions + '</div>' +
                    '</div>';
            }

            function render(data) {
                var list = data.instances || [];
                var target = $('#vmList');
                if (!list.length) {
                    target.html('<div class="vm-empty" style="grid-column: 1 / -1;"><i class="fa fa-microchip" style="font-size:26px;opacity:.5;"></i><p style="margin-top:10px;">No virtual machines yet. Create one on the left; it will be provisioned by the root VPS helper.</p></div>');
                    return;
                }
                target.html(list.map(card).join(''));
                target.find('.vm-card').each(function () {
                    var uuid = $(this).data('vm-uuid');
                    if (operations[uuid]) {
                        $(this).find('.vm-card-head').after('<div class="vm-error" style="border-left-color:#fbbf24;background:rgba(251,191,36,.08);color:#fcd34d;">' + esc(operations[uuid]) + '</div>');
                    }
                });
                applyFilter();
            }

            function applyFilter() {
                var query = ($('#vmSearch').val() || '').toLowerCase().trim();
                $('#vmList .vm-card').each(function () {
                    var text = ($(this).text() + ' ' + ($(this).data('vm-uuid') || '')).toLowerCase();
                    $(this).toggle(!query || text.indexOf(query) !== -1);
                });
            }

            function renderQueue(queue) {
                queue = queue || [];
                var box = $('#vmQueueBox');
                var body = $('#vmQueueBody').empty();
                $('#vmQueueCount').text(queue.length + ' waiting · creates run one at a time');
                if (!queue.length) { box.hide(); return; }
                box.show();
                queue.forEach(function (job, index) {
                    var row = $('<div class="vm-up-queue-row" style="display:flex;align-items:center;gap:10px;padding:6px 0;border-bottom:1px solid rgba(255,255,255,.05);"></div>');
                    row.append($('<span class="badge bg-yellow"></span>').text(index + 1));
                    var label = $('<span style="flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"></span>');
                    label.text(' ' + (job.name || 'VPS') + ' ');
                    label.append($('<span class="text-muted" style="font-family:monospace;font-size:10px;"></span>').text(String(job.id || '').slice(0, 10)));
                    row.append(label);
                    row.append($('<button type="button" class="btn btn-xs btn-danger vm-cancel-queue"></button>')
                        .attr('data-op', job.id).text('Cancel'));
                    body.append(row);
                });
            }

            function refresh() {
                $.getJSON(dataUrl).done(function (data) {
                    render(data);
                    renderQueue(data.queue);
                    $('#vmGenerated').text('Updated ' + new Date().toLocaleTimeString());
                });
            }

            function notify(kind, message) {
                var box = $('#vmCreateStatus').show().removeClass('callout-info callout-success callout-danger');
                box.addClass(kind === 'error' ? 'callout-danger' : (kind === 'done' ? 'callout-success' : 'callout-info')).text(message);
            }

            function pollOperation(id, onDone) {
                var timer = setInterval(function () {
                    $.getJSON(statusUrl + '/' + id).done(function (data) {
                        notify('info', data.message || 'Working…');
                        if (data.done) {
                            clearInterval(timer);
                            notify(data.ok ? 'done' : 'error', data.ok ? (data.message || 'Completed') : (data.error || 'Failed'));
                            if (onDone) { onDone(data); }
                            refresh();
                        }
                    }).fail(function () {
                        clearInterval(timer);
                        notify('error', 'Lost contact with the VPS helper.');
                    });
                }, 1500);
            }

            function updateOsNote() {
                var windows = $('#vmOs').val() === 'windows';
                var hostMem = Number($('#vmCreateForm').data('host-memory')) || 0;
                var hostDisk = Number($('#vmCreateForm').data('host-disk')) || 0;
                var note = $('#vmOsNote').empty().css('color', '');
                if (!windows) { return; }
                var bad = (hostMem > 0 && hostMem < 4096) || (hostDisk > 0 && hostDisk < 42);
                note.text('Windows needs at least 4 GB RAM and 40 GB disk.' + (bad
                    ? ' This node has ' + hostMem + ' MB RAM / ' + hostDisk + ' GB free, so it will not fit here.'
                    : ''));
                if (bad) { note.css('color', '#fcd34d'); }
            }

            $('#vmOs').on('change', function () {
                var windows = $(this).val() === 'windows';
                $('#vmImageUrlGroup').toggle(windows && !$('#vmImage option:selected').data('url'));
                if (windows) {
                    $('#vmMemory').val(Math.max(4096, Number($('#vmMemory').val()) || 0));
                    $('#vmDisk').val(Math.max(40, Number($('#vmDisk').val()) || 0));
                }
                updateOsNote();
            });

            $('#vmImage').on('change', function () {
                var option = $(this).find('option:selected');
                var windows = option.data('os') === 'windows';
                $('#vmOs').val(windows ? 'windows' : 'linux').trigger('change');
                $('#vmImageUrl').val(option.data('url') || '');
                $('#vmImageUrlGroup').toggle(windows && !option.data('url'));
            });

            $('#vmCreateForm').on('submit', function (event) {
                event.preventDefault();
                var button = $('#vmCreateBtn').prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Provisioning…');
                notify('info', 'Sending the request to the VPS helper…');

                $.ajax({
                    method: 'POST',
                    url: createUrl,
                    headers: {'X-CSRF-TOKEN': csrf},
                    dataType: 'json',
                    data: $(this).serialize()
                }).done(function (data) {
                    if (data.uuid) { operations[data.uuid] = 'Provisioning…'; }
                    notify('info', data.message || 'Queued.');
                    pollOperation(data.operation, function () {
                        button.prop('disabled', false).html('<i class="fa fa-plus"></i> Provision VPS');
                        delete operations[data.uuid];
                    });
                }).fail(function (xhr) {
                    var message = (xhr.responseJSON && (xhr.responseJSON.error || xhr.responseJSON.message)) || ('HTTP ' + xhr.status);
                    notify('error', message);
                    button.prop('disabled', false).html('<i class="fa fa-plus"></i> Provision VPS');
                });
            });

            $(document).on('click', '.vm-action', function () {
                var action = $(this).data('action');
                var uuid = $(this).data('uuid');
                if (action === 'destroy' && !confirm('Delete this VPS and its disk permanently?')) { return; }
                if (action === 'reinstall' && !confirm('Reinstall this VPS? The disk will be wiped.')) { return; }

                var button = $(this).prop('disabled', true);
                $.ajax({
                    method: 'POST',
                    url: actionBase + '/' + uuid + '/' + action,
                    headers: {'X-CSRF-TOKEN': csrf},
                    dataType: 'json'
                }).done(function (data) {
                    operations[uuid] = action + ' queued…';
                    notify('info', data.message || 'Queued.');
                    pollOperation(data.operation, function () {
                        delete operations[uuid];
                        button.prop('disabled', false);
                    });
                }).fail(function (xhr) {
                    var message = (xhr.responseJSON && (xhr.responseJSON.error || xhr.responseJSON.message)) || ('HTTP ' + xhr.status);
                    notify('error', message);
                    button.prop('disabled', false);
                });
            });

            $(document).on('click', '.vm-log-btn', function () {
                var uuid = $(this).data('uuid');
                var card = $('.vm-card[data-vm-uuid="' + uuid + '"]');
                $('#vmLogTitle').text('Serial console · ' + card.find('h3').first().text());
                $('#vmLogBody').text('Loading…');
                $('#vmLogModal').modal('show');
                $.getJSON(dataUrl).done(function (data) {
                    var instance = (data.instances || []).filter(function (item) { return item.uuid === uuid; })[0];
                    $('#vmLogBody').text(instance && instance.serial_tail ? instance.serial_tail : 'No serial output yet.');
                });
            });

            $(document).on('click', '.vm-cancel-queue', function () {
                var op = $(this).data('op');
                if (!confirm('Cancel this queued deployment?')) { return; }
                $.ajax({
                    url: '{{ url('/admin/vps/queue') }}/' + op + '/cancel',
                    method: 'POST',
                    data: { _token: csrf }
                }).done(function () {
                    window.location.reload();
                }).fail(function (xhr) {
                    alert((xhr.responseJSON && xhr.responseJSON.error) || 'Could not cancel that deployment.');
                });
            });

            $('#vmRefresh').on('click', refresh);
            $('#vmSearch').on('input', applyFilter);
            updateOsNote();
            refresh();
            setInterval(refresh, 5000);
        })();
    </script>
@endsection
