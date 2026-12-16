@extends('layouts.admin')

@section('title')
    Administration
@endsection

@section('content-header')
    <h1>Control Deck<small>Live state of this Venom installation.</small></h1>
    <ol class="breadcrumb">
        <li><a href="{{ route('admin.index') }}">Admin</a></li>
        <li class="active">Overview</li>
    </ol>
@endsection

@section('content')
<div class="venom-admin-hero">
    <div class="venom-admin-hero__copy">
        <p class="venom-admin-kicker">Venom / operations</p>
        <h2>ADMIN <span>CONTROL</span></h2>
        <p>Servers, nodes, nests and users across this installation. Everything below is live panel state.</p>
    </div>
    <div class="venom-admin-hero__meta">
        <div>
            <span>Version</span>
            <strong>{{ config('app.version') }}</strong>
        </div>
        <div>
            <span>Build</span>
            <strong>{{ $version->isLatestPanel() ? 'CURRENT' : 'UPDATE' }}</strong>
        </div>
        <div>
            <span>Status</span>
            <strong class="{{ $version->isLatestPanel() ? 'is-ok' : 'is-warn' }}">
                {{ $version->isLatestPanel() ? 'NOMINAL' : 'ATTENTION' }}
            </strong>
        </div>
    </div>
</div>

<div class="venom-admin-stats">
    <a href="{{ route('admin.servers') }}" class="venom-admin-stat">
        <span class="venom-admin-stat__index">01</span>
        <span class="venom-admin-stat__label">Servers</span>
        <strong>{{ str_pad((string) $counts['servers'], 2, '0', STR_PAD_LEFT) }}</strong>
        <span class="venom-admin-stat__link">Manage &rarr;</span>
    </a>
    <a href="{{ route('admin.users') }}" class="venom-admin-stat">
        <span class="venom-admin-stat__index">02</span>
        <span class="venom-admin-stat__label">Users</span>
        <strong>{{ str_pad((string) $counts['users'], 2, '0', STR_PAD_LEFT) }}</strong>
        <span class="venom-admin-stat__link">Manage &rarr;</span>
    </a>
    <a href="{{ route('admin.nodes') }}" class="venom-admin-stat">
        <span class="venom-admin-stat__index">03</span>
        <span class="venom-admin-stat__label">Nodes</span>
        <strong>{{ str_pad((string) $counts['nodes'], 2, '0', STR_PAD_LEFT) }}</strong>
        <span class="venom-admin-stat__link">Inspect &rarr;</span>
    </a>
    <a href="{{ route('admin.nests') }}" class="venom-admin-stat">
        <span class="venom-admin-stat__index">04</span>
        <span class="venom-admin-stat__label">Nests</span>
        <strong>{{ str_pad((string) $counts['nests'], 2, '0', STR_PAD_LEFT) }}</strong>
        <span class="venom-admin-stat__link">Templates &rarr;</span>
    </a>
</div>

<div class="row">
    <div class="col-md-8">
        <div class="box venom-admin-panel">
            <div class="box-header with-border">
                <h3 class="box-title">Quick Actions</h3>
            </div>
            <div class="box-body">
                <div class="venom-admin-actions">
                    <a href="{{ route('admin.servers') }}"><i class="fa fa-server"></i><span>Servers</span><em>01</em></a>
                    <a href="{{ route('admin.users') }}"><i class="fa fa-users"></i><span>Users</span><em>02</em></a>
                    <a href="{{ route('admin.nodes') }}"><i class="fa fa-sitemap"></i><span>Nodes</span><em>03</em></a>
                    <a href="{{ route('admin.nests') }}"><i class="fa fa-th-large"></i><span>Nests</span><em>04</em></a>
                    <a href="{{ route('admin.databases') }}"><i class="fa fa-database"></i><span>Databases</span><em>05</em></a>
                    <a href="{{ route('admin.settings') }}"><i class="fa fa-wrench"></i><span>Settings</span><em>06</em></a>
                </div>
                <p class="venom-admin-note">
                    <i class="fa fa-database"></i>
                    {{ $counts['databases'] }} server database{{ $counts['databases'] === 1 ? '' : 's' }} provisioned
                    across {{ $counts['nodes'] }} node{{ $counts['nodes'] === 1 ? '' : 's' }}.
                </p>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="box venom-admin-panel">
            <div class="box-header with-border">
                <h3 class="box-title">System Information</h3>
            </div>
            <div class="box-body">
                <p class="venom-admin-system">
                    Running <strong>Venom Panel</strong>
                    <code>{{ config('app.version') }}</code>.
                </p>
                @unless ($version->isLatestPanel())
                    <p class="venom-admin-system is-warn">
                        Core update available: <code>{{ $version->getPanel() }}</code>.
                    </p>
                @endunless
                <p class="venom-admin-note">
                    User-facing branding is Venom. Upstream MIT license and internal identifiers remain intact.
                </p>
            </div>
        </div>
    </div>
</div>
@endsection
