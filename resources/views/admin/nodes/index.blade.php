@extends('layouts.admin')

@section('title')
    Nodes
@endsection

@section('content-header')
    <h1>Nodes<small>Host capacity, live health and Wings connectivity.</small></h1>
    <ol class="breadcrumb">
        <li><a href="{{ route('admin.index') }}">Admin</a></li>
        <li class="active">Nodes</li>
    </ol>
@endsection

@section('content')
    <style>
        .node-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(310px, 1fr)); gap: 14px; }
        .node-card { position: relative; border: 1px solid rgba(255,255,255,.08); background: #08110c; overflow: hidden; }
        .node-card:before { content: ''; position: absolute; inset: 0 auto 0 0; width: 2px; background: #8ce600; }
        .node-card.offline:before { background: #ef4444; }
        .node-card-head { display: flex; align-items: flex-start; gap: 10px; padding: 15px 16px 12px 18px; border-bottom: 1px solid rgba(255,255,255,.06); }
        .node-card-head h3 { margin: 0 0 2px; font-size: 17px; }
        .node-card-head h3 a { color: #f4f8f5; }
        .node-meta { font-size: 10px; color: #718076; letter-spacing: .04em; }
        .node-pill { margin-left: auto; border: 1px solid rgba(255,255,255,.12); padding: 2px 7px; font-size: 9px; font-weight: 700; text-transform: uppercase; letter-spacing: .12em; white-space: nowrap; }
        .node-pill.ok { border-color: rgba(140,230,0,.35); color: #b6f36a; background: rgba(140,230,0,.08); }
        .node-pill.bad { border-color: rgba(239,68,68,.35); color: #fca5a5; background: rgba(239,68,68,.08); }
        .node-stats { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; padding: 14px 16px 16px 18px; }
        .node-stat-label { font-size: 8px; letter-spacing: .16em; text-transform: uppercase; color: #718076; font-weight: 700; }
        .node-stat-value { margin-top: 4px; font-size: 14px; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; color: #d7e3da; }
        .node-bar { height: 4px; margin-top: 6px; background: rgba(255,255,255,.06); }
        .node-bar > span { display: block; height: 100%; background: #8ce600; }
        .node-bar.warm > span { background: #fbbf24; }
        .node-bar.hot > span { background: #ef4444; }
        .node-foot { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; padding: 10px 16px 10px 18px; border-top: 1px solid rgba(255,255,255,.06); font-size: 10px; color: #7b8a80; }
        .node-foot a { margin-left: auto; color: #b6f36a; font-weight: 600; }
    </style>

    <div class="row">
        <div class="col-md-3 col-sm-6">
            <div class="small-box bg-green">
                <div class="inner"><h3 id="sumNodes">{{ $totals['nodes_online'] }}<sup style="font-size:16px;">/{{ $totals['nodes'] }}</sup></h3><p>Nodes online</p></div>
                <div class="icon"><i class="fa fa-sitemap"></i></div>
            </div>
        </div>
        <div class="col-md-3 col-sm-6">
            <div class="small-box bg-aqua">
                <div class="inner"><h3 id="sumServers">{{ $totals['servers_running'] }}<sup style="font-size:16px;">/{{ $totals['servers'] }}</sup></h3><p>Servers running</p></div>
                <div class="icon"><i class="fa fa-server"></i></div>
            </div>
        </div>
        <div class="col-md-3 col-sm-6">
            <div class="small-box bg-yellow">
                <div class="inner"><h3 id="sumCpu">{{ number_format($totals['cpu_absolute'], 1) }}%</h3><p>Aggregate CPU</p></div>
                <div class="icon"><i class="fa fa-microchip"></i></div>
            </div>
        </div>
        <div class="col-md-3 col-sm-6">
            <div class="small-box bg-purple">
                <div class="inner"><h3 id="sumMem">{{ \Pterodactyl\Services\Nodes\NodeMetricsService::bytes($totals['memory_bytes']) }}</h3><p>Container RAM</p></div>
                <div class="icon"><i class="fa fa-memory"></i></div>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-xs-12">
            <div class="box box-solid box-warning">
                <div class="box-header with-border">
                    <h3 class="box-title"><i class="fa fa-bolt"></i> One-Click Wings Node</h3>
                </div>
                <div class="box-body">
                    <p class="text-muted" style="margin-bottom:10px;">
                        Create a node for this machine (if one does not exist), add default allocations,
                        then install Docker + Wings and start the daemon automatically.
                    </p>
                    <button type="button" id="autoSetupBtn" class="btn btn-warning">
                        <i class="fa fa-rocket"></i> Create local node &amp; install Wings
                    </button>
                    <div id="autoSetupStatus" class="callout callout-info" style="display:none;margin-top:12px;margin-bottom:0;"></div>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-xs-12">
            <div class="box box-primary">
                <div class="box-header with-border">
                    <h3 class="box-title">Node Fleet <span class="label label-success" style="font-size:9px;letter-spacing:.1em;">LIVE · 5s</span></h3>
                    <div class="box-tools">
                        <form action="{{ route('admin.nodes') }}" method="GET">
                            <div class="input-group input-group-sm" style="width:260px;">
                                <input type="text" name="filter[name]" class="form-control pull-right" value="{{ request()->input('filter.name') }}" placeholder="Search nodes">
                                <div class="input-group-btn">
                                    <button type="submit" class="btn btn-default"><i class="fa fa-search"></i></button>
                                    <a href="{{ route('admin.nodes.new') }}" class="btn btn-sm btn-primary">Create New</a>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
                <div class="box-body">
                    <div class="node-grid">
                        @forelse ($nodes as $node)
                            @php($liveNode = $live->get($node->id))
                            @php($host = $liveNode['host'] ?? null)
                            @php($online = (bool) ($liveNode['online'] ?? false))
                            <div class="node-card {{ $online ? '' : 'offline' }}" data-node-id="{{ $node->id }}">
                                <div class="node-card-head">
                                    <div>
                                        <h3><a href="{{ route('admin.nodes.view', $node->id) }}">{{ $node->name }}</a></h3>
                                        <div class="node-meta">
                                            {{ $node->location?->short }} · {{ $node->fqdn }}:{{ $node->daemonListen }}
                                            @if ($node->maintenance_mode)
                                                · <span class="text-yellow">maintenance</span>
                                            @endif
                                        </div>
                                    </div>
                                    <span class="node-pill {{ $online ? 'ok' : 'bad' }}">{{ $online ? 'online' : 'offline' }}</span>
                                </div>
                                <div class="node-stats">
                                    <div>
                                        <div class="node-stat-label">Host CPU</div>
                                        <div class="node-stat-value" data-live="cpu">{{ $host ? number_format($host['cpu']['percent'], 1) . '%' : '—' }}</div>
                                        <div class="node-bar {{ $host && $host['cpu']['percent'] >= 90 ? 'hot' : ($host && $host['cpu']['percent'] >= 70 ? 'warm' : '') }}" data-live-bar="cpu">
                                            <span style="width: {{ $host ? min(100, $host['cpu']['percent']) : 0 }}%"></span>
                                        </div>
                                    </div>
                                    <div>
                                        <div class="node-stat-label">Host RAM</div>
                                        <div class="node-stat-value" data-live="memory">{{ $host ? number_format($host['memory']['percent'], 1) . '%' : '—' }}</div>
                                        <div class="node-bar {{ $host && $host['memory']['percent'] >= 90 ? 'hot' : ($host && $host['memory']['percent'] >= 75 ? 'warm' : '') }}" data-live-bar="memory">
                                            <span style="width: {{ $host ? min(100, $host['memory']['percent']) : 0 }}%"></span>
                                        </div>
                                    </div>
                                    <div>
                                        <div class="node-stat-label">Host disk</div>
                                        <div class="node-stat-value" data-live="disk">{{ $host ? number_format($host['disk']['percent'], 1) . '%' : '—' }}</div>
                                        <div class="node-bar {{ $host && $host['disk']['percent'] >= 90 ? 'hot' : ($host && $host['disk']['percent'] >= 75 ? 'warm' : '') }}" data-live-bar="disk">
                                            <span style="width: {{ $host ? min(100, $host['disk']['percent']) : 0 }}%"></span>
                                        </div>
                                    </div>
                                </div>
                                <div class="node-foot">
                                    <span><i class="fa fa-server"></i> <span data-live="servers">{{ $node->servers_count }}</span> server{{ $node->servers_count === 1 ? '' : 's' }}</span>
                                    <span><i class="fa fa-microchip"></i> <span data-live="containers-cpu">{{ number_format((float) ($liveNode['totals']['cpu_absolute'] ?? 0), 1) }}%</span></span>
                                    <span><i class="fa fa-hdd-o"></i> <span data-live="containers-disk">{{ \Pterodactyl\Services\Nodes\NodeMetricsService::bytes((int) ($liveNode['totals']['disk_bytes'] ?? 0)) }}</span></span>
                                    <span data-live="load">@if ($host)Load {{ $host['cpu']['load']['one'] }}@endif</span>
                                    <a href="{{ route('admin.nodes.view', $node->id) }}">Manage →</a>
                                </div>
                            </div>
                        @empty
                            <p class="text-muted">No nodes matched your search.</p>
                        @endforelse
                    </div>
                </div>
                @if ($nodes->hasPages())
                    <div class="box-footer with-border">
                        <div class="col-md-12 text-center">{!! $nodes->appends(['filter' => Request::input('filter')])->render() !!}</div>
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection

@section('footer-scripts')
    @parent
    <script>
        $('#autoSetupBtn').on('click', function () {
            var btn = $(this).prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Working…');
            var status = $('#autoSetupStatus').removeClass('callout-info callout-success callout-danger')
                .addClass('callout-info')
                .text('Creating the node and queueing the Wings install…')
                .show();

            $.ajax({
                method: 'POST',
                url: '{{ route('admin.nodes.auto-setup') }}',
                headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                dataType: 'json',
            }).done(function (data) {
                status.removeClass('callout-info').addClass('callout-success')
                    .text('Node #' + data.node_id + ' is ready. Redirecting to the install progress…');
                window.location = data.node_url + '?deploy=' + encodeURIComponent(data.request_id);
            }).fail(function (xhr) {
                var message = (xhr.responseJSON && xhr.responseJSON.error) || ('HTTP ' + xhr.status);
                status.removeClass('callout-info').addClass('callout-danger').text(message);
                btn.prop('disabled', false).html('<i class="fa fa-rocket"></i> Create local node &amp; install Wings');
            });
        });
    </script>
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

            function refresh() {
                $.getJSON(endpoint).done(function (data) {
                    if (!data || !data.nodes) return;

                    data.nodes.forEach(function (node) {
                        var card = $('.node-card[data-node-id="' + node.id + '"]');
                        if (!card.length) return;

                        var host = node.host || null;
                        ['cpu', 'memory', 'disk'].forEach(function (key) {
                            var value = host ? Number(host[key].percent) : null;
                            card.find('[data-live="' + key + '"]').text(value === null ? '—' : value.toFixed(1) + '%');

                            var bar = card.find('[data-live-bar="' + key + '"]');
                            bar.find('span').css('width', (value === null ? 0 : Math.min(100, value)) + '%');
                            bar.removeClass('hot warm');
                            if (value !== null && value >= 90) bar.addClass('hot');
                            else if (value !== null && value >= 75) bar.addClass('warm');
                        });

                        card.find('[data-live="servers"]').text(node.totals.servers);
                        card.find('[data-live="containers-cpu"]').text(Number(node.totals.cpu_absolute).toFixed(1) + '%');
                        card.find('[data-live="containers-disk"]').text(bytes(node.totals.disk_bytes));
                        card.find('[data-live="load"]').text(host ? 'Load ' + host.cpu.load.one : '');
                        card.toggleClass('offline', !node.online);
                        card.find('.node-pill').first()
                            .toggleClass('ok', node.online)
                            .toggleClass('bad', !node.online)
                            .text(node.online ? 'online' : 'offline');
                    });

                    if (data.totals) {
                        $('#sumNodes').html(data.totals.nodes_online + '<sup style="font-size:16px;">/' + data.totals.nodes + '</sup>');
                        $('#sumServers').html(data.totals.servers_running + '<sup style="font-size:16px;">/' + data.totals.servers + '</sup>');
                        $('#sumCpu').text(Number(data.totals.cpu_absolute).toFixed(1) + '%');
                        $('#sumMem').text(bytes(data.totals.memory_bytes));
                    }
                });
            }

            setInterval(refresh, 5000);
        })();
    </script>
@endsection
