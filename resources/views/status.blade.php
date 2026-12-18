<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $settings['title'] }} | {{ config('app.name', 'Venom') }}</title>
    <style>
        :root{--bg:#070b09;--panel:#0e1512;--panel2:#121c18;--line:#1f2f28;--text:#e8f2ec;--muted:#8ea39a;--green:#8ce600;--red:#ff6b6b;--amber:#f6c453}
        *{box-sizing:border-box} body{margin:0;font-family:Inter,ui-sans-serif,system-ui,-apple-system,sans-serif;background:radial-gradient(1200px 500px at 20% -10%,rgba(140,230,0,.12),transparent),var(--bg);color:var(--text)}
        .wrap{max-width:1280px;margin:0 auto;padding:28px 18px 60px}
        .top{display:flex;gap:16px;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;margin-bottom:22px}
        .brand{font-size:11px;letter-spacing:.28em;text-transform:uppercase;color:var(--green);font-weight:700}
        h1{margin:8px 0 6px;font-size:34px;line-height:1.1} .sub{color:var(--muted);font-size:14px}
        .pill{display:inline-flex;align-items:center;gap:8px;padding:8px 14px;border:1px solid var(--line);background:#0b1210;font-size:12px;font-weight:700;letter-spacing:.08em;text-transform:uppercase}
        .dot{width:8px;height:8px;border-radius:50%;background:var(--green);box-shadow:0 0 12px rgba(140,230,0,.9)}
        .dot.red{background:var(--red);box-shadow:0 0 12px rgba(255,107,107,.8)} .dot.amber{background:var(--amber);box-shadow:none}
        .grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:20px 0}
        .card{background:linear-gradient(180deg,var(--panel2),var(--panel));border:1px solid var(--line);padding:16px}
        .k{font-size:10px;letter-spacing:.18em;text-transform:uppercase;color:var(--muted);font-weight:700}.v{margin-top:8px;font-size:28px;font-weight:700}
        .section{margin-top:22px;background:var(--panel);border:1px solid var(--line);overflow:hidden}
        .section-h{display:flex;justify-content:space-between;align-items:center;padding:14px 16px;border-bottom:1px solid var(--line);background:#0b1210}
        .section-h h2{margin:0;font-size:13px;letter-spacing:.16em;text-transform:uppercase}.count{color:var(--muted);font-size:12px}
        table{width:100%;border-collapse:collapse;font-size:13px} th,td{padding:11px 14px;text-align:left;border-bottom:1px solid #16221d;vertical-align:middle}
        th{font-size:10px;letter-spacing:.14em;text-transform:uppercase;color:var(--muted);font-weight:700;background:#0c1311}
        tr:last-child td{border-bottom:0} .muted{color:var(--muted)}
        .badge{display:inline-flex;align-items:center;gap:6px;padding:4px 9px;border:1px solid #274034;font-size:10px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#cfe8d8;background:#0f1916}
        .badge.green{border-color:#355a1a;color:#d9ff9a}.badge.red{border-color:#5a2a2a;color:#ffb0b0}.badge.amber{border-color:#5a4a1a;color:#ffe09a}
        .notice{margin-top:16px;padding:14px 16px;border:1px solid #3f4d1a;background:#151a0d;color:#e8f2bf;font-size:13px}
        .empty{padding:28px 16px;color:var(--muted);text-align:center}
        @media (max-width:900px){.grid{grid-template-columns:repeat(2,minmax(0,1fr))} .table-wrap{overflow:auto}}
        @media (max-width:560px){.grid{grid-template-columns:1fr} h1{font-size:28px}}
    </style>
</head>
<body>
<div class="wrap">
    <div class="top">
        <div>
            <div class="brand">{{ config('app.name', 'Venom') }}</div>
            <h1>{{ $settings['title'] }}</h1>
            <div class="sub">Live node, game server and VPS availability. Updated {{ \Carbon\Carbon::parse($generatedAt)->diffForHumans() }}.</div>
        </div>
        <div class="pill">
            <span class="dot {{ $settings['maintenance'] ? 'amber' : (($totals['nodes_online'] ?? 0) > 0 ? '' : 'red') }}"></span>
            {{ $settings['maintenance'] ? 'Maintenance mode' : 'Systems monitored' }}
        </div>
    </div>

    @if(!empty($settings['notice']))
        <div class="notice">{!! nl2br(e($settings['notice'])) !!}</div>
    @endif

    <div class="grid">
        <div class="card"><div class="k">Nodes Online</div><div class="v">{{ $totals['nodes_online'] ?? 0 }} / {{ $totals['nodes'] ?? count($nodes) }}</div></div>
        <div class="card"><div class="k">Game Servers</div><div class="v">{{ count($servers) }}</div></div>
        <div class="card"><div class="k">VPS Instances</div><div class="v">{{ count($vps) }}</div></div>
        <div class="card"><div class="k">Suspended</div><div class="v">{{ collect($servers)->where('suspended', true)->count() }}</div></div>
    </div>

    <div class="section">
        <div class="section-h"><h2>Nodes</h2><div class="count">{{ count($nodes) }} total</div></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Node</th><th>Status</th><th>Location</th><th>Memory</th><th>Disk</th><th>Servers</th></tr></thead>
            <tbody>
            @forelse($nodes as $node)
                <tr>
                    <td><strong>{{ $node['name'] }}</strong><div class="muted">{{ $node['fqdn'] ?? '' }}</div></td>
                    <td><span class="badge {{ ($node['online'] ?? false) ? 'green' : 'red' }}"><span class="dot {{ ($node['online'] ?? false) ? '' : 'red' }}" style="width:6px;height:6px"></span>{{ ($node['online'] ?? false) ? 'Online' : 'Offline' }}</span></td>
                    <td class="muted">{{ $node['location'] ?? '—' }}</td>
                    <td class="muted">{{ $node['memory']['used'] ?? '—' }} / {{ $node['memory']['total'] ?? '—' }}</td>
                    <td class="muted">{{ $node['disk']['used'] ?? '—' }} / {{ $node['disk']['total'] ?? '—' }}</td>
                    <td class="muted">{{ $node['servers_count'] ?? count($node['servers'] ?? []) }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="empty">No nodes found.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </div>

    <div class="section">
        <div class="section-h"><h2>Game Servers</h2><div class="count">{{ count($servers) }} listed</div></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Server</th><th>Node</th><th>Owner</th><th>Allocation</th><th>Status</th></tr></thead>
            <tbody>
            @forelse($servers as $server)
                <tr>
                    <td><strong>{{ $server['name'] }}</strong><div class="muted">{{ $server['uuid'] }}</div></td>
                    <td class="muted">{{ $server['node'] }}</td>
                    <td class="muted">{{ $server['owner'] }}</td>
                    <td class="muted">{{ $server['allocation'] ?? '—' }}</td>
                    <td>
                        @if($server['suspended'])
                            <span class="badge red">Suspended</span>
                        @elseif($server['status'])
                            <span class="badge amber">{{ $server['status'] }}</span>
                        @else
                            <span class="badge green">Active</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="empty">No game servers found.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </div>

    <div class="section">
        <div class="section-h"><h2>VPS Instances</h2><div class="count">{{ count($vps) }} listed</div></div>
        <div class="table-wrap"><table>
            <thead><tr><th>VPS</th><th>Node</th><th>Owner</th><th>Image</th><th>Status</th></tr></thead>
            <tbody>
            @forelse($vps as $item)
                <tr>
                    <td><strong>{{ $item['name'] }}</strong><div class="muted">{{ $item['hostname'] ?: $item['uuid'] }}</div></td>
                    <td class="muted">{{ $item['node'] }}</td>
                    <td class="muted">{{ $item['owner'] }}</td>
                    <td class="muted">{{ $item['image'] ?? $item['os'] }}</td>
                    <td><span class="badge {{ in_array($item['state'], ['running','active']) ? 'green' : ($item['state'] === 'stopped' ? 'amber' : '') }}">{{ $item['state'] ?: 'unknown' }}</span></td>
                </tr>
            @empty
                <tr><td colspan="5" class="empty">No VPS instances found.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </div>
</div>
</body>
</html>
