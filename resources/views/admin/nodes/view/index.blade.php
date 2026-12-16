@extends('layouts.admin')

@section('title')
    {{ $node->name }}
@endsection

@section('content-header')
    <h1>{{ $node->name }}<small>A quick overview of your node.</small></h1>
    <ol class="breadcrumb">
        <li><a href="{{ route('admin.index') }}">Admin</a></li>
        <li><a href="{{ route('admin.nodes') }}">Nodes</a></li>
        <li class="active">{{ $node->name }}</li>
    </ol>
@endsection

@section('content')
<div class="row">
    <div class="col-xs-12">
        <div class="nav-tabs-custom nav-tabs-floating">
            <ul class="nav nav-tabs">
                <li class="active"><a href="{{ route('admin.nodes.view', $node->id) }}">About</a></li>
                <li><a href="{{ route('admin.nodes.view.settings', $node->id) }}">Settings</a></li>
                <li><a href="{{ route('admin.nodes.view.configuration', $node->id) }}">Configuration</a></li>
                <li><a href="{{ route('admin.nodes.view.allocation', $node->id) }}">Allocation</a></li>
                <li><a href="{{ route('admin.nodes.view.servers', $node->id) }}">Servers</a></li>
            </ul>
        </div>
    </div>
</div>
@php($live = $live ?? [])
@php($host = $live['host'] ?? null)
@php($containers = $live['totals'] ?? ['servers' => 0, 'running' => 0, 'cpu_absolute' => 0, 'memory_bytes' => 0, 'disk_bytes' => 0])
<div class="row">
    <div class="col-xs-12">
        <div class="box box-success" id="nodeLive" data-node-id="{{ $node->id }}">
            <div class="box-header with-border">
                <h3 class="box-title">
                    Live health
                    <span class="label label-success" style="font-size:9px;letter-spacing:.1em;">LIVE · 5s</span>
                </h3>
                <div class="box-tools">
                    <span id="nlState" class="label {{ ($live['online'] ?? false) ? 'label-success' : 'label-danger' }}">{{ ($live['online'] ?? false) ? 'online' : 'offline' }}</span>
                    <span id="nlUpdated" class="text-muted small" style="margin-left:8px;">{{ date('H:i:s', $generatedAt ?? time()) }}</span>
                </div>
            </div>
            <div class="box-body">
                <div class="row">
                    <div class="col-md-3 col-sm-6">
                        <div class="info-box bg-green">
                            <span class="info-box-icon"><i class="fa fa-microchip"></i></span>
                            <div class="info-box-content" style="padding:15px 10px 0;">
                                <span class="info-box-text">Host CPU</span>
                                <span class="info-box-number" id="nlCpu">{{ $host ? number_format($host['cpu']['percent'], 1) . '%' : '—' }}</span>
                                <div class="progress"><div class="progress-bar" id="nlCpuBar" style="width: {{ $host ? min(100, $host['cpu']['percent']) : 0 }}%"></div></div>
                                <span class="progress-description" id="nlLoad">{{ $host ? 'Load ' . $host['cpu']['load']['one'] . ' / ' . $host['cpu']['count'] . ' cores' : 'Host metrics unavailable' }}</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3 col-sm-6">
                        <div class="info-box bg-aqua">
                            <span class="info-box-icon"><i class="fa fa-memory"></i></span>
                            <div class="info-box-content" style="padding:15px 10px 0;">
                                <span class="info-box-text">Host RAM</span>
                                <span class="info-box-number" id="nlRam">{{ $host ? number_format($host['memory']['percent'], 1) . '%' : '—' }}</span>
                                <div class="progress"><div class="progress-bar" id="nlRamBar" style="width: {{ $host ? min(100, $host['memory']['percent']) : 0 }}%"></div></div>
                                <span class="progress-description" id="nlRamText">
                                    @if ($host)
                                        {{ \Pterodactyl\Services\Nodes\NodeMetricsService::bytes($host['memory']['used_bytes']) }} / {{ \Pterodactyl\Services\Nodes\NodeMetricsService::bytes($host['memory']['total_bytes']) }}
                                    @else
                                        Remote node
                                    @endif
                                </span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3 col-sm-6">
                        <div class="info-box bg-yellow">
                            <span class="info-box-icon"><i class="fa fa-hdd-o"></i></span>
                            <div class="info-box-content" style="padding:15px 10px 0;">
                                <span class="info-box-text">Host disk</span>
                                <span class="info-box-number" id="nlDisk">{{ $host ? number_format($host['disk']['percent'], 1) . '%' : '—' }}</span>
                                <div class="progress"><div class="progress-bar" id="nlDiskBar" style="width: {{ $host ? min(100, $host['disk']['percent']) : 0 }}%"></div></div>
                                <span class="progress-description" id="nlDiskText">{{ $host ? \Pterodactyl\Services\Nodes\NodeMetricsService::bytes($host['disk']['free_bytes']) . ' free' : 'Remote node' }}</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3 col-sm-6">
                        <div class="info-box bg-purple">
                            <span class="info-box-icon"><i class="fa fa-server"></i></span>
                            <div class="info-box-content" style="padding:15px 10px 0;">
                                <span class="info-box-text">Containers</span>
                                <span class="info-box-number"><span id="nlRunning">{{ $containers['running'] }}</span> / <span id="nlServers">{{ $containers['servers'] }}</span></span>
                                <span class="progress-description" id="nlContainers">
                                    CPU {{ number_format((float) $containers['cpu_absolute'], 1) }}% · RAM {{ \Pterodactyl\Services\Nodes\NodeMetricsService::bytes((int) $containers['memory_bytes']) }}
                                </span>
                            </div>
                        </div>
                    </div>
                </div>

                @if (count($live['servers'] ?? []))
                    <div class="table-responsive">
                        <table class="table table-hover" style="margin-bottom:0;">
                            <thead>
                                <tr>
                                    <th>Server</th>
                                    <th>State</th>
                                    <th>CPU</th>
                                    <th>RAM</th>
                                    <th>Disk</th>
                                    <th>Uptime</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($live['servers'] as $server)
                                    <tr data-live-server="{{ $server['uuid'] }}">
                                        <td><a href="{{ route('admin.servers.view', $server['id']) }}">{{ $server['name'] }}</a></td>
                                        <td><span class="label {{ $server['state'] === 'running' ? 'label-success' : ($server['state'] === 'offline' ? 'label-danger' : 'label-warning') }}" data-live-server-state>{{ $server['state'] }}</span></td>
                                        <td data-live-server-cpu>{{ number_format($server['cpu_absolute'], 1) }}%</td>
                                        <td data-live-server-ram>{{ \Pterodactyl\Services\Nodes\NodeMetricsService::bytes($server['memory_bytes']) }}</td>
                                        <td data-live-server-disk>{{ \Pterodactyl\Services\Nodes\NodeMetricsService::bytes($server['disk_bytes']) }}</td>
                                        <td data-live-server-uptime>{{ $server['uptime'] > 0 ? gmdate('H:i:s', $server['uptime']) : '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <p class="text-muted small" style="margin:12px 0 0;">No live container data yet. Start a server on this node to populate this table.</p>
                @endif
            </div>
        </div>
    </div>
</div>
<div class="row">
    <div class="col-sm-8">
        <div class="row">
            <div class="col-xs-12">
                <div class="box box-primary">
                    <div class="box-header with-border">
                        <h3 class="box-title">Information</h3>
                    </div>
                    <div class="box-body table-responsive no-padding">
                        <table class="table table-hover">
                            <tr>
                                <td>Daemon Version</td>
                                <td><code data-attr="info-version"><i class="fa fa-refresh fa-fw fa-spin"></i></code> (Latest: <code>{{ $version->getDaemon() }}</code>)</td>
                            </tr>
                            <tr>
                                <td>System Information</td>
                                <td data-attr="info-system"><i class="fa fa-refresh fa-fw fa-spin"></i></td>
                            </tr>
                            <tr>
                                <td>Total CPU Threads</td>
                                <td data-attr="info-cpus"><i class="fa fa-refresh fa-fw fa-spin"></i></td>
                            </tr>
                        </table>
                    </div>
                </div>
            </div>
            @if ($node->description)
                <div class="col-xs-12">
                    <div class="box box-default">
                        <div class="box-header with-border">
                            Description
                        </div>
                        <div class="box-body table-responsive">
                            <pre>{{ $node->description }}</pre>
                        </div>
                    </div>
                </div>
            @endif
            <div class="col-xs-12">
                <div class="box box-danger">
                    <div class="box-header with-border">
                        <h3 class="box-title">Delete Node</h3>
                    </div>
                    <div class="box-body">
                        <p class="no-margin">Deleting a node is a irreversible action and will immediately remove this node from the panel. There must be no servers associated with this node in order to continue.</p>
                    </div>
                    <div class="box-footer">
                        <form action="{{ route('admin.nodes.view.delete', $node->id) }}" method="POST">
                            {!! csrf_field() !!}
                            {!! method_field('DELETE') !!}
                            <button type="submit" class="btn btn-danger btn-sm pull-right" {{ ($node->servers_count < 1) ?: 'disabled' }}>Yes, Delete This Node</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-sm-4">
        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">At-a-Glance</h3>
            </div>
            <div class="box-body">
                <div class="row">
                    @if($node->maintenance_mode)
                    <div class="col-sm-12">
                        <div class="info-box bg-orange">
                            <span class="info-box-icon"><i class="ion ion-wrench"></i></span>
                            <div class="info-box-content" style="padding: 23px 10px 0;">
                                <span class="info-box-text">This node is under</span>
                                <span class="info-box-number">Maintenance</span>
                            </div>
                        </div>
                    </div>
                    @endif
                    <div class="col-sm-12">
                        <div class="info-box bg-{{ $stats['disk']['css'] }}">
                            <span class="info-box-icon"><i class="ion ion-ios-folder-outline"></i></span>
                            <div class="info-box-content" style="padding: 15px 10px 0;">
                                <span class="info-box-text">Disk Space Allocated</span>
                                <span class="info-box-number">{{ $stats['disk']['value'] }} / {{ $stats['disk']['max'] }} MiB</span>
                                <div class="progress">
                                    <div class="progress-bar" style="width: {{ $stats['disk']['percent'] }}%"></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-sm-12">
                        <div class="info-box bg-{{ $stats['memory']['css'] }}">
                            <span class="info-box-icon"><i class="ion ion-ios-barcode-outline"></i></span>
                            <div class="info-box-content" style="padding: 15px 10px 0;">
                                <span class="info-box-text">Memory Allocated</span>
                                <span class="info-box-number">{{ $stats['memory']['value'] }} / {{ $stats['memory']['max'] }} MiB</span>
                                <div class="progress">
                                    <div class="progress-bar" style="width: {{ $stats['memory']['percent'] }}%"></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-sm-12">
                        <div class="info-box bg-blue">
                            <span class="info-box-icon"><i class="ion ion-social-buffer-outline"></i></span>
                            <div class="info-box-content" style="padding: 23px 10px 0;">
                                <span class="info-box-text">Total Servers</span>
                                <span class="info-box-number">{{ $node->servers_count }}</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('footer-scripts')
    @parent
    <script>
    function escapeHtml(str) {
        var div = document.createElement('div');
        div.appendChild(document.createTextNode(str));
        return div.innerHTML;
    }

    (function getInformation() {
        $.ajax({
            method: 'GET',
            url: '/admin/nodes/view/{{ $node->id }}/system-information',
            timeout: 5000,
        }).done(function (data) {
            $('[data-attr="info-version"]').html(escapeHtml(data.version));
            $('[data-attr="info-system"]').html(escapeHtml(data.system.type) + ' (' + escapeHtml(data.system.arch) + ') <code>' + escapeHtml(data.system.release) + '</code>');
            $('[data-attr="info-cpus"]').html(data.system.cpus);
        }).fail(function (jqXHR) {

        }).always(function() {
            setTimeout(getInformation, 10000);
        });
    })();
    </script>
    <script>
        (function () {
            var endpoint = '{{ route('admin.monitor.data') }}';
            var nodeId = {{ $node->id }};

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
                if (seconds <= 0) return '—';
                return ('0' + Math.floor(seconds / 3600)).slice(-2) + ':' +
                    ('0' + Math.floor((seconds % 3600) / 60)).slice(-2) + ':' +
                    ('0' + Math.floor(seconds % 60)).slice(-2);
            }

            function setBar(id, percent) {
                $('#' + id).css('width', Math.max(0, Math.min(100, Number(percent) || 0)) + '%');
            }

            function refresh() {
                $.getJSON(endpoint).done(function (data) {
                    if (!data || !data.nodes) return;

                    var node = data.nodes.filter(function (item) { return item.id === nodeId; })[0];
                    if (!node) return;

                    var host = node.host || null;
                    $('#nlState')
                        .removeClass('label-success label-danger')
                        .addClass(node.online ? 'label-success' : 'label-danger')
                        .text(node.online ? 'online' : 'offline');
                    $('#nlUpdated').text(new Date().toLocaleTimeString());

                    $('#nlCpu').text(host ? Number(host.cpu.percent).toFixed(1) + '%' : '—');
                    setBar('nlCpuBar', host ? host.cpu.percent : 0);
                    $('#nlLoad').text(host ? 'Load ' + host.cpu.load.one + ' / ' + host.cpu.count + ' cores' : 'Host metrics unavailable');

                    $('#nlRam').text(host ? Number(host.memory.percent).toFixed(1) + '%' : '—');
                    setBar('nlRamBar', host ? host.memory.percent : 0);
                    $('#nlRamText').text(host ? bytes(host.memory.used_bytes) + ' / ' + bytes(host.memory.total_bytes) : 'Remote node');

                    $('#nlDisk').text(host ? Number(host.disk.percent).toFixed(1) + '%' : '—');
                    setBar('nlDiskBar', host ? host.disk.percent : 0);
                    $('#nlDiskText').text(host ? bytes(host.disk.free_bytes) + ' free' : 'Remote node');

                    $('#nlRunning').text(node.totals.running);
                    $('#nlServers').text(node.totals.servers);
                    $('#nlContainers').text('CPU ' + Number(node.totals.cpu_absolute).toFixed(1) + '% · RAM ' + bytes(node.totals.memory_bytes));

                    (node.servers || []).forEach(function (server) {
                        var row = $('[data-live-server="' + server.uuid + '"]');
                        if (!row.length) return;

                        row.find('[data-live-server-state]')
                            .removeClass('label-success label-warning label-danger')
                            .addClass(server.state === 'running' ? 'label-success' : (server.state === 'offline' ? 'label-danger' : 'label-warning'))
                            .text(server.state);
                        row.find('[data-live-server-cpu]').text(Number(server.cpu_absolute).toFixed(1) + '%');
                        row.find('[data-live-server-ram]').text(bytes(server.memory_bytes));
                        row.find('[data-live-server-disk]').text(bytes(server.disk_bytes));
                        row.find('[data-live-server-uptime]').text(uptime(server.uptime));
                    });
                });
            }

            setInterval(refresh, 5000);
        })();
    </script>
@endsection
