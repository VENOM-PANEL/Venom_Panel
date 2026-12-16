@extends('layouts.admin')

@section('title')
    Database Engines
@endsection

@section('content-header')
    <h1>Database Engines<small>Install local database services and register them with the panel.</small></h1>
    <ol class="breadcrumb">
        <li><a href="{{ route('admin.index') }}">Admin</a></li>
        <li class="active">Database Engines</li>
    </ol>
@endsection

@section('content')
    <style>
        .engine-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 14px; }
        .engine-card { position: relative; border: 1px solid rgba(255,255,255,.08); background: #08110c; padding: 16px; overflow: hidden; }
        .engine-card:before { content: ''; position: absolute; inset: 0 auto 0 0; width: 2px; background: #8ce600; }
        .engine-card.offline:before { background: #ef4444; }
        .engine-head { display: flex; align-items: flex-start; gap: 10px; }
        .engine-head h3 { margin: 0 0 2px; font-size: 17px; color: #f4f8f5; }
        .engine-meta { font-size: 10px; color: #718076; word-break: break-all; }
        .engine-pill { margin-left: auto; border: 1px solid rgba(255,255,255,.12); padding: 2px 7px; font-size: 9px; font-weight: 700; text-transform: uppercase; letter-spacing: .12em; white-space: nowrap; }
        .engine-pill.ok { border-color: rgba(140,230,0,.35); color: #b6f36a; background: rgba(140,230,0,.08); }
        .engine-pill.bad { border-color: rgba(239,68,68,.35); color: #fca5a5; background: rgba(239,68,68,.08); }
        .engine-actions { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 14px; }
        .engine-note { margin-top: 10px; font-size: 11px; line-height: 1.5; color: #748278; }
    </style>

    <div class="row">
        <div class="col-xs-12">
            <div class="box box-primary">
                <div class="box-header with-border">
                    <h3 class="box-title">Local engines</h3>
                    <div class="box-tools">
                        <button type="button" id="engineRefresh" class="btn btn-sm btn-default"><i class="fa fa-refresh"></i> Refresh</button>
                    </div>
                </div>
                <div class="box-body">
                    <div id="engineNotice" class="callout callout-info" style="display:none;margin-bottom:14px;"></div>
                    <div class="engine-grid">
                        @php($engines = $status['engines'] ?? [])
                        @foreach (['mariadb' => 'MariaDB / MySQL', 'postgresql' => 'PostgreSQL', 'redis' => 'Redis'] as $key => $label)
                            @php($engine = $engines[$key] ?? [])
                            <div class="engine-card {{ !empty($engine['active']) ? '' : 'offline' }}" data-engine="{{ $key }}">
                                <div class="engine-head">
                                    <div>
                                        <h3>{{ $label }}</h3>
                                        <div class="engine-meta">
                                            {{ $engine['version'] ?? 'Not installed' }}
                                            @if (!empty($engine['service']))
                                                · {{ $engine['service'] }}
                                            @endif
                                            @if (!empty($engine['port']))
                                                · port {{ $engine['port'] }}
                                            @endif
                                        </div>
                                    </div>
                                    <span class="engine-pill {{ !empty($engine['active']) ? 'ok' : 'bad' }}">
                                        {{ !empty($engine['active']) ? 'running' : (!empty($engine['installed']) ? 'stopped' : 'missing') }}
                                    </span>
                                </div>
                                <div class="engine-note">
                                    @if ($key === 'mariadb')
                                        One click installs MariaDB, creates a privileged <code>venom_panel</code> user and
                                        registers <code>127.0.0.1:3306</code> as a panel database host.
                                    @elseif ($key === 'postgresql')
                                        Installs PostgreSQL for your own apps. Pterodactyl database hosts still use MariaDB/MySQL.
                                    @else
                                        Installs Redis for caches, queues and bots. It is not registered as a panel database host.
                                    @endif
                                </div>
                                <div class="engine-actions">
                                    <button type="button" class="btn btn-sm btn-primary engine-install" data-engine="{{ $key }}">
                                        <i class="fa fa-download"></i>
                                        {{ !empty($engine['installed']) ? 'Reinstall / repair' : 'Install' }}
                                    </button>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-xs-12">
            <div class="box box-primary">
                <div class="box-header with-border">
                    <h3 class="box-title">Panel database hosts</h3>
                </div>
                <div class="box-body table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Address</th>
                                <th>Username</th>
                                <th>Databases</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($hosts as $host)
                                <tr>
                                    <td>{{ $host['name'] }}</td>
                                    <td><code>{{ $host['host'] }}:{{ $host['port'] }}</code></td>
                                    <td><code>{{ $host['username'] }}</code></td>
                                    <td>{{ $host['databases'] }}</td>
                                    <td><a href="{{ route('admin.databases.view', $host['id']) }}" class="btn btn-xs btn-default">Manage</a></td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="text-muted">No database hosts yet. Install MariaDB above to add one automatically.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('footer-scripts')
    @parent
    <script>
        (function () {
            var csrf = '{{ csrf_token() }}';
            var pollTimer = null;

            function notice(message, tone) {
                $('#engineNotice')
                    .removeClass('callout-info callout-success callout-danger')
                    .addClass('callout-' + (tone || 'info'))
                    .text(message)
                    .show();
            }

            function refresh() {
                $.getJSON('{{ route('admin.database-engines.data') }}').done(function (data) {
                    (data.status.engines ? Object.keys(data.status.engines) : []).forEach(function (key) {
                        var engine = data.status.engines[key];
                        var card = $('[data-engine="' + key + '"]');
                        card.toggleClass('offline', !engine.active);
                        card.find('.engine-pill')
                            .toggleClass('ok', !!engine.active)
                            .toggleClass('bad', !engine.active)
                            .text(engine.active ? 'running' : (engine.installed ? 'stopped' : 'missing'));
                        card.find('.engine-meta').text(
                            (engine.version || 'Not installed') +
                            (engine.service ? ' · ' + engine.service : '') +
                            (engine.port ? ' · port ' + engine.port : '')
                        );
                    });
                });
            }

            function poll(id, button) {
                if (pollTimer) clearTimeout(pollTimer);
                $.getJSON('/admin/database-engines/request/' + id).done(function (data) {
                    if (!data.done) {
                        notice(data.message || 'Installing… this can take a few minutes.', 'info');
                        pollTimer = setTimeout(function () { poll(id, button); }, 2500);
                        return;
                    }

                    button.prop('disabled', false).html('<i class="fa fa-download"></i> Install');
                    if (data.ok) {
                        notice(data.message + (data.host ? ' Registered host #' + data.host.id + '.' : ''), 'success');
                    } else {
                        notice(data.message || 'The install failed.', 'danger');
                    }
                    refresh();
                }).fail(function (xhr) {
                    button.prop('disabled', false).html('<i class="fa fa-download"></i> Install');
                    notice((xhr.responseJSON && xhr.responseJSON.error) || 'Could not read the install status.', 'danger');
                });
            }

            $('.engine-install').on('click', function () {
                var button = $(this).prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Working…');
                var engine = button.data('engine');

                $.ajax({
                    method: 'POST',
                    url: '{{ route('admin.database-engines.install') }}',
                    contentType: 'application/json',
                    data: JSON.stringify({ engine: engine }),
                    headers: { 'X-CSRF-TOKEN': csrf }
                }).done(function (data) {
                    notice('Queued ' + engine + '. Downloading packages and configuring the service…', 'info');
                    poll(data.id, button);
                }).fail(function (xhr) {
                    button.prop('disabled', false).html('<i class="fa fa-download"></i> Install');
                    notice((xhr.responseJSON && (xhr.responseJSON.error || xhr.responseJSON.message)) || 'Could not queue the install.', 'danger');
                });
            });

            $('#engineRefresh').on('click', refresh);
        })();
    </script>
@endsection
