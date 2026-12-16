@extends('layouts.admin')

@section('title')
    {{ $node->name }}: Configuration
@endsection

@section('content-header')
    <h1>{{ $node->name }}<small>Your daemon configuration file.</small></h1>
    <ol class="breadcrumb">
        <li><a href="{{ route('admin.index') }}">Admin</a></li>
        <li><a href="{{ route('admin.nodes') }}">Nodes</a></li>
        <li><a href="{{ route('admin.nodes.view', $node->id) }}">{{ $node->name }}</a></li>
        <li class="active">Configuration</li>
    </ol>
@endsection

@section('content')
<div class="row">
    <div class="col-xs-12">
        <div class="nav-tabs-custom nav-tabs-floating">
            <ul class="nav nav-tabs">
                <li><a href="{{ route('admin.nodes.view', $node->id) }}">About</a></li>
                <li><a href="{{ route('admin.nodes.view.settings', $node->id) }}">Settings</a></li>
                <li class="active"><a href="{{ route('admin.nodes.view.configuration', $node->id) }}">Configuration</a></li>
                <li><a href="{{ route('admin.nodes.view.allocation', $node->id) }}">Allocation</a></li>
                <li><a href="{{ route('admin.nodes.view.servers', $node->id) }}">Servers</a></li>
            </ul>
        </div>
    </div>
</div>
<div class="row">
    <div class="col-sm-8">
        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Configuration File</h3>
            </div>
            <div class="box-body">
                <pre class="no-margin">{{ $node->getYamlConfiguration() }}</pre>
            </div>
            <div class="box-footer">
                <p class="no-margin">This file should be placed in your daemon's root directory (usually <code>/etc/pterodactyl</code>) in a file called <code>config.yml</code>.</p>
            </div>
        </div>
    </div>
    <div class="col-sm-4">
        <div class="box box-warning" id="wingsDeployBox">
            <div class="box-header with-border">
                <h3 class="box-title">One-Click Wings</h3>
            </div>
            <div class="box-body">
                <p class="text-muted small">
                    Installs <strong>Docker + Wings</strong> on the machine that runs this panel,
                    writes <code>config.yml</code>, creates the <code>wings</code> service and starts it.
                    The install runs as root through the local deploy helper.
                </p>
                @if ($helperProblem)
                    <div class="callout callout-danger" style="margin-bottom:12px;">
                        <p class="no-margin">{{ $helperProblem }}</p>
                    </div>
                @elseif (!$localDeployAvailable)
                    <div class="callout callout-warning" style="margin-bottom:12px;">
                        <p class="no-margin">
                            This node points at <code>{{ $node->fqdn }}</code>, not the panel host
                            ({{ $panelHost ?: 'this server' }}). Use <strong>Generate Token</strong> below
                            to configure Wings on that machine.
                        </p>
                    </div>
                @endif
                <div id="wingsDeployStatus" class="callout callout-info" style="display:none;"></div>
                <button type="button" id="wingsDeployBtn" class="btn btn-primary btn-sm" style="width:100%;" @if ($helperProblem || !$localDeployAvailable) disabled @endif>
                    <i class="fa fa-rocket"></i> Install &amp; start Wings on this machine
                </button>
                <button type="button" id="wingsLogBtn" class="btn btn-default btn-sm" style="width:100%;margin-top:8px;" disabled>
                    <i class="fa fa-terminal"></i> Show deploy log
                </button>
            </div>
            <div class="box-body" id="wingsLogWrap" style="display:none;border-top:1px solid #eee;">
                <pre id="wingsLog" style="max-height:320px;overflow:auto;margin:0;font-size:11px;white-space:pre-wrap;"></pre>
            </div>
        </div>

        <div class="box box-success">
            <div class="box-header with-border">
                <h3 class="box-title">Auto-Deploy</h3>
            </div>
            <div class="box-body">
                <p class="text-muted small">
                    Use the button below to generate a custom deployment command that can be used to configure
                    wings on the target server with a single command.
                </p>
            </div>
            <div class="box-footer">
                <button type="button" id="configTokenBtn" class="btn btn-sm btn-default" style="width:100%;">Generate Token</button>
            </div>
        </div>
    </div>
</div>
@endsection

@section('footer-scripts')
    @parent
    <script>
    $('#configTokenBtn').on('click', function (event) {
        $.ajax({
            method: 'POST',
            url: '{{ route('admin.nodes.view.configuration.token', $node->id) }}',
            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
        }).done(function (data) {
            swal({
                type: 'success',
                title: 'Token created.',
                text: '<p>To auto-configure your node run the following command:<br /><small><pre>cd /etc/pterodactyl && sudo wings configure --panel-url {{ config('app.url') }} --token ' + data.token + ' --node ' + data.node + '{{ config('app.debug') ? ' --allow-insecure' : '' }}</pre></small></p>',
                html: true
            })
        }).fail(function () {
            swal({
                title: 'Error',
                text: 'Something went wrong creating your token.',
                type: 'error'
            });
        });
    });

    (function () {
        var deployUrl = '{{ route('admin.nodes.view.deploy', $node->id) }}';
        var statusUrl = '{{ route('admin.nodes.view.deploy.status', [$node->id, '__RID__']) }}';
        var logUrl = '{{ route('admin.nodes.view.deploy.log', [$node->id, '__RID__']) }}';
        var csrf = '{{ csrf_token() }}';
        var requestId = null;
        var timer = null;

        function setStatus(kind, html) {
            var box = $('#wingsDeployStatus');
            box.removeClass('callout-info callout-success callout-danger callout-warning')
                .addClass('callout-' + kind)
                .html(html)
                .show();
        }

        function stopPolling() {
            if (timer) {
                clearTimeout(timer);
                timer = null;
            }
        }

        function render(status) {
            var state = status.state || 'queued';
            var step = status.step || 'queued';
            var message = status.message || '';
            var icon = '<i class="fa fa-spinner fa-spin"></i> ';

            if (state === 'success') {
                icon = '<i class="fa fa-check-circle"></i> ';
                setStatus('success', icon + '<strong>Installed &amp; running.</strong> ' + $('<div>').text(message).html());
                stopPolling();
                $('#wingsDeployBtn').prop('disabled', false).html('<i class="fa fa-rocket"></i> Reinstall / restart Wings');
            } else if (state === 'failed') {
                icon = '<i class="fa fa-times-circle"></i> ';
                setStatus('danger', icon + '<strong>Failed at ' + $('<div>').text(step).html() + '.</strong> ' + $('<div>').text(message).html());
                stopPolling();
                $('#wingsDeployBtn').prop('disabled', false).html('<i class="fa fa-rocket"></i> Retry install');
            } else {
                setStatus('info', icon + '<strong>' + $('<div>').text(step).html() + '</strong> — ' + $('<div>').text(message).html());
            }

            $('#wingsLogBtn').prop('disabled', false);
        }

        function poll() {
            if (!requestId) {
                return;
            }

            $.ajax({
                method: 'GET',
                url: statusUrl.replace('__RID__', encodeURIComponent(requestId)),
                dataType: 'json',
            }).done(function (status) {
                render(status);
                if (status.state !== 'success' && status.state !== 'failed') {
                    timer = setTimeout(poll, 2000);
                }
            }).fail(function (xhr) {
                setStatus('danger', '<i class="fa fa-exclamation-triangle"></i> Could not read deploy status (HTTP ' + xhr.status + ').');
                timer = setTimeout(poll, 4000);
            });
        }

        function start(request) {
            requestId = request.request_id;
            $('#wingsDeployBtn').prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Deploying…');
            setStatus('info', '<i class="fa fa-spinner fa-spin"></i> Request queued…');
            stopPolling();
            poll();
        }

        $('#wingsDeployBtn').on('click', function () {
            var btn = $(this).prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Starting…');
            $.ajax({
                method: 'POST',
                url: deployUrl,
                headers: { 'X-CSRF-TOKEN': csrf },
                dataType: 'json',
            }).done(start).fail(function (xhr) {
                var message = (xhr.responseJSON && xhr.responseJSON.error) || ('HTTP ' + xhr.status);
                setStatus('danger', '<i class="fa fa-exclamation-triangle"></i> ' + $('<div>').text(message).html());
                btn.prop('disabled', false).html('<i class="fa fa-rocket"></i> Install &amp; start Wings on this machine');
            });
        });

        $('#wingsLogBtn').on('click', function () {
            if (!requestId) {
                return;
            }
            var wrap = $('#wingsLogWrap');
            wrap.slideToggle(150, function () {
                if (wrap.is(':visible')) {
                    $.ajax({
                        method: 'GET',
                        url: logUrl.replace('__RID__', encodeURIComponent(requestId)),
                    }).done(function (text) {
                        $('#wingsLog').text(text || '(log is empty)');
                        $('#wingsLog').scrollTop($('#wingsLog')[0].scrollHeight);
                    });
                }
            });
        });

        var params = new URLSearchParams(window.location.search);
        if (params.get('deploy')) {
            requestId = params.get('deploy');
            $('#wingsDeployBtn').prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Deploying…');
            poll();
        }
    })();
    </script>
@endsection
