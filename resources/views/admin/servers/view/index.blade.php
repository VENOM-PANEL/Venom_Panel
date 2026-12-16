@extends('layouts.admin')

@section('title')
    Server — {{ $server->name }}
@endsection

@section('content-header')
    <h1>{{ $server->name }}<small>{{ str_limit($server->description) }}</small></h1>
    <ol class="breadcrumb">
        <li><a href="{{ route('admin.index') }}">Admin</a></li>
        <li><a href="{{ route('admin.servers') }}">Servers</a></li>
        <li class="active">{{ $server->name }}</li>
    </ol>
@endsection

@section('content')
@php
    $installed = $server->isInstalled();
    $suspended = $server->isSuspended();
    $allocation = $server->allocation;
    $state = $suspended ? 'suspended' : ($installed ? 'installed' : 'installing');
@endphp

<style>
    .sv-hero { position: relative; overflow: hidden; display: flex; flex-wrap: wrap; align-items: center; gap: 16px; border: 1px solid rgba(255,255,255,.08); background: linear-gradient(120deg, #0b1510, #07100b 70%); padding: 18px 20px; margin-bottom: 16px; }
    .sv-hero:before { content: ''; position: absolute; inset: 0 auto 0 0; width: 3px; background: #8ce600; }
    .sv-hero.suspended:before { background: #fbbf24; }
    .sv-hero.installing:before { background: #60a5fa; }
    .sv-hero-icon { width: 54px; height: 54px; flex: 0 0 54px; display: flex; align-items: center; justify-content: center; font-size: 20px; color: #07100b; background: linear-gradient(135deg, #b6f36a, #6fbf00); }
    .sv-hero-title h2 { margin: 0 0 3px; color: #f4f8f5; font-size: 21px; }
    .sv-hero-title p { margin: 0; color: #7b8a80; font-size: 11px; }
    .sv-hero-badges { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
    .sv-badge { border: 1px solid rgba(255,255,255,.12); padding: 2px 8px; font-size: 9px; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: #a9bcb0; }
    .sv-badge.ok { border-color: rgba(140,230,0,.35); color: #b6f36a; background: rgba(140,230,0,.08); }
    .sv-badge.warn { border-color: rgba(251,191,36,.35); color: #fcd34d; background: rgba(251,191,36,.08); }
    .sv-badge.info { border-color: rgba(96,165,250,.35); color: #93c5fd; background: rgba(96,165,250,.08); }
    .sv-hero-stats { margin-left: auto; display: grid; grid-template-columns: repeat(4, minmax(80px, 1fr)); gap: 10px; }
    .sv-stat { border-left: 1px solid rgba(255,255,255,.08); padding-left: 12px; }
    .sv-stat-label { font-size: 8px; letter-spacing: .16em; text-transform: uppercase; color: #718076; font-weight: 700; }
    .sv-stat-value { margin-top: 3px; font-size: 16px; color: #f4f8f5; font-weight: 600; line-height: 1.15; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
    .sv-stat-value small { font-size: 9px; color: #68766c; font-weight: 500; }
</style>

<div class="sv-hero {{ $state === 'installed' ? '' : $state }}">
    <div class="sv-hero-icon"><i class="fa fa-server"></i></div>
    <div class="sv-hero-title">
        <h2>{{ $server->name }}</h2>
        <p>{{ $server->user->username }} · {{ $server->node->name }} · {{ $server->egg->name }}</p>
        <div class="sv-hero-badges">
            <span class="sv-badge {{ $installed ? 'ok' : 'info' }}">{{ $installed ? 'installed' : 'installing' }}</span>
            @if ($suspended)
                <span class="sv-badge warn">suspended</span>
            @endif
            @if ($allocation)
                <span class="sv-badge">{{ $allocation->ip }}:{{ $allocation->port }}</span>
            @endif
            <span class="sv-badge">#{{ $server->id }}</span>
        </div>
    </div>
    <div class="sv-hero-stats">
        <div class="sv-stat">
            <div class="sv-stat-label">CPU</div>
            <div class="sv-stat-value">{{ $server->cpu === 0 ? '∞' : $server->cpu }}<small>%</small></div>
        </div>
        <div class="sv-stat">
            <div class="sv-stat-label">RAM</div>
            <div class="sv-stat-value">{{ $server->memory === 0 ? '∞' : number_format($server->memory) }}<small> MB</small></div>
        </div>
        <div class="sv-stat">
            <div class="sv-stat-label">Disk</div>
            <div class="sv-stat-value">{{ $server->disk === 0 ? '∞' : number_format($server->disk) }}<small> MB</small></div>
        </div>
        <div class="sv-stat">
            <div class="sv-stat-label">Limits</div>
            <div class="sv-stat-value">{{ $server->database_limit }}<small>db</small> {{ $server->allocation_limit }}<small>ip</small></div>
        </div>
    </div>
</div>

@include('admin.servers.partials.navigation')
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
                                <td>Internal Identifier</td>
                                <td><code>{{ $server->id }}</code></td>
                            </tr>
                            <tr>
                                <td>External Identifier</td>
                                @if(is_null($server->external_id))
                                    <td><span class="label label-default">Not Set</span></td>
                                @else
                                    <td><code>{{ $server->external_id }}</code></td>
                                @endif
                            </tr>
                            <tr>
                                <td>UUID / Docker Container ID</td>
                                <td><code>{{ $server->uuid }}</code></td>
                            </tr>
                            <tr>
                                <td>Current Egg</td>
                                <td>
                                    <a href="{{ route('admin.nests.view', $server->nest_id) }}">{{ $server->nest->name }}</a> ::
                                    <a href="{{ route('admin.nests.egg.view', $server->egg_id) }}">{{ $server->egg->name }}</a>
                                </td>
                            </tr>
                            <tr>
                                <td>Server Name</td>
                                <td>{{ $server->name }}</td>
                            </tr>
                            <tr>
                                <td>CPU Limit</td>
                                <td>
                                    @if($server->cpu === 0)
                                        <code>Unlimited</code>
                                    @else
                                        <code>{{ $server->cpu }}%</code>
                                    @endif
                                </td>
                            </tr>
                            <tr>
                                <td>CPU Pinning</td>
                                <td>
                                    @if($server->threads != null)
                                        <code>{{ $server->threads }}</code>
                                    @else
                                        <span class="label label-default">Not Set</span>
                                    @endif
                                </td>
                            </tr>
                            <tr>
                                <td>Memory</td>
                                <td>
                                    @if($server->memory === 0)
                                        <code>Unlimited</code>
                                    @else
                                        <code>{{ $server->memory }}MiB</code>
                                    @endif
                                    /
                                    @if($server->swap === 0)
                                        <code data-toggle="tooltip" data-placement="top" title="Swap Space">Not Set</code>
                                    @elseif($server->swap === -1)
                                        <code data-toggle="tooltip" data-placement="top" title="Swap Space">Unlimited</code>
                                    @else
                                        <code data-toggle="tooltip" data-placement="top" title="Swap Space"> {{ $server->swap }}MiB</code>
                                    @endif
                                </td>
                            </tr>
                            <tr>
                                <td>Disk Space</td>
                                <td>
                                    @if($server->disk === 0)
                                        <code>Unlimited</code>
                                    @else
                                        <code>{{ $server->disk }}MiB</code>
                                    @endif
                                </td>
                            </tr>
                            <tr>
                                <td>Block IO Weight</td>
                                <td><code>{{ $server->io }}</code></td>
                            </tr>
                            <tr>
                                <td>Default Connection</td>
                                <td><code>{{ $server->allocation->ip }}:{{ $server->allocation->port }}</code></td>
                            </tr>
                            <tr>
                                <td>Connection Alias</td>
                                <td>
                                    @if($server->allocation->alias !== $server->allocation->ip)
                                        <code>{{ $server->allocation->alias }}:{{ $server->allocation->port }}</code>
                                    @else
                                        <span class="label label-default">No Alias Assigned</span>
                                    @endif
                                </td>
                            </tr>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-sm-4">
        <div class="box box-primary">
            <div class="box-body" style="padding-bottom: 0px;">
                <div class="row">
                    @if($server->isSuspended())
                        <div class="col-sm-12">
                            <div class="small-box bg-yellow">
                                <div class="inner">
                                    <h3 class="no-margin">Suspended</h3>
                                </div>
                            </div>
                        </div>
                    @endif
                    @if(!$server->isInstalled())
                        <div class="col-sm-12">
                            <div class="small-box {{ (! $server->isInstalled()) ? 'bg-blue' : 'bg-maroon' }}">
                                <div class="inner">
                                    <h3 class="no-margin">{{ (! $server->isInstalled()) ? 'Installing' : 'Install Failed' }}</h3>
                                </div>
                            </div>
                        </div>
                    @endif
                    <div class="col-sm-12">
                        <div class="small-box bg-gray">
                            <div class="inner">
                                <h3>{{ str_limit($server->user->username, 16) }}</h3>
                                <p>Server Owner</p>
                            </div>
                            <div class="icon"><i class="fa fa-user"></i></div>
                            <a href="{{ route('admin.users.view', $server->user->id) }}" class="small-box-footer">
                                More info <i class="fa fa-arrow-circle-right"></i>
                            </a>
                        </div>
                    </div>
                    <div class="col-sm-12">
                        <div class="small-box bg-gray">
                            <div class="inner">
                                <h3>{{ str_limit($server->node->name, 16) }}</h3>
                                <p>Server Node</p>
                            </div>
                            <div class="icon"><i class="fa fa-codepen"></i></div>
                            <a href="{{ route('admin.nodes.view', $server->node->id) }}" class="small-box-footer">
                                More info <i class="fa fa-arrow-circle-right"></i>
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
