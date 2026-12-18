@extends('layouts.admin')
@include('partials/admin.settings.nav', ['activeTab' => 'status'])

@section('title')
    Status Page
@endsection

@section('content-header')
    <h1>Status Page<small>Public node/server/VPS status page settings.</small></h1>
    <ol class="breadcrumb">
        <li><a href="{{ route('admin.index') }}">Admin</a></li>
        <li class="active">Settings</li>
    </ol>
@endsection

@section('content')
    @yield('settings::nav')
    <div class="row">
        <div class="col-xs-12">
            <form action="{{ route('admin.settings.status') }}" method="POST">
                <div class="box">
                    <div class="box-header with-border">
                        <h3 class="box-title">Status Page</h3>
                    </div>
                    <div class="box-body">
                        <div class="row">
                            <div class="form-group col-md-4">
                                <label class="control-label">Enable Status Page</label>
                                <div>
                                    <select name="status:enabled" class="form-control">
                                        <option value="true" @if(old('status:enabled', $enabled) === 'true') selected @endif>Enabled</option>
                                        <option value="false" @if(old('status:enabled', $enabled) === 'false') selected @endif>Disabled</option>
                                    </select>
                                    <p class="text-muted small">Public URL: <code>{{ url('/status') }}</code></p>
                                </div>
                            </div>
                            <div class="form-group col-md-4">
                                <label class="control-label">Maintenance Banner</label>
                                <div>
                                    <select name="status:maintenance" class="form-control">
                                        <option value="false" @if(old('status:maintenance', $maintenance) === 'false') selected @endif>Off</option>
                                        <option value="true" @if(old('status:maintenance', $maintenance) === 'true') selected @endif>On</option>
                                    </select>
                                    <p class="text-muted small">Shows a maintenance indicator on the status page.</p>
                                </div>
                            </div>
                            <div class="form-group col-md-4">
                                <label class="control-label">Page Title</label>
                                <div>
                                    <input type="text" class="form-control" name="status:title" value="{{ old('status:title', $title) }}" />
                                    <p class="text-muted small">Shown at the top of the public status page.</p>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="form-group col-md-12">
                                <label class="control-label">Notice / Incident Message</label>
                                <div>
                                    <textarea name="status:notice" class="form-control" rows="4" placeholder="Optional message shown to all visitors...">{{ old('status:notice', $notice) }}</textarea>
                                    <p class="text-muted small">Leave empty to hide. Plain text (line breaks supported).</p>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="box-footer">
                        {!! csrf_field() !!}
                        <button type="submit" class="btn btn-sm btn-primary pull-right">Save</button>
                        <a href="{{ route('status') }}" target="_blank" class="btn btn-sm btn-default">Open Status Page</a>
                    </div>
                </div>
            </form>
        </div>
    </div>
@endsection
