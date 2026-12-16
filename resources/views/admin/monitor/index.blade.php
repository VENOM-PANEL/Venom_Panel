@extends('layouts.admin')

@section('title')
    Live Monitor
@endsection

@section('content-header')
    <h1>Live Monitor<small>Host health, container load and per-server pressure across every node.</small></h1>
    <ol class="breadcrumb">
        <li><a href="{{ route('admin.index') }}">Admin</a></li>
        <li class="active">Live Monitor</li>
    </ol>
@endsection

@section('content')
    @php
        $t = $overview['totals'];
        $toolbar = \Pterodactyl\Services\Nodes\NodeMetricsService::class;
        $alerts = collect($overview['nodes'])->filter(fn ($n) => !$n['online'] || $n['maintenance'])->count();
        $hotNodes = collect($overview['nodes'])->filter(function ($n) {
            return $n['host'] && max($n['host']['cpu']['percent'], $n['host']['memory']['percent'], $n['host']['disk']['percent']) >= 85;
        })->count();
        $health = $alerts > 0 ? 'critical' : ($hotNodes > 0 ? 'degraded' : 'healthy');
    @endphp

    <style>
        .lm-top { display: flex; flex-wrap: wrap; align-items: center; gap: 14px; margin-bottom: 16px; }
        .lm-health { display: flex; align-items: center; gap: 10px; border: 1px solid rgba(255,255,255,.08); background: #0b1510; padding: 10px 14px; }
        .lm-dot { width: 9px; height: 9px; border-radius: 50%; background: #8ce600; box-shadow: 0 0 12px rgba(140,230,0,.7); }
        .lm-health.degraded .lm-dot { background: #fbbf24; box-shadow: 0 0 12px rgba(251,191,36,.6); }
        .lm-health.critical .lm-dot { background: #ef4444; box-shadow: 0 0 12px rgba(239,68,68,.6); }
        .lm-health strong { color: #f4f8f5; font-size: 13px; letter-spacing: .02em; }
        .lm-health span { color: #7b8a80; font-size: 10px; }
        .lm-search { margin-left: auto; display: flex; align-items: center; gap: 8px; }
        .lm-search input { width: 210px; background: #08110c; border: 1px solid rgba(255,255,255,.1); color: #d7e3da; padding: 7px 10px; font-size: 12px; }
        .lm-search input:focus { outline: none; border-color: rgba(140,230,0,.4); }
        .lm-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(175px, 1fr)); gap: 12px; margin-bottom: 18px; }
        .lm-kpi { position: relative; overflow: hidden; border: 1px solid rgba(255,255,255,.08); background: #0b1510; padding: 14px 16px; }
        .lm-kpi:before { content: ''; position: absolute; inset: 0 auto 0 0; width: 2px; background: #8ce600; }
        .lm-kpi.warn:before { background: #fbbf24; }
        .lm-kpi.bad:before { background: #ef4444; }
        .lm-kpi-label { font-size: 9px; letter-spacing: .18em; text-transform: uppercase; color: #7b8a80; font-weight: 700; }
        .lm-kpi-value { margin-top: 6px; font-size: 24px; line-height: 1; font-weight: 600; color: #f4f8f5; }
        .lm-kpi-value small { font-size: 12px; color: #68766c; font-weight: 500; }
        .lm-kpi-sub { margin-top: 6px; font-size: 10px; color: #6f7d73; }
        .lm-node { border: 1px solid rgba(255,255,255,.08); background: #08110c; margin-bottom: 16px; }
        .lm-node-head { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 14px 16px; border-bottom: 1px solid rgba(255,255,255,.06); }
        .lm-node-head h3 { margin: 0; color: #f4f8f5; font-size: 16px; }
        .lm-node-loc { color: #718076; font-size: 10px; letter-spacing: .05em; }
        .lm-pill { display: inline-block; border: 1px solid rgba(255,255,255,.1); padding: 2px 7px; font-size: 9px; font-weight: 700; letter-spacing: .12em; text-transform: uppercase; white-space: nowrap; }
        .lm-pill.ok { border-color: rgba(140,230,0,.35); background: rgba(140,230,0,.08); color: #b6f36a; }
        .lm-pill.bad { border-color: rgba(239,68,68,.35); background: rgba(239,68,68,.08); color: #fca5a5; }
        .lm-pill.warn { border-color: rgba(251,191,36,.35); background: rgba(251,191,36,.08); color: #fcd34d; }
        .lm-mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 10px; color: #9fb0a4; }
        .lm-node-head .lm-mono { margin-left: auto; }
        .lm-body { padding: 15px 16px 16px; }
        .lm-gauges { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 14px; }
        .lm-gauge-label { display: flex; align-items: baseline; justify-content: space-between; gap: 10px; font-size: 9px; letter-spacing: .14em; text-transform: uppercase; color: #718076; font-weight: 700; }
        .lm-gauge-label b { font-size: 15px; letter-spacing: 0; text-transform: none; color: #f4f8f5; font-weight: 600; }
        .lm-bar { height: 5px; background: rgba(255,255,255,.06); overflow: hidden; margin: 7px 0 5px; }
        .lm-bar > span { display: block; height: 100%; width: 0; background: #8ce600; transition: width .45s ease; }
        .lm-bar.warm > span { background: #fbbf24; }
        .lm-bar.hot > span { background: #ef4444; }
        .lm-gauge-sub { font-size: 10px; color: #6f7d73; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .lm-table-wrap { margin-top: 14px; }
        .lm-table { width: 100%; border-collapse: collapse; }
        .lm-table th, .lm-table td { padding: 9px 10px; border-bottom: 1px solid rgba(255,255,255,.05); font-size: 11px; white-space: nowrap; }
        .lm-table th { color: #738178; font-size: 8px; letter-spacing: .16em; text-transform: uppercase; font-weight: 700; }
        .lm-table td { color: #c8d3cb; }
        .lm-table tr:hover td { background: rgba(255,255,255,.02); }
        .lm-table a { color: #b6f36a; }
        .lm-table .num { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 10px; color: #9fb0a4; }
        .lm-empty { border: 1px dashed rgba(255,255,255,.14); padding: 26px; text-align: center; color: #7b8a80; font-size: 12px; }
        .lm-hidden { display: none !important; }
    </style>

    <div class="lm-top">
        <div class="lm-health {{ $health }}">
            <span class="lm-dot"></span>
            <div>
                <strong>{{ $health === 'healthy' ? 'Fleet healthy' : ($health === 'degraded' ? 'Fleet degraded' : 'Attention required') }}</strong><br>
                <span>{{ $alerts }} node alert{{ $alerts === 1 ? '' : 's' }} · {{ $hotNodes }} node{{ $hotNodes === 1 ? '' : 's' }} above 85%</span>
            </div>
        </div>
        <div class="lm-mono" style="font-size:11px;">Last update <span id="lmUpdated">{{ date('H:i:s', $overview['generated_at']) }}</span></div>
        <div class="lm-search">
            <input type="search" id="lmFilter" placeholder="Filter nodes or servers…">
            <button type="button" class="btn btn-sm btn-default" id="lmPause"><i class="fa fa-pause"></i> Pause</button>
        </div>
    </div>

    <div class="lm-kpis">
        <div class="lm-kpi {{ $t['nodes_online'] < $t['nodes'] ? 'bad' : '' }}">
            <div class="lm-kpi-label">Nodes online</div>
            <div class="lm-kpi-value"><span id="lmNodesOnline">{{ $t['nodes_online'] }}</span><small> / {{ $t['nodes'] }}</small></div>
            <div class="lm-kpi-sub">Wings daemon connectivity</div>
        </div>
        <div class="lm-kpi {{ $t['servers_running'] < $t['servers'] ? 'warn' : '' }}">
            <div class="lm-kpi-label">Servers running</div>
            <div class="lm-kpi-value"><span id="lmServersRunning">{{ $t['servers_running'] }}</span><small> / {{ $t['servers'] }}</small></div>
            <div class="lm-kpi-sub">Live container state</div>
        </div>
        <div class="lm-kpi">
            <div class="lm-kpi-label">Aggregate CPU</div>
            <div class="lm-kpi-value"><span id="lmCpu">{{ number_format($t['cpu_absolute'], 1) }}</span><small> %</small></div>
            <div class="lm-kpi-sub">All running containers</div>
        </div>
        <div class="lm-kpi">
            <div class="lm-kpi-label">Container RAM</div>
            <div class="lm-kpi-value" id="lmRam">{{ $toolbar::bytes($t['memory_bytes']) }}</div>
            <div class="lm-kpi-sub">Working set across nodes</div>
        </div>
        <div class="lm-kpi">
            <div class="lm-kpi-label">Container disk</div>
            <div class="lm-kpi-value" id="lmDisk">{{ $toolbar::bytes($t['disk_bytes']) }}</div>
            <div class="lm-kpi-sub">Visible volume usage</div>
        </div>
    </div>

    <div id="lmNodes">
        @forelse ($overview['nodes'] as $node)
            @php
                $host = $node['host'];
                $cpu = $host ? (float) $host['cpu']['percent'] : null;
                $mem = $host ? (float) $host['memory']['percent'] : null;
                $disk = $host ? (float) $host['disk']['percent'] : null;
                $worst = $host ? max($cpu, $mem, $disk) : 0;
            @endphp
            <section class="lm-node" data-node-id="{{ $node['id'] }}" data-node-name="{{ strtolower($node['name']) }}">
                <header class="lm-node-head">
                    <h3><a href="{{ route('admin.nodes.view', $node['id']) }}" style="color:inherit;">{{ $node['name'] }}</a></h3>
                    <span class="lm-node-loc">{{ $node['location'] ?: 'no location' }}</span>
                    <span class="lm-pill js-node-pill {{ $node['online'] ? 'ok' : 'bad' }}">{{ $node['online'] ? 'online' : 'offline' }}</span>
                    @if ($node['maintenance'])
                        <span class="lm-pill warn">maintenance</span>
                    @endif
                    @if ($host && $worst >= 85)
                        <span class="lm-pill warn">high load</span>
                    @endif
                    <span class="lm-mono">{{ $node['fqdn'] }} · Wings {{ $node['wings_version'] ?: 'unknown' }}</span>
                </header>
                <div class="lm-body">
                    <div class="lm-gauges">
                        <div>
                            <div class="lm-gauge-label">Host CPU <b class="js-cpu">{{ $host ? number_format($cpu, 1) : '—' }}<small style="font-size:10px;color:#68766c;">%</small></b></div>
                            <div class="lm-bar js-cpu-bar {{ $cpu !== null && $cpu >= 90 ? 'hot' : ($cpu !== null && $cpu >= 70 ? 'warm' : '') }}"><span style="width:{{ $cpu !== null ? min(100, $cpu) : 0 }}%"></span></div>
                            <div class="lm-gauge-sub js-load">Load {{ $host ? $host['cpu']['load']['one'] : '—' }} · {{ $host ? $host['cpu']['count'] : '—' }} cores</div>
                        </div>
                        <div>
                            <div class="lm-gauge-label">Host RAM <b class="js-mem">{{ $host ? number_format($mem, 1) : '—' }}<small style="font-size:10px;color:#68766c;">%</small></b></div>
                            <div class="lm-bar js-mem-bar {{ $mem !== null && $mem >= 90 ? 'hot' : ($mem !== null && $mem >= 75 ? 'warm' : '') }}"><span style="width:{{ $mem !== null ? min(100, $mem) : 0 }}%"></span></div>
                            <div class="lm-gauge-sub js-mem-sub">{{ $host ? $toolbar::bytes($host['memory']['used_bytes']) . ' / ' . $toolbar::bytes($host['memory']['total_bytes']) : 'Host metrics unavailable' }}</div>
                        </div>
                        <div>
                            <div class="lm-gauge-label">Host disk <b class="js-disk">{{ $host ? number_format($disk, 1) : '—' }}<small style="font-size:10px;color:#68766c;">%</small></b></div>
                            <div class="lm-bar js-disk-bar {{ $disk !== null && $disk >= 90 ? 'hot' : ($disk !== null && $disk >= 75 ? 'warm' : '') }}"><span style="width:{{ $disk !== null ? min(100, $disk) : 0 }}%"></span></div>
                            <div class="lm-gauge-sub js-disk-sub">{{ $host ? $toolbar::bytes($host['disk']['free_bytes']) . ' free' : 'Remote node' }}</div>
                        </div>
                        <div>
                            <div class="lm-gauge-label">Containers <b class="js-running">{{ $node['totals']['running'] }}<small style="font-size:10px;color:#68766c;"> / {{ $node['totals']['servers'] }}</small></b></div>
                            <div class="lm-bar {{ $node['totals']['servers'] > 0 && $node['totals']['running'] < $node['totals']['servers'] ? 'warm' : '' }}">
                                <span style="width:{{ $node['totals']['servers'] > 0 ? round(100 * $node['totals']['running'] / $node['totals']['servers']) : 0 }}%"></span>
                            </div>
                            <div class="lm-gauge-sub js-container-sub">CPU {{ number_format($node['totals']['cpu_absolute'], 1) }}% · {{ $toolbar::bytes($node['totals']['memory_bytes']) }}</div>
                        </div>
                    </div>

                    @if (count($node['servers']))
                        <div class="table-responsive lm-table-wrap">
                            <table class="lm-table">
                                <thead>
                                    <tr>
                                        <th>Server</th>
                                        <th>State</th>
                                        <th>Address</th>
                                        <th>CPU</th>
                                        <th>RAM</th>
                                        <th>Disk</th>
                                        <th>Uptime</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($node['servers'] as $server)
                                        <tr data-server-id="{{ $server['id'] }}" data-server-name="{{ strtolower($server['name']) }}">
                                            <td><a href="{{ route('admin.servers.view', $server['id']) }}">{{ $server['name'] }}</a></td>
                                            <td><span class="lm-pill js-server-state {{ $server['state'] === 'running' ? 'ok' : ($server['state'] === 'offline' ? 'bad' : 'warn') }}">{{ $server['state'] }}</span></td>
                                            <td class="num">{{ $server['allocation'] ?: '—' }}</td>
                                            <td class="num js-server-cpu">{{ number_format($server['cpu_absolute'], 1) }}%</td>
                                            <td class="num js-server-ram">{{ $toolbar::bytes($server['memory_bytes']) }}</td>
                                            <td class="num js-server-disk">{{ $toolbar::bytes($server['disk_bytes']) }}</td>
                                            <td class="num js-server-uptime">{{ $server['uptime'] > 0 ? gmdate('H:i:s', $server['uptime']) : '—' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <p class="text-muted small" style="margin:14px 0 0;">No servers reported by this node.</p>
                    @endif
                </div>
            </section>
        @empty
            <div class="lm-empty">No nodes are configured yet. Add one under <a href="{{ route('admin.nodes') }}">Nodes</a>.</div>
        @endforelse
    </div>

    <p class="text-muted small" style="margin-top:4px;">
        Auto-refreshing every 5 seconds. Remote nodes only expose Wings container data; host CPU/RAM/disk is shown when the node metrics helper is installed.
    </p>
@endsection

@section('footer-scripts')
    @parent
    <script>
        (function () {
            var endpoint = '{{ route('admin.monitor.data') }}';
            var units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
            var timer = null;
            var live = true;

            function bytes(value) {
                var index = 0;
                value = Number(value) || 0;
                while (value >= 1024 && index < units.length - 1) { value /= 1024; index++; }
                return (index === 0 ? Math.round(value) : value.toFixed(1)) + ' ' + units[index];
            }

            function barClass(percent) {
                if (percent >= 90) return 'hot';
                if (percent >= 70) return 'warm';
                return '';
            }

            function setBar(element, percent, warmAt, hotAt) {
                element.removeClass('warm hot');
                if (percent === null) { element.find('span').css('width', '0%'); return; }
                if (percent >= hotAt) element.addClass('hot');
                else if (percent >= warmAt) element.addClass('warm');
                element.find('span').css('width', Math.min(100, percent) + '%');
            }

            function render(data) {
                if (!data || !data.nodes) return;
                var totals = data.totals || {};

                $('#lmNodesOnline').text(totals.nodes_online);
                $('#lmServersRunning').text(totals.servers_running);
                $('#lmCpu').text(Number(totals.cpu_absolute || 0).toFixed(1));
                $('#lmRam').text(bytes(totals.memory_bytes));
                $('#lmDisk').text(bytes(totals.disk_bytes));
                $('#lmUpdated').text(new Date().toLocaleTimeString());

                data.nodes.forEach(function (node) {
                    var box = $('.lm-node[data-node-id="' + node.id + '"]');
                    if (!box.length) return;
                    var host = node.host || null;

                    box.find('.js-node-pill')
                        .toggleClass('ok', !!node.online)
                        .toggleClass('bad', !node.online)
                        .text(node.online ? 'online' : 'offline');

                    if (host) {
                        var cpu = Number(host.cpu.percent) || 0;
                        var mem = Number(host.memory.percent) || 0;
                        var disk = Number(host.disk.percent) || 0;

                        box.find('.js-cpu').html(cpu.toFixed(1) + '<small style="font-size:10px;color:#68766c;">%</small>');
                        setBar(box.find('.js-cpu-bar'), cpu, 70, 90);
                        box.find('.js-load').text('Load ' + host.cpu.load.one + ' · ' + host.cpu.count + ' cores');

                        box.find('.js-mem').html(mem.toFixed(1) + '<small style="font-size:10px;color:#68766c;">%</small>');
                        setBar(box.find('.js-mem-bar'), mem, 75, 90);
                        box.find('.js-mem-sub').text(bytes(host.memory.used_bytes) + ' / ' + bytes(host.memory.total_bytes));

                        box.find('.js-disk').html(disk.toFixed(1) + '<small style="font-size:10px;color:#68766c;">%</small>');
                        setBar(box.find('.js-disk-bar'), disk, 75, 90);
                        box.find('.js-disk-sub').text(bytes(host.disk.free_bytes) + ' free');
                    }

                    box.find('.js-running').html(node.totals.running + '<small style="font-size:10px;color:#68766c;"> / ' + node.totals.servers + '</small>');
                    box.find('.js-container-sub').text('CPU ' + Number(node.totals.cpu_absolute).toFixed(1) + '% · ' + bytes(node.totals.memory_bytes));

                    (node.servers || []).forEach(function (server) {
                        var row = box.find('tr[data-server-id="' + server.id + '"]');
                        if (!row.length) return;
                        row.find('.js-server-state')
                            .removeClass('ok bad warn')
                            .addClass(server.state === 'running' ? 'ok' : (server.state === 'offline' ? 'bad' : 'warn'))
                            .text(server.state);
                        row.find('.js-server-cpu').text(Number(server.cpu_absolute).toFixed(1) + '%');
                        row.find('.js-server-ram').text(bytes(server.memory_bytes));
                        row.find('.js-server-disk').text(bytes(server.disk_bytes));
                        row.find('.js-server-uptime').text(server.uptime > 0 ? new Date(server.uptime * 1000).toISOString().substr(11, 8) : '—');
                    });
                });

                applyFilter();
            }

            function applyFilter() {
                var query = ($('#lmFilter').val() || '').toLowerCase().trim();
                $('.lm-node').each(function () {
                    var node = $(this);
                    var nodeMatch = !query || (node.data('node-name') || '').indexOf(query) !== -1;
                    var rows = node.find('tbody tr');
                    var visibleRows = 0;

                    rows.each(function () {
                        var row = $(this);
                        var match = !query || nodeMatch || (row.data('server-name') || '').indexOf(query) !== -1;
                        row.toggleClass('lm-hidden', !match);
                        if (match) visibleRows++;
                    });

                    node.toggleClass('lm-hidden', !nodeMatch && visibleRows === 0);
                });
            }

            function refresh() {
                if (!live) return;
                $.getJSON(endpoint).done(render);
            }

            $('#lmFilter').on('input', applyFilter);
            $('#lmPause').on('click', function () {
                live = !live;
                $(this).html(live ? '<i class="fa fa-pause"></i> Pause' : '<i class="fa fa-play"></i> Resume')
                    .toggleClass('btn-default', live)
                    .toggleClass('btn-success', !live);
                if (live) refresh();
            });

            timer = setInterval(refresh, 5000);
        })();
    </script>
@endsection
