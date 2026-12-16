@extends('layouts.admin')
@include('partials/admin.settings.nav', ['activeTab' => 'appearance'])

@section('title')
    Appearance
@endsection

@section('content-header')
    <h1>Appearance<small>Customize the panel and login backgrounds.</small></h1>
    <ol class="breadcrumb">
        <li><a href="{{ route('admin.index') }}">Admin</a></li>
        <li><a href="{{ route('admin.settings') }}">Settings</a></li>
        <li class="active">Appearance</li>
    </ol>
@endsection

@section('content')
    @yield('settings::nav')
    <div class="row">
        <div class="col-xs-12">
            <div class="box">
                <div class="box-header with-border">
                    <h3 class="box-title">Backgrounds</h3>
                </div>
                <form action="{{ route('admin.settings.appearance') }}" method="POST" enctype="multipart/form-data">
                    <div class="box-body">
                        <p class="text-muted">
                            Upload a photo or an animated <strong>GIF</strong>, or paste a direct image URL.
                            Uploaded files are stored in <code>public/backgrounds</code>. Recommended size:
                            1920×1080 or larger. Maximum upload size: 15&nbsp;MB.
                        </p>

                        <div class="row">
                            <div class="col-md-6">
                                <h4>Panel background</h4>
                                @php($panelBackground = config('appearance.panel_background'))
                                @if($panelBackground)
                                    <div style="height: 160px; margin-bottom: 12px; border: 1px solid #2a3a30; background: #080d0b url('{{ $panelBackground }}') center/cover no-repeat;"></div>
                                @else
                                    <div class="text-center text-muted" style="height: 160px; line-height: 160px; margin-bottom: 12px; border: 1px dashed #2a3a30;">
                                        No panel background set — using the default Venom theme.
                                    </div>
                                @endif
                                <div class="form-group">
                                    <label class="control-label">Image URL (photo or GIF)</label>
                                    <input type="text" class="form-control" name="appearance:panel_background"
                                           value="{{ old('appearance:panel_background') }}"
                                           placeholder="{{ $panelBackground ?: 'https://example.com/background.gif' }}" />
                                    <p class="text-muted"><small>Leave blank to keep the current background. Use a direct image URL ending in .jpg, .png, .webp or .gif.</small></p>
                                </div>
                                <div class="form-group">
                                    <label class="control-label">Upload image or GIF</label>
                                    <input type="file" class="form-control" name="panel_background_file" accept="image/*,.gif" />
                                </div>
                                <div class="checkbox">
                                    <label>
                                        <input type="checkbox" name="clear_panel_background" value="1" @if(old('clear_panel_background')) checked @endif>
                                        Remove the panel background
                                    </label>
                                </div>
                                <div class="form-group">
                                    <label class="control-label">Dark overlay: <span id="panel-overlay-value">{{ (int) config('appearance.panel_overlay', 65) }}</span>%</label>
                                    <input type="range" class="form-control" name="appearance:panel_overlay" min="0" max="100" step="1"
                                           value="{{ (int) config('appearance.panel_overlay', 65) }}"
                                           oninput="document.getElementById('panel-overlay-value').textContent = this.value;" />
                                    <p class="text-muted"><small>Higher values keep text readable over busy images. 0% shows the image with no darkening.</small></p>
                                </div>
                            </div>

                            <div class="col-md-6">
                                <h4>Login background</h4>
                                @php($loginBackground = config('appearance.login_background'))
                                @if($loginBackground)
                                    <div style="height: 160px; margin-bottom: 12px; border: 1px solid #2a3a30; background: #080d0b url('{{ $loginBackground }}') center/cover no-repeat;"></div>
                                @else
                                    <div class="text-center text-muted" style="height: 160px; line-height: 160px; margin-bottom: 12px; border: 1px dashed #2a3a30;">
                                        No login background set — using the default Venom theme.
                                    </div>
                                @endif
                                <div class="form-group">
                                    <label class="control-label">Image URL (photo or GIF)</label>
                                    <input type="text" class="form-control" name="appearance:login_background"
                                           value="{{ old('appearance:login_background') }}"
                                           placeholder="{{ $loginBackground ?: 'https://example.com/login.gif' }}" />
                                    <p class="text-muted"><small>Leave blank to keep the current background.</small></p>
                                </div>
                                <div class="form-group">
                                    <label class="control-label">Upload image or GIF</label>
                                    <input type="file" class="form-control" name="login_background_file" accept="image/*,.gif" />
                                </div>
                                <div class="checkbox">
                                    <label>
                                        <input type="checkbox" name="clear_login_background" value="1" @if(old('clear_login_background')) checked @endif>
                                        Remove the login background
                                    </label>
                                </div>
                                <div class="form-group">
                                    <label class="control-label">Dark overlay: <span id="login-overlay-value">{{ (int) config('appearance.login_overlay', 70) }}</span>%</label>
                                    <input type="range" class="form-control" name="appearance:login_overlay" min="0" max="100" step="1"
                                           value="{{ (int) config('appearance.login_overlay', 70) }}"
                                           oninput="document.getElementById('login-overlay-value').textContent = this.value;" />
                                    <p class="text-muted"><small>Applied behind the login card so the form stays readable.</small></p>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="box-footer">
                        {!! csrf_field() !!}
                        <input type="hidden" name="_method" value="PATCH">
                        <button type="submit" class="btn btn-sm btn-primary pull-right">Save Appearance</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection
