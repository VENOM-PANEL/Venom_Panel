@extends('layouts.admin')

@section('title')
    Users
@endsection

@section('content-header')
    <h1>Users<small>Panel accounts, access and server ownership.</small></h1>
    <ol class="breadcrumb">
        <li><a href="{{ route('admin.index') }}">Admin</a></li>
        <li class="active">Users</li>
    </ol>
@endsection

@section('content')
    <style>
        .user-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(270px, 1fr)); gap: 14px; }
        .user-card { position: relative; display: flex; gap: 12px; border: 1px solid rgba(255,255,255,.08); background: #08110c; padding: 15px; overflow: hidden; }
        .user-card:before { content: ''; position: absolute; inset: 0 auto 0 0; width: 2px; background: #8ce600; }
        .user-card.admin:before { background: #fbbf24; }
        .user-avatar { width: 44px; height: 44px; flex: 0 0 44px; border: 1px solid rgba(255,255,255,.1); background: #0e1b13; color: #b6f36a; display: flex; align-items: center; justify-content: center; font-size: 18px; font-weight: 700; }
        .user-main { min-width: 0; flex: 1; }
        .user-main h3 { margin: 0 0 2px; font-size: 15px; }
        .user-main h3 a { color: #f4f8f5; }
        .user-sub { font-size: 10px; color: #718076; word-break: break-all; }
        .user-tags { display: flex; flex-wrap: wrap; gap: 5px; margin-top: 9px; }
        .user-tag { border: 1px solid rgba(255,255,255,.09); padding: 1px 6px; font-size: 8px; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: #8d9c92; }
        .user-tag.admin { border-color: rgba(251,191,36,.35); color: #fcd34d; background: rgba(251,191,36,.07); }
        .user-tag.ok { border-color: rgba(140,230,0,.3); color: #b6f36a; background: rgba(140,230,0,.06); }
        .user-tag.bad { border-color: rgba(239,68,68,.3); color: #fca5a5; background: rgba(239,68,68,.06); }
        .user-stats { display: flex; gap: 14px; margin-top: 10px; }
        .user-stat strong { display: block; font-size: 16px; color: #d7e3da; line-height: 1; }
        .user-stat span { font-size: 8px; letter-spacing: .12em; text-transform: uppercase; color: #718076; }
        .user-actions { position: absolute; right: 10px; top: 10px; display: flex; gap: 8px; }
        .user-actions a { color: #718076; }
        .user-actions a:hover { color: #b6f36a; }
    </style>

    <div class="row">
        <div class="col-xs-12">
            <div class="box box-primary">
                <div class="box-header with-border">
                    <h3 class="box-title">Accounts</h3>
                    <div class="box-tools">
                        <form action="{{ route('admin.users') }}" method="GET">
                            <div class="input-group input-group-sm" style="width:290px;">
                                <input type="text" name="filter[email]" class="form-control pull-right" value="{{ request()->input('filter.email') }}" placeholder="Search by email">
                                <div class="input-group-btn">
                                    <button type="submit" class="btn btn-default"><i class="fa fa-search"></i></button>
                                    <a href="{{ route('admin.users.new') }}" class="btn btn-sm btn-primary">Create New</a>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
                <div class="box-body">
                    <div class="user-grid">
                        @forelse ($users as $user)
                            <div class="user-card {{ $user->root_admin ? 'admin' : '' }}">
                                <div class="user-avatar">
                                    @if ($user->avatar)
                                        <img src="{{ $user->avatar }}" alt="{{ $user->username }}" style="width:100%;height:100%;object-fit:cover;">
                                    @else
                                        {{ strtoupper(substr($user->username ?: $user->email, 0, 1)) }}
                                    @endif
                                </div>
                                <div class="user-main">
                                    <h3><a href="{{ route('admin.users.view', $user->id) }}">{{ trim($user->name_first . ' ' . $user->name_last) ?: $user->username }}</a></h3>
                                    <div class="user-sub">{{ $user->email }}</div>
                                    <div class="user-sub">@ {{ $user->username }}</div>
                                    <div class="user-tags">
                                        @if ($user->root_admin)
                                            <span class="user-tag admin"><i class="fa fa-star"></i> Administrator</span>
                                        @else
                                            <span class="user-tag">Client</span>
                                        @endif
                                        <span class="user-tag {{ $user->use_totp ? 'ok' : 'bad' }}">
                                            <i class="fa fa-{{ $user->use_totp ? 'lock' : 'unlock' }}"></i> 2FA
                                        </span>
                                    </div>
                                    <div class="user-stats">
                                        <div class="user-stat"><strong>{{ $user->servers_count }}</strong><span>Owned</span></div>
                                        <div class="user-stat"><strong>{{ $user->subuser_of_count }}</strong><span>Shared</span></div>
                                        <div class="user-stat"><strong>#{{ $user->id }}</strong><span>ID</span></div>
                                    </div>
                                </div>
                                <div class="user-actions">
                                    <a href="{{ route('admin.users.view', $user->id) }}" title="Edit user"><i class="fa fa-wrench"></i></a>
                                    @if ($user->servers_count > 0)
                                        <a href="{{ route('admin.servers', ['filter[owner_id]' => $user->id]) }}" title="View servers"><i class="fa fa-server"></i></a>
                                    @endif
                                </div>
                            </div>
                        @empty
                            <p class="text-muted">No users matched your search.</p>
                        @endforelse
                    </div>
                </div>
                @if ($users->hasPages())
                    <div class="box-footer with-border">
                        <div class="col-md-12 text-center">{!! $users->appends(['filter' => Request::input('filter')])->render() !!}</div>
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection
