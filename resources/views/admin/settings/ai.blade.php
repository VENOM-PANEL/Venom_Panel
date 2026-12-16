@extends('layouts.admin')
@include('partials/admin.settings.nav', ['activeTab' => 'ai'])

@section('title')
    AI Assistant Settings
@endsection

@section('content-header')
    <h1>AI Assistant<small>Let an AI inspect and manage game servers through the panel.</small></h1>
    <ol class="breadcrumb">
        <li><a href="{{ route('admin.index') }}">Admin</a></li>
        <li><a href="{{ route('admin.settings') }}">Settings</a></li>
        <li class="active">AI Assistant</li>
    </ol>
@endsection

@section('content')
    @yield('settings::nav')

    @if($loadEnvironmentOnly)
        <div class="row">
            <div class="col-xs-12">
                <div class="alert alert-warning">
                    <i class="fa fa-exclamation-triangle"></i>
                    <strong>APP_ENVIRONMENT_ONLY is enabled.</strong>
                    Settings saved here are stored in the database, but this mode tells the panel to ignore
                    database settings. Set <code>APP_ENVIRONMENT_ONLY=false</code> in <code>.env</code> and clear
                    the config cache for the values on this page to take effect.
                </div>
            </div>
        </div>
    @endif

    <div class="row">
        <div class="col-md-8">
            <div class="box">
                <div class="box-header with-border">
                    <h3 class="box-title">Provider &amp; Credentials</h3>
                </div>
                <form onsubmit="return false;">
                    <div class="box-body">
                        <div class="row">
                            <div class="form-group col-sm-4">
                                <label class="control-label">AI Assistant</label>
                                <select id="aiEnabled" name="ai:enabled" class="form-control">
                                    <option value="1" @if($values['enabled'] === '1') selected @endif>Enabled</option>
                                    <option value="0" @if($values['enabled'] !== '1') selected @endif>Disabled</option>
                                </select>
                                <p class="text-muted small">Show the AI Assistant page on every server.</p>
                            </div>
                            <div class="form-group col-sm-8">
                                <label class="control-label">Provider</label>
                                <select id="aiProvider" name="ai:provider" class="form-control">
                                    @foreach($providers as $key => $provider)
                                        <option value="{{ $key }}" @if($values['provider'] === $key) selected @endif>{{ $provider['label'] ?? $key }}</option>
                                    @endforeach
                                </select>
                                <p class="text-muted small" id="aiProviderHint"></p>
                                <p class="text-muted small" id="aiDocsWrap" style="display:none;">
                                    <a id="aiDocs" href="#" target="_blank" rel="noopener noreferrer">Get an API key / model list <i class="fa fa-external-link"></i></a>
                                </p>
                            </div>
                        </div>
                        <div class="row">
                            <div class="form-group col-sm-6">
                                <label class="control-label">Base URL</label>
                                <input id="aiBaseUrl" type="text" class="form-control" name="ai:base_url"
                                       value="{{ $values['base_url'] }}"
                                       placeholder="https://openrouter.ai/api/v1" />
                                <p class="text-muted small">OpenAI-compatible endpoint root. Chat requests go to <code>{base}/chat/completions</code>.</p>
                            </div>
                            <div class="form-group col-sm-6">
                                <label class="control-label">Model</label>
                                <input id="aiModel" type="hidden" name="ai:model" value="{{ $values['model'] }}" />
                                <div class="input-group">
                                    <select id="aiModelSelect" class="form-control"></select>
                                    <span class="input-group-btn">
                                        <button type="button" id="aiRefreshModels" class="btn btn-default" title="Fetch the models this provider currently offers">
                                            <i class="fa fa-refresh"></i> Refresh
                                        </button>
                                    </span>
                                </div>
                                <input id="aiModelCustom" type="text" class="form-control" style="display:none;margin-top:6px;"
                                       placeholder="Custom model id, e.g. gemini-2.5-pro" />
                                <p class="text-muted small" id="aiModelHint">
                                    Pick a model from the list. Use <strong>Refresh</strong> to ask the provider for its
                                    currently available models, or choose <strong>Custom model…</strong> to type one.
                                </p>
                            </div>
                        </div>
                        <div class="row">
                            <div class="form-group col-sm-7">
                                <label class="control-label">API Key</label>
                                <input id="aiApiKey" type="password" class="form-control" name="ai:api_key"
                                       autocomplete="new-password"
                                       placeholder="{{ $hasApiKey ? 'A key is saved — leave blank to keep it' : 'Paste the provider API key' }}" />
                                <p class="text-muted small">Stored encrypted. Leave blank to keep the existing key. Ollama and some self-hosted endpoints do not need a key.</p>
                            </div>
                            <div class="form-group col-sm-5">
                                <label class="control-label">Stored key</label>
                                <select id="aiClearKey" name="ai:clear_api_key" class="form-control">
                                    <option value="0">Keep current key</option>
                                    <option value="1">Clear stored key</option>
                                </select>
                                <p class="text-muted small">
                                    @if($hasApiKey)
                                        <span class="text-success"><i class="fa fa-check"></i> A key is currently stored.</span>
                                    @else
                                        <span class="text-muted">No key is stored yet.</span>
                                    @endif
                                </p>
                            </div>
                        </div>

                        <div class="row">
                            <div class="form-group col-sm-3">
                                <label class="control-label">Temperature</label>
                                <input id="aiTemperature" type="number" step="0.1" min="0" max="2" class="form-control"
                                       name="ai:temperature" value="{{ $values['temperature'] }}" />
                                <p class="text-muted small">0 = focused, 2 = creative.</p>
                            </div>
                            <div class="form-group col-sm-3">
                                <label class="control-label">Max tokens</label>
                                <input id="aiMaxTokens" type="number" min="64" max="32768" class="form-control"
                                       name="ai:max_tokens" value="{{ $values['max_tokens'] }}" />
                                <p class="text-muted small">Response length cap.</p>
                            </div>
                            <div class="form-group col-sm-3">
                                <label class="control-label">Timeout (s)</label>
                                <input id="aiTimeout" type="number" min="10" max="300" class="form-control"
                                       name="ai:timeout" value="{{ $values['timeout'] }}" />
                                <p class="text-muted small">Per provider request.</p>
                            </div>
                            <div class="form-group col-sm-3">
                                <label class="control-label">Tool rounds</label>
                                <input id="aiMaxRounds" type="number" min="1" max="12" class="form-control"
                                       name="ai:max_tool_rounds" value="{{ $values['max_tool_rounds'] }}" />
                                <p class="text-muted small">Max AI → tool loops per message.</p>
                            </div>
                        </div>

                        <div class="row">
                            <div class="form-group col-xs-12">
                                <label class="control-label">Extra system prompt <span class="field-optional"></span></label>
                                <textarea id="aiSystemPrompt" class="form-control" rows="4" name="ai:system_prompt"
                                          placeholder="Optional server-specific instructions for the assistant...">{{ $values['system_prompt'] }}</textarea>
                                <p class="text-muted small">Appended to the built-in prompt. The built-in rules (permissions, confirmation of destructive actions, no secret leaking) cannot be removed.</p>
                            </div>
                        </div>
                    </div>

                    <div class="box-header with-border">
                        <h3 class="box-title">Allowed actions</h3>
                    </div>
                    <div class="box-body">
                        <div class="row">
                            <div class="form-group col-sm-3">
                                <label class="control-label">Write files</label>
                                <select id="aiAllowFileWrite" name="ai:allow_file_write" class="form-control">
                                    <option value="1" @if($values['allow_file_write'] === '1') selected @endif>Allowed</option>
                                    <option value="0" @if($values['allow_file_write'] !== '1') selected @endif>Blocked</option>
                                </select>
                            </div>
                            <div class="form-group col-sm-3">
                                <label class="control-label">Delete files</label>
                                <select id="aiAllowDelete" name="ai:allow_delete" class="form-control">
                                    <option value="1" @if($values['allow_delete'] === '1') selected @endif>Allowed</option>
                                    <option value="0" @if($values['allow_delete'] !== '1') selected @endif>Blocked</option>
                                </select>
                            </div>
                            <div class="form-group col-sm-3">
                                <label class="control-label">Console commands</label>
                                <select id="aiAllowCommand" name="ai:allow_command" class="form-control">
                                    <option value="1" @if($values['allow_command'] === '1') selected @endif>Allowed</option>
                                    <option value="0" @if($values['allow_command'] !== '1') selected @endif>Blocked</option>
                                </select>
                            </div>
                            <div class="form-group col-sm-3">
                                <label class="control-label">Power actions</label>
                                <select id="aiAllowPower" name="ai:allow_power" class="form-control">
                                    <option value="1" @if($values['allow_power'] === '1') selected @endif>Allowed</option>
                                    <option value="0" @if($values['allow_power'] !== '1') selected @endif>Blocked</option>
                                </select>
                            </div>
                        </div>
                        <div class="callout callout-info no-margin-bottom">
                            <p class="no-margin-bottom">
                                Each tool call is still checked against the <strong>calling user's own server permissions</strong>.
                                Disabling an action here blocks it for everyone using the assistant.
                            </p>
                        </div>
                    </div>

                    <div class="box-footer">
                        {{ csrf_field() }}
                        <button type="button" id="saveButton" class="btn btn-sm btn-primary pull-right">Save</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="col-md-4">
            <div class="box box-primary">
                <div class="box-header with-border">
                    <h3 class="box-title"><i class="fa fa-heartbeat"></i> AI Health</h3>
                </div>
                <div class="box-body" id="aiHealth">
                    @if($lastHealth)
                        <div class="callout {{ !empty($lastHealth['ok']) ? 'callout-success' : 'callout-danger' }}">
                            <h4>{{ !empty($lastHealth['ok']) ? 'AI provider healthy' : 'AI connection failed' }}</h4>
                            <p>{{ $lastHealth['message'] ?? '' }}</p>
                            @if(!empty($lastHealth['ok']))
                                <p>
                                    <small>
                                        Latency: {{ $lastHealth['latency_ms'] ?? 0 }} ms &middot;
                                        Models: {{ count($lastHealth['models'] ?? []) }} &middot;
                                        Model: <code>{{ $lastHealth['model'] ?? '' }}</code><br />
                                        Endpoint: <code>{{ $lastHealth['endpoint'] ?? '' }}</code>
                                    </small>
                                </p>
                            @endif
                            @if(!empty($lastHealth['checked_at']))
                                <small class="text-muted">Checked {{ $lastHealth['checked_at'] }}</small>
                            @endif
                        </div>
                    @else
                        <p class="text-muted">Not tested yet. Save the settings, then click <strong>Test connection</strong>.</p>
                    @endif
                </div>
                <div class="box-footer">
                    <button type="button" id="testButton" class="btn btn-sm btn-success btn-block">Test connection</button>
                </div>
            </div>

            <div class="box">
                <div class="box-header with-border">
                    <h3 class="box-title">How it works</h3>
                </div>
                <div class="box-body">
                    <p class="text-muted small">
                        The assistant uses OpenAI-compatible <code>chat/completions</code> with tool calling.
                        It can list/read/write/rename/delete files, send console commands, change power state,
                        read resource usage and manage backups — but only within the permissions of the user
                        chatting with it.
                    </p>
                    <p class="text-muted small">
                        If a provider does not support native tool calls, Venom automatically falls back to a
                        strict JSON tool protocol.
                    </p>
                    <p class="text-muted small">
                        <strong>OpenCode (local agent)</strong> runs the OpenCode v2 CLI installed on this server.
                        It uses the panel provider as a fallback, so it keeps working even when free OpenCode
                        models hit their daily limit.
                    </p>
                    <p class="text-muted small no-margin-bottom">
                        Tip: start with a free model, then switch to a larger one if the fixes are not good enough.
                    </p>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('footer-scripts')
    @parent

    <script>
        (function () {
            var providers = @json($providers);
            var csrf = $('input[name="_token"]').val();

            function currentPreset() {
                return providers[$('#aiProvider').val()] || {};
            }

            function modelValue() {
                var selected = $('#aiModelSelect').val();
                if (selected === '__custom__') {
                    return ($('#aiModelCustom').val() || '').trim();
                }

                return selected || '';
            }

            function syncModel() {
                $('#aiModel').val(modelValue());
            }

            function renderModels(models, preferred) {
                var list = [];
                (models || []).forEach(function (model) {
                    model = String(model || '');
                    if (model && list.indexOf(model) === -1) {
                        list.push(model);
                    }
                });

                var current = preferred || $('#aiModel').val() || '';
                if (current && list.indexOf(current) === -1) {
                    list.unshift(current);
                }

                var $select = $('#aiModelSelect').empty();
                list.forEach(function (model) {
                    $select.append($('<option>').attr('value', model).text(model));
                });
                $select.append($('<option>').attr('value', '__custom__').text('Custom model…'));

                if (!current) {
                    current = list[0] || '__custom__';
                }

                $select.val(current);
                if (current === '__custom__') {
                    $('#aiModelCustom').show();
                } else {
                    $('#aiModelCustom').hide();
                }

                syncModel();
            }

            function refreshProvider(initial) {
                var preset = currentPreset();
                var models = (preset.models || []).slice();

                $('#aiProviderHint').text(preset.hint || '');
                $('#aiDocs').attr('href', preset.docs || '#');
                $('#aiDocsWrap').toggle(!!preset.docs);

                if (!initial) {
                    if (preset.base_url) {
                        $('#aiBaseUrl').val(preset.base_url);
                    }
                    var current = $('#aiModel').val();
                    renderModels(models, models.indexOf(current) === -1 ? (models[0] || '') : current);
                } else {
                    renderModels(models, $('#aiModel').val());
                }
            }

            function refreshModelsFromProvider() {
                var $button = $('#aiRefreshModels').prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i>');
                $('#aiModelHint').text('Asking the provider for its current model list…');

                saveSettings().done(function () {
                    $.ajax({
                        method: 'POST',
                        url: '/admin/settings/ai/models',
                        headers: { 'X-CSRF-TOKEN': csrf }
                    }).done(function (data) {
                        renderModels(data.models || [], data.selected || $('#aiModel').val());
                        $('#aiModelHint').text(
                            (data.models || []).length
                                ? 'Loaded ' + data.models.length + ' model(s) from ' + (data.provider || 'the provider') + '.'
                                : 'The provider returned no models. Choose Custom model… and type an id.'
                        );
                    }).fail(function (jqXHR) {
                        $('#aiModelHint').text('Could not load models: ' + errorText(jqXHR));
                    }).always(function () {
                        $button.prop('disabled', false).html('<i class="fa fa-refresh"></i> Refresh');
                    });
                }).fail(function (jqXHR) {
                    showError(jqXHR, 'save');
                    $button.prop('disabled', false).html('<i class="fa fa-refresh"></i> Refresh');
                });
            }

            function payload() {
                return {
                    'ai:enabled': $('#aiEnabled').val(),
                    'ai:provider': $('#aiProvider').val(),
                    'ai:base_url': $('#aiBaseUrl').val(),
                    'ai:model': modelValue(),
                    'ai:api_key': $('#aiApiKey').val(),
                    'ai:clear_api_key': $('#aiClearKey').val(),
                    'ai:temperature': $('#aiTemperature').val(),
                    'ai:max_tokens': $('#aiMaxTokens').val(),
                    'ai:timeout': $('#aiTimeout').val(),
                    'ai:max_tool_rounds': $('#aiMaxRounds').val(),
                    'ai:system_prompt': $('#aiSystemPrompt').val(),
                    'ai:allow_file_write': $('#aiAllowFileWrite').val(),
                    'ai:allow_command': $('#aiAllowCommand').val(),
                    'ai:allow_power': $('#aiAllowPower').val(),
                    'ai:allow_delete': $('#aiAllowDelete').val()
                };
            }

            function saveSettings() {
                return $.ajax({
                    method: 'PATCH',
                    url: '/admin/settings/ai',
                    contentType: 'application/json',
                    data: JSON.stringify(payload()),
                    headers: { 'X-CSRF-TOKEN': csrf }
                });
            }

            function errorText(jqXHR) {
                if (!jqXHR.responseJSON) {
                    return (jqXHR.responseText || 'Unknown error').substring(0, 400);
                }
                if (jqXHR.responseJSON.message) {
                    return jqXHR.responseJSON.message;
                }
                if (jqXHR.responseJSON.errors) {
                    return Object.keys(jqXHR.responseJSON.errors).map(function (key) {
                        return jqXHR.responseJSON.errors[key].join(' ');
                    }).join(' ');
                }
                return 'Unknown error';
            }

            function showError(jqXHR, action) {
                swal({
                    title: 'Whoops!',
                    text: 'Could not ' + action + ' AI settings: ' + errorText(jqXHR),
                    type: 'error'
                });
            }

            function renderHealth(data) {
                var $box = $('#aiHealth').empty();
                var $wrap = $('<div>').addClass('callout ' + (data.ok ? 'callout-success' : 'callout-danger'));

                $('<h4>').text(data.ok ? 'AI provider healthy' : 'AI connection failed').appendTo($wrap);
                $('<p>').text(data.message || '').appendTo($wrap);

                if (data.ok) {
                    $('<p>').append($('<small>').text(
                        'Latency: ' + (data.latency_ms || 0) + ' ms · Models: ' +
                        ((data.models || []).length) + ' · Model: ' + (data.model || '') +
                        ' · Endpoint: ' + (data.endpoint || '')
                    )).appendTo($wrap);
                }

                if (data.checked_at) {
                    $('<small>').addClass('text-muted').text('Checked ' + data.checked_at).appendTo($wrap);
                }

                $box.append($wrap);
            }

            function runTest() {
                var $button = $('#testButton').prop('disabled', true).text('Testing...');

                $.ajax({
                    method: 'POST',
                    url: '/admin/settings/ai/test',
                    headers: { 'X-CSRF-TOKEN': csrf }
                }).done(renderHealth).fail(function (jqXHR) {
                    renderHealth({ ok: false, message: errorText(jqXHR) });
                }).always(function () {
                    $button.prop('disabled', false).text('Test connection');
                });
            }

            $(document).ready(function () {
                refreshProvider(true);

                $('#aiProvider').on('change', function () {
                    refreshProvider(false);
                });

                $('#aiModelSelect').on('change', function () {
                    if ($(this).val() === '__custom__') {
                        $('#aiModelCustom').show().trigger('focus');
                    } else {
                        $('#aiModelCustom').hide();
                    }
                    syncModel();
                });

                $('#aiModelCustom').on('input', syncModel);

                $('#aiRefreshModels').on('click', refreshModelsFromProvider);

                $('#saveButton').on('click', function () {
                    saveSettings().done(function () {
                        swal({
                            title: 'Saved',
                            text: 'AI settings have been updated.',
                            type: 'success'
                        }, function () {
                            location.reload();
                        });
                    }).fail(function (jqXHR) {
                        showError(jqXHR, 'save');
                    });
                });

                $('#testButton').on('click', function () {
                    saveSettings().done(runTest).fail(function (jqXHR) {
                        showError(jqXHR, 'save');
                    });
                });
            });
        })();
    </script>
@endsection
