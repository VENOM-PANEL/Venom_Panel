@extends('layouts.admin')

@section('title')
    Manage User: {{ $user->username }}
@endsection

@section('content-header')
    <h1>{{ $user->name_first }} {{ $user->name_last }}<small>{{ $user->username }}</small></h1>
    <ol class="breadcrumb">
        <li><a href="{{ route('admin.index') }}">Admin</a></li>
        <li><a href="{{ route('admin.users') }}">Users</a></li>
        <li class="active">{{ $user->username }}</li>
    </ol>
@endsection

@section('content')
    @php
        $initials = strtoupper(mb_substr($user->name_first ?: $user->username, 0, 1) . mb_substr($user->name_last ?: '', 0, 1));
        $running = $servers->filter(fn ($server) => $server->status === 'running')->count();
        $memory = $servers->sum('memory');
        $disk = $servers->sum('disk');
    @endphp

    <style>
        .up-hero { display: flex; flex-wrap: wrap; align-items: center; gap: 16px; border: 1px solid rgba(255,255,255,.08); background: linear-gradient(120deg, #0b1510, #07100b 70%); padding: 18px 20px; margin-bottom: 16px; position: relative; overflow: hidden; }
        .up-hero:before { content: ''; position: absolute; inset: 0 auto 0 0; width: 3px; background: #8ce600; }
        .up-avatar { width: 62px; height: 62px; flex: 0 0 62px; display: flex; align-items: center; justify-content: center; font-size: 22px; font-weight: 700; color: #07100b; background: linear-gradient(135deg, #b6f36a, #6fbf00); }
        .up-title h2 { margin: 0 0 3px; color: #f4f8f5; font-size: 22px; }
        .up-title p { margin: 0; color: #7b8a80; font-size: 11px; }
        .up-badges { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
        .up-badge { border: 1px solid rgba(255,255,255,.12); padding: 2px 8px; font-size: 9px; font-weight: 700; letter-spacing: .12em; text-transform: uppercase; color: #a9bcb0; }
        .up-badge.admin { border-color: rgba(140,230,0,.35); color: #b6f36a; background: rgba(140,230,0,.08); }
        .up-badge.totp { border-color: rgba(96,165,250,.35); color: #93c5fd; background: rgba(96,165,250,.08); }
        .up-stats { margin-left: auto; display: grid; grid-template-columns: repeat(4, minmax(86px, 1fr)); gap: 10px; }
        .up-stat { border-left: 1px solid rgba(255,255,255,.08); padding-left: 12px; }
        .up-stat-label { font-size: 8px; letter-spacing: .16em; text-transform: uppercase; color: #718076; font-weight: 700; }
        .up-stat-value { margin-top: 3px; font-size: 18px; color: #f4f8f5; font-weight: 600; line-height: 1.1; }
        .up-stat-value small { font-size: 10px; color: #68766c; }
        .up-panel { border: 1px solid rgba(255,255,255,.08); background: #08110c; margin-bottom: 16px; }
        .up-panel-head { display: flex; align-items: center; gap: 8px; padding: 12px 16px; border-bottom: 1px solid rgba(255,255,255,.06); }
        .up-panel-head h3 { margin: 0; color: #e8f1ea; font-size: 13px; letter-spacing: .03em; }
        .up-panel-head i { color: #8ce600; }
        .up-panel-body { padding: 16px; }
        .up-panel label { color: #8fa398; font-size: 10px; letter-spacing: .1em; text-transform: uppercase; font-weight: 700; }
        .up-panel .form-control { background: #0b1510; border-color: rgba(255,255,255,.12); color: #e8f1ea; }
        .up-panel .form-control:focus { border-color: rgba(140,230,0,.45); box-shadow: none; }
        .up-panel .text-muted { color: #6f7d73 !important; }
        .up-servers { width: 100%; border-collapse: collapse; }
        .up-servers th, .up-servers td { padding: 9px 10px; border-bottom: 1px solid rgba(255,255,255,.05); font-size: 11px; }
        .up-servers th { color: #738178; font-size: 8px; letter-spacing: .15em; text-transform: uppercase; }
        .up-servers td { color: #c8d3cb; }
        .up-servers a { color: #b6f36a; }
        .up-servers .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 10px; color: #9fb0a4; }
        .up-pill { display: inline-block; border: 1px solid rgba(255,255,255,.12); padding: 1px 6px; font-size: 8px; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; }
        .up-pill.on { border-color: rgba(140,230,0,.35); color: #b6f36a; background: rgba(140,230,0,.08); }
        .up-pill.off { color: #94a3b8; }
        .up-danger { border-color: rgba(239,68,68,.25); }
        .up-danger .up-panel-head h3, .up-danger .up-panel-head i { color: #fca5a5; }
        .up-empty { padding: 18px; text-align: center; color: #7b8a80; font-size: 12px; }
        .up-save { position: sticky; bottom: 0; z-index: 5; display: flex; justify-content: flex-end; gap: 8px; padding: 12px 0; background: linear-gradient(to top, rgba(7,16,11,.96), rgba(7,16,11,0)); }
    </style>

    <div class="up-hero">
        <div class="up-avatar">
            @if ($user->avatar)
                <img src="{{ $user->avatar }}" alt="{{ $user->username }}" style="width:100%;height:100%;object-fit:cover;">
            @else
                {{ $initials ?: '?' }}
            @endif
        </div>
        <div class="up-title">
            <h2>{{ $user->name_first }} {{ $user->name_last }}</h2>
            <p>{{ $user->username }} · {{ $user->email }}</p>
            <div class="up-badges">
                <span class="up-badge {{ $user->root_admin ? 'admin' : '' }}">{{ $user->root_admin ? 'administrator' : 'client' }}</span>
                @if ($user->use_totp)
                    <span class="up-badge totp">2FA enabled</span>
                @endif
                <span class="up-badge">joined {{ $user->created_at ? $user->created_at->format('M j, Y') : 'unknown' }}</span>
            </div>
        </div>
        <div class="up-stats">
            <div class="up-stat">
                <div class="up-stat-label">Servers</div>
                <div class="up-stat-value">{{ $servers->count() }}</div>
            </div>
            <div class="up-stat">
                <div class="up-stat-label">Running</div>
                <div class="up-stat-value">{{ $running }}</div>
            </div>
            <div class="up-stat">
                <div class="up-stat-label">RAM</div>
                <div class="up-stat-value">{{ number_format($memory / 1024, 1) }}<small> GB</small></div>
            </div>
            <div class="up-stat">
                <div class="up-stat-label">Disk</div>
                <div class="up-stat-value">{{ number_format($disk / 1024, 1) }}<small> GB</small></div>
            </div>
        </div>
    </div>

    <form action="{{ route('admin.users.view', $user->id) }}" method="post" enctype="multipart/form-data">
        {!! csrf_field() !!}
        {!! method_field('PATCH') !!}

        <div class="row">
            <div class="col-md-8">
                <div class="up-panel">
                    <div class="up-panel-head">
                        <i class="fa fa-id-card"></i>
                        <h3>Identity</h3>
                    </div>
                    <div class="up-panel-body">
                        <div class="row">
                            <div class="col-sm-12">
                                <div class="form-group">
                                    <label>Profile photo</label>
                                    <div style="display:flex;align-items:center;gap:12px;">
                                        <div class="up-avatar" style="width:56px;height:56px;">
                                            @if ($user->avatar)
                                                <img src="{{ $user->avatar }}" alt="{{ $user->username }}" style="width:100%;height:100%;object-fit:cover;">
                                            @else
                                                {{ $initials ?: '?' }}
                                            @endif
                                        </div>
                                        <div style="flex:1;min-width:0;">
                                            <input type="file" name="avatar" accept="image/png,image/jpeg,image/webp,image/gif">
                                            <p class="text-muted small" style="margin:4px 0 0;">PNG, JPEG, WebP or GIF up to 4 MB. Uploading replaces the current photo.</p>
                                        </div>
                                        @if ($user->avatar)
                                            <label class="text-muted small" style="white-space:nowrap;">
                                                <input type="checkbox" name="remove_avatar" value="1"> Remove
                                            </label>
                                        @endif
                                    </div>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="form-group">
                                    <label for="email">Email</label>
                                    <input type="email" id="email" name="email" value="{{ $user->email }}" class="form-control form-autocomplete-stop">
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="form-group">
                                    <label for="username">Username</label>
                                    <input type="text" id="username" name="username" value="{{ $user->username }}" class="form-control form-autocomplete-stop">
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="form-group">
                                    <label for="name_first">First name</label>
                                    <input type="text" id="name_first" name="name_first" value="{{ $user->name_first }}" class="form-control form-autocomplete-stop">
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="form-group">
                                    <label for="name_last">Last name</label>
                                    <input type="text" id="name_last" name="name_last" value="{{ $user->name_last }}" class="form-control form-autocomplete-stop">
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="form-group" style="margin-bottom:0;">
                                    <label for="language">Default language</label>
                                    <select id="language" name="language" class="form-control">
                                        @foreach ($languages as $key => $value)
                                            <option value="{{ $key }}" @if ($user->language === $key) selected @endif>{{ $value }}</option>
                                        @endforeach
                                    </select>
                                    <p class="text-muted small" style="margin-top:4px;">Used when rendering the panel for this user.</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="up-panel">
                    <div class="up-panel-head">
                        <i class="fa fa-server"></i>
                        <h3>Owned servers</h3>
                    </div>
                    @if ($servers->count())
                        <div class="table-responsive">
                            <table class="up-servers">
                                <thead>
                                    <tr>
                                        <th>Server</th>
                                        <th>Node</th>
                                        <th>Egg</th>
                                        <th>Address</th>
                                        <th>RAM</th>
                                        <th>Disk</th>
                                        <th>State</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($servers as $server)
                                        <tr>
                                            <td><a href="{{ route('admin.servers.view', $server->id) }}">{{ $server->name }}</a></td>
                                            <td>{{ $server->node?->name ?? '—' }}</td>
                                            <td class="mono">{{ $server->egg?->name ?? '—' }}</td>
                                            <td class="mono">{{ $server->allocation ? $server->allocation->ip . ':' . $server->allocation->port : '—' }}</td>
                                            <td class="mono">{{ number_format($server->memory) }} MB</td>
                                            <td class="mono">{{ number_format($server->disk) }} MB</td>
                                            <td><span class="up-pill {{ $server->status === 'running' ? 'on' : 'off' }}">{{ $server->status ?? 'unknown' }}</span></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <div class="up-empty">This account does not own any servers yet.</div>
                    @endif
                </div>
            </div>

            <div class="col-md-4">
                <div class="up-panel">
                    <div class="up-panel-head">
                        <i class="fa fa-lock"></i>
                        <h3>Security</h3>
                    </div>
                    <div class="up-panel-body">
                        <div class="form-group">
                            <label for="password">New password</label>
                            <input type="password" id="password" name="password" class="form-control form-autocomplete-stop" placeholder="Leave blank to keep current">
                            <p class="text-muted small" style="margin-top:4px;">The user will not be notified when you change their password.</p>
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label>Two-factor authentication</label>
                            <div class="text-muted small">
                                {{ $user->use_totp ? 'Enabled for this account.' : 'Not enabled. The user can turn it on from their account settings.' }}
                            </div>
                        </div>
                    </div>
                </div>

                <div class="up-panel">
                    <div class="up-panel-head">
                        <i class="fa fa-shield"></i>
                        <h3>Permissions</h3>
                    </div>
                    <div class="up-panel-body">
                        <div class="form-group">
                            <label for="root_admin">Administrator</label>
                            <select id="root_admin" name="root_admin" class="form-control">
                                <option value="0">@lang('strings.no')</option>
                                <option value="1" {{ $user->root_admin ? 'selected' : '' }}>@lang('strings.yes')</option>
                            </select>
                            <p class="text-muted small" style="margin-top:4px;">Grants full access to every node, server, user and panel setting.</p>
                        </div>
                        <div class="form-group">
                            <label for="allow_vps">VPS deployment</label>
                            <select id="allow_vps" name="allow_vps" class="form-control">
                                <option value="1" {{ $user->allow_vps ? 'selected' : '' }}>Allowed</option>
                                <option value="0" {{ ! $user->allow_vps ? 'selected' : '' }}>Blocked</option>
                            </select>
                            <p class="text-muted small" style="margin-top:4px;">Lets this user open <code>/vps</code> and deploy machines from the catalogue.</p>
                        </div>
                        <div class="form-group">
                            <label>VPS limits <span class="text-muted">(blank = server default)</span></label>
                            <div class="row">
                                <div class="col-xs-4">
                                    <input type="number" min="0" max="100" id="vps_max_instances" name="vps_max_instances" class="form-control" placeholder="2" value="{{ $user->vps_max_instances }}">
                                    <p class="text-muted small" style="margin:3px 0 0;">VMs</p>
                                </div>
                                <div class="col-xs-4">
                                    <input type="number" min="0" max="1048576" id="vps_max_memory_mb" name="vps_max_memory_mb" class="form-control" placeholder="2048" value="{{ $user->vps_max_memory_mb }}">
                                    <p class="text-muted small" style="margin:3px 0 0;">MB RAM</p>
                                </div>
                                <div class="col-xs-4">
                                    <input type="number" min="0" max="1048576" id="vps_max_disk_gb" name="vps_max_disk_gb" class="form-control" placeholder="60" value="{{ $user->vps_max_disk_gb }}">
                                    <p class="text-muted small" style="margin:3px 0 0;">GB disk</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="up-panel">
                    <div class="up-panel-head">
                        <i class="fa fa-clock-o"></i>
                        <h3>Account</h3>
                    </div>
                    <div class="up-panel-body">
                        <div class="text-muted small" style="line-height:1.9;">
                            <div>User ID <span class="mono">{{ $user->id }}</span></div>
                            <div>UUID <span class="mono" style="word-break:break-all;">{{ $user->uuid }}</span></div>
                            <div>Created {{ $user->created_at ? $user->created_at->diffForHumans() : 'unknown' }}</div>
                            <div>Updated {{ $user->updated_at ? $user->updated_at->diffForHumans() : 'unknown' }}</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="up-save">
            <a href="{{ route('admin.users') }}" class="btn btn-default btn-sm">Cancel</a>
            <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-save"></i> Save changes</button>
        </div>
    </form>

    <div class="row" style="margin-top:8px;">
        <div class="col-xs-12">
            <div class="up-panel up-danger">
                <div class="up-panel-head">
                    <i class="fa fa-trash"></i>
                    <h3>Delete user</h3>
                </div>
                <div class="up-panel-body">
                    <p class="text-muted small" style="margin:0 0 10px;">
                        The account can only be deleted when it owns no servers. This action cannot be undone.
                    </p>
                    <form action="{{ route('admin.users.view', $user->id) }}" method="POST">
                        {!! csrf_field() !!}
                        {!! method_field('DELETE') !!}
                        <button type="submit" class="btn btn-sm btn-danger" {{ $servers->count() < 1 ? '' : 'disabled' }}>
                            <i class="fa fa-trash"></i> Delete user
                        </button>
                        @if ($servers->count() > 0)
                            <span class="text-muted small" style="margin-left:8px;">Remove or transfer this user's servers first.</span>
                        @endif
                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection
