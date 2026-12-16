@extends('layouts.admin')

@section('title')
    Servers
@endsection

@section('content-header')
    <h1>Servers<small>Every unit in the fleet with live load and state.</small></h1>
    <ol class="breadcrumb">
        <li><a href="{{ route('admin.index') }}">Admin</a></li>
        <li class="active">Servers</li>
    </ol>
@endsection

@section('content')
    <style>
        .fleet-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(330px, 1fr)); gap: 14px; }
        .fleet-card { position: relative; border: 1px solid rgba(255,255,255,.08); background: #08110c; overflow: hidden; }
        .fleet-card:before { content: ''; position: absolute; inset: 0 auto 0 0; width: 2px; background: #8ce600; }
        .fleet-card.offline:before { background: #ef4444; }
        .fleet-card.installing:before { background: #fbbf24; }
        .fleet-head { display: flex; gap: 10px; padding: 14px 15px 11px 17px; border-bottom: 1px solid rgba(255,255,255,.06); }
        .fleet-head h3 { margin: 0 0 2px; font-size: 16px; }
        .fleet-head h3 a { color: #f4f8f5; }
        .fleet-meta { font-size: 10px; color: #718076; }
        .fleet-pill { margin-left: auto; align-self: flex-start; border: 1px solid rgba(255,255,255,.12); padding: 2px 7px; font-size: 8px; font-weight: 700; text-transform: uppercase; letter-spacing: .12em; white-space: nowrap; }
        .fleet-pill.ok { border-color: rgba(140,230,0,.35); color: #b6f36a; background: rgba(140,230,0,.08); }
        .fleet-pill.bad { border-color: rgba(239,68,68,.35); color: #fca5a5; background: rgba(239,68,68,.08); }
        .fleet-pill.warn { border-color: rgba(251,191,36,.35); color: #fcd34d; background: rgba(251,191,36,.08); }
        .fleet-stats { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; padding: 13px 15px 14px 17px; }
        .fleet-label { font-size: 8px; letter-spacing: .16em; text-transform: uppercase; color: #718076; font-weight: 700; }
        .fleet-value { margin-top: 3px; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 13px; color: #d7e3da; }
        .fleet-bar { height: 4px; margin-top: 6px; background: rgba(255,255,255,.06); }
        .fleet-bar > span { display: block; height: 100%; background: #8ce600; }
        .fleet-bar.warm > span { background: #fbbf24; }
        .fleet-bar.hot > span { background: #ef4444; }
        .fleet-foot { display: flex; align-items: center; gap: 10px; padding: 9px 15px 9px 17px; border-top: 1px solid rgba(255,255,255,.06); font-size: 10px; color: #7b8a80; }
        .fleet-foot a { color: #b6f36a; }
        .fleet-foot .right { margin-left: auto; display: flex; gap: 8px; }
    </style>

    <div class="row">
        <div class="col-md-3 col-sm-6">
            <div class="small-box bg-green"><div class="inner"><h3 id="fleetServers">{{ $totals['servers'] }}</h3><p>Total servers</p></div><div class="icon"><i class="fa fa-server"></i></div></div>
        </div>
        <div class="col-md-3 col-sm-6">
            <div class="small-box bg-aqua"><div class="inner"><h3 id="fleetRunning">{{ $totals['servers_running'] }}</h3><p>Running now</p></div><div class="icon"><i class="fa fa-play"></i></div></div>
        </div>
        <div class="col-md-3 col-sm-6">
            <div class="small-box bg-yellow"><div class="inner"><h3 id="fleetCpu">{{ number_format($totals['cpu_absolute'], 1) }}%</h3><p>Fleet CPU</p></div><div class="icon"><i class="fa fa-microchip"></i></div></div>
        </div>
        <div class="col-md-3 col-sm-6">
            <div class="small-box bg-purple"><div class="inner"><h3 id="fleetMem">{{ \Pterodactyl\Services\Nodes\NodeMetricsService::bytes($totals['memory_bytes']) }}</h3><p>Fleet RAM</p></div><div class="icon"><i class="fa fa-memory"></i></div></div>
        </div>
    </div>

    <div class="row">
        <div class="col-xs-12">
            <div class="box box-primary">
                <div class="box-header with-border">
                    <h3 class="box-title">Fleet <span class="label label-success" style="font-size:9px;letter-spacing:.1em;">LIVE · 5s</span></h3>
                    <div class="box-tools">
                        <form action="{{ route('admin.servers') }}" method="GET">
                            <div class="input-group input-group-sm" style="width:300px;">
                                <input type="text" name="filter[*]" class="form-control pull-right" value="{{ request()->input()['filter']['*'] ?? '' }}" placeholder="Search servers">
                                <div class="input-group-btn">
                                    <button type="submit" class="btn btn-default"><i class="fa fa-search"></i></button>
                                    <a href="{{ route('admin.servers.new') }}" class="btn btn-sm btn-primary">Create New</a>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
                <div class="box-body">
                    <div class="fleet-grid">
                        @forelse ($servers as $server)
                            @php($stats = $live->get($server->uuid))
                            @php($state = $stats['state'] ?? ($server->isSuspended() ? 'suspended' : ($server->isInstalled() ? 'offline' : 'installing')))
                            @php($cpu = (float) ($stats['cpu_absolute'] ?? 0))
                            @php($memory = (int) ($stats['memory_bytes'] ?? 0))
                            @php($disk = (int) ($stats['disk_bytes'] ?? 0))
                            @php($memoryLimit = (int) ($stats['memory_limit_bytes'] ?? 0))
                            @php($memoryPercent = $memoryLimit > 0 ? min(100, $memory / $memoryLimit * 100) : 0)
                            <div class="fleet-card {{ $state === 'running' ? '' : ($state === 'installing' ? 'installing' : 'offline') }}" data-server-uuid="{{ $server->uuid }}" data-memory-limit="{{ $memoryLimit }}" data-disk-limit="{{ (int) $server->disk * 1024 * 1024 }}">
                                <div class="fleet-head">
                                    <div>
                                        <h3><a href="{{ route('admin.servers.view', $server->id) }}">{{ $server->name }}</a></h3>
                                        <div class="fleet-meta">
                                            {{ $server->user?->username }} · {{ $server->node?->name }} ·
                                            {{ $server->allocation ? (($server->allocation->alias ?: $server->allocation->ip) . ':' . $server->allocation->port) : 'no allocation' }}
                                        </div>
                                    </div>
                                    <span class="fleet-pill {{ $state === 'running' ? 'ok' : ($state === 'installing' ? 'warn' : 'bad') }}" data-live="state">{{ $state }}</span>
                                </div>
                                <div class="fleet-stats">
                                    <div>
                                        <div class="fleet-label">CPU</div>
                                        <div class="fleet-value" data-live="cpu">{{ $stats ? number_format($cpu, 1) . '%' : '—' }}</div>
                                        <div class="fleet-bar {{ $cpu >= 90 ? 'hot' : ($cpu >= 70 ? 'warm' : '') }}" data-live-bar="cpu"><span style="width: {{ min(100, $cpu) }}%"></span></div>
                                    </div>
                                    <div>
                                        <div class="fleet-label">RAM</div>
                                        <div class="fleet-value" data-live="memory">{{ $stats ? \Pterodactyl\Services\Nodes\NodeMetricsService::bytes($memory) : '—' }}</div>
                                        <div class="fleet-bar {{ $memoryPercent >= 90 ? 'hot' : ($memoryPercent >= 75 ? 'warm' : '') }}" data-live-bar="memory"><span style="width: {{ $memoryPercent }}%"></span></div>
                                    </div>
                                    <div>
                                        <div class="fleet-label">Disk</div>
                                        <div class="fleet-value" data-live="disk">{{ $stats ? \Pterodactyl\Services\Nodes\NodeMetricsService::bytes($disk) : '—' }}</div>
                                        <div class="fleet-bar" data-live-bar="disk"><span style="width: {{ $server->disk > 0 ? min(100, $disk / ($server->disk * 1024 * 1024) * 100) : 0 }}%"></span></div>
                                    </div>
                                </div>
                                <div class="fleet-foot">
                                    <span data-live="uptime"><i class="fa fa-clock-o"></i> {{ $stats && $stats['uptime'] > 0 ? gmdate('H:i:s', $stats['uptime']) : 'offline' }}</span>
                                    <span><i class="fa fa-star"></i> {{ $server->uuidShort }}</span>
                                    <div class="right">
                                        <a href="/server/{{ $server->uuidShort }}" target="_blank" title="Open console"><i class="fa fa-terminal"></i></a>
                                        <a href="{{ route('admin.servers.view', $server->id) }}" title="Manage"><i class="fa fa-wrench"></i></a>
                                    </div>
                                </div>
                            </div>
                        @empty
                            <p class="text-muted">No servers matched your search.</p>
                        @endforelse
                    </div>
                </div>
                @if ($servers->hasPages())
                    <div class="box-footer with-border">
                        <div class="col-md-12 text-center">{!! $servers->appends(['filter' => Request::input('filter')])->render() !!}</div>
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection

@section('footer-scripts')
    @parent
    <script>
        (function () {
            var endpoint = '{{ route('admin.monitor.data') }}';

            function bytes(value) {
                var units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
                var index = 0;
                value = Number(value) || 0;
                while (value >= 1024 && index < units.length - 1) {
                    value = value / 1024;
                    index++;
                }
                return (index === 0 ? value : value.toFixed(1)) + ' ' + units[index];
            }

            function uptime(seconds) {
                seconds = Number(seconds) || 0;
                if (seconds <= 0) return 'offline';
                var h = Math.floor(seconds / 3600);
                var m = Math.floor((seconds % 3600) / 60);
                var s = Math.floor(seconds % 60);
                return ('0' + h).slice(-2) + ':' + ('0' + m).slice(-2) + ':' + ('0' + s).slice(-2);
            }

            function refresh() {
                $.getJSON(endpoint).done(function (data) {
                    if (!data || !data.nodes) return;

                    var live = {};
                    data.nodes.forEach(function (node) {
                        (node.servers || []).forEach(function (server) {
                            live[server.uuid] = server;
                        });
                    });

                    $('.fleet-card[data-server-uuid]').each(function () {
                        var card = $(this);
                        var stats = live[card.attr('data-server-uuid')];
                        if (!stats) return;

                        var cpu = Number(stats.cpu_absolute) || 0;
                        var memory = Number(stats.memory_bytes) || 0;
                        var disk = Number(stats.disk_bytes) || 0;
                        var memoryLimit = Number(card.attr('data-memory-limit')) || Number(stats.memory_limit_bytes) || 0;
                        var diskLimit = Number(card.attr('data-disk-limit')) || 0;
                        var memoryPercent = memoryLimit > 0 ? Math.min(100, (memory / memoryLimit) * 100) : 0;
                        var diskPercent = diskLimit > 0 ? Math.min(100, (disk / diskLimit) * 100) : 0;

                        card.find('[data-live="cpu"]').text(cpu.toFixed(1) + '%');
                        card.find('[data-live="memory"]').text(bytes(memory));
                        card.find('[data-live="disk"]').text(bytes(disk));
                        card.find('[data-live="uptime"]').html('<i class="fa fa-clock-o"></i> ' + uptime(stats.uptime));

                        [['cpu', cpu], ['memory', memoryPercent], ['disk', diskPercent]].forEach(function (pair) {
                            var bar = card.find('[data-live-bar="' + pair[0] + '"]');
                            bar.find('span').css('width', pair[1] + '%');
                            bar.removeClass('hot warm');
                            if (pair[1] >= 90) bar.addClass('hot');
                            else if (pair[1] >= 75) bar.addClass('warm');
                        });

                        var state = stats.state || 'offline';
                        card.removeClass('offline installing');
                        if (state !== 'running') card.addClass(state === 'installing' ? 'installing' : 'offline');

                        card.find('[data-live="state"]')
                            .removeClass('ok warn bad')
                            .addClass(state === 'running' ? 'ok' : (state === 'installing' ? 'warn' : 'bad'))
                            .text(state);
                    });

                    if (data.totals) {
                        $('#fleetServers').text(data.totals.servers);
                        $('#fleetRunning').text(data.totals.servers_running);
                        $('#fleetCpu').text(Number(data.totals.cpu_absolute).toFixed(1) + '%');
                        $('#fleetMem').text(bytes(data.totals.memory_bytes));
                    }
                });
            }

            setInterval(refresh, 5000);
        })();
    </script>
@endsection
