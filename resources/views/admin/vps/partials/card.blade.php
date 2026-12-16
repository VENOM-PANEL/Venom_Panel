@php
    $state = strtolower((string) ($instance['state'] ?? 'unknown'));
    $error = $instance['error'] ?? null;
@endphp
<div class="vm-card {{ in_array($state, ['running', 'stopped', 'error', 'provisioning'], true) ? ($state === 'running' ? '' : $state) : '' }}"
     data-vm-uuid="{{ $instance['uuid'] ?? '' }}">
    <div class="vm-card-head">
        <div>
            <h3>{{ $instance['name'] ?? 'VPS' }}</h3>
            <div class="meta">
                {{ $instance['hostname'] ?? '' }} · {{ strtoupper((string) ($instance['os'] ?? '')) }} · {{ $instance['image'] ?? '' }}
            </div>
        </div>
        <span class="vm-pill {{ $state }}">{{ $state }}</span>
    </div>
    <div class="vm-specs">
        <div><div class="vm-spec-label">CPU</div><div class="vm-spec-value">{{ $instance['vcpu'] ?? '—' }} vCPU</div></div>
        <div><div class="vm-spec-label">RAM</div><div class="vm-spec-value">{{ $instance['memory_mb'] ?? '—' }} MB</div></div>
        <div><div class="vm-spec-label">Disk</div><div class="vm-spec-value">{{ $instance['disk_gb'] ?? '—' }} GB</div></div>
        <div><div class="vm-spec-label">Accel</div><div class="vm-spec-value">{{ strtoupper((string) ($instance['accel'] ?? '—')) }}</div></div>
    </div>
    <div class="vm-endpoints">
        @if(($instance['os'] ?? 'linux') === 'linux')
            SSH <code>{{ $instance['ssh_port'] ?? '—' }}</code> → guest :22
        @else
            RDP <code>{{ $instance['rdp_port'] ?? '—' }}</code> → guest :3389
        @endif
        · VNC <code>127.0.0.1:{{ $instance['vnc_port'] ?? '—' }}</code>
        @if(!empty($instance['vnc_password']))
            · password <code>{{ $instance['vnc_password'] }}</code>
        @endif
        <br><span class="text-muted">Disk on host: {{ number_format(((float) ($instance['disk_bytes'] ?? 0)) / 1073741824, 2) }} GiB</span>
    </div>
    @if($error)
        <div class="vm-error">{{ $error }}</div>
    @endif
    <div class="vm-actions">
        @if($state === 'running')
            <button class="btn btn-xs btn-warning vm-action" data-action="stop" data-uuid="{{ $instance['uuid'] }}">Stop</button>
            <button class="btn btn-xs btn-default vm-action" data-action="reboot" data-uuid="{{ $instance['uuid'] }}">Reboot</button>
        @else
            <button class="btn btn-xs btn-success vm-action" data-action="start" data-uuid="{{ $instance['uuid'] }}">Start</button>
        @endif
        <button class="btn btn-xs btn-default vm-action" data-action="reinstall" data-uuid="{{ $instance['uuid'] }}">Reinstall</button>
        <button class="btn btn-xs btn-default vm-log-btn" data-uuid="{{ $instance['uuid'] }}"><i class="fa fa-terminal"></i> Console</button>
        <button class="btn btn-xs btn-danger vm-action" data-action="destroy" data-uuid="{{ $instance['uuid'] }}">Delete</button>
    </div>
</div>
