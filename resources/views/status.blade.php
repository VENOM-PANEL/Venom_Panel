<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $settings['title'] }} | {{ config('app.name', 'Venom') }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Space+Grotesk:wght@500;700&display=swap" rel="stylesheet">
    <style>
        :root{
            --bg:#050806;--bg2:#0a100d;--panel:rgba(14,20,17,.78);--panel2:rgba(18,28,23,.92);
            --line:rgba(140,230,0,.14);--line2:rgba(255,255,255,.08);
            --text:#eef7f1;--muted:#8ea39a;--green:#8ce600;--green2:#b8ff4d;--red:#ff6b6b;--amber:#f6c453;
            --shadow:0 20px 60px rgba(0,0,0,.35);
        }
        *{box-sizing:border-box}
        body{margin:0;font-family:Inter,ui-sans-serif,system-ui,-apple-system,sans-serif;color:var(--text);background:
            radial-gradient(900px 420px at 15% -5%, rgba(140,230,0,.16), transparent 60%),
            radial-gradient(700px 300px at 85% 0%, rgba(140,230,0,.08), transparent 60%),
            linear-gradient(180deg,#070b09 0%, #040605 100%);
            min-height:100vh;}
        body:before{content:"";position:fixed;inset:0;pointer-events:none;background-image:linear-gradient(rgba(255,255,255,.012) 1px,transparent 1px),linear-gradient(90deg,rgba(255,255,255,.012) 1px,transparent 1px);background-size:34px 34px;mask-image:radial-gradient(circle at center,black 35%,transparent 100%);opacity:.55}
        .wrap{max-width:1320px;margin:0 auto;padding:30px 20px 70px;position:relative}
        .hero{position:relative;overflow:hidden;border:1px solid var(--line);background:linear-gradient(135deg,rgba(16,24,20,.95),rgba(8,12,10,.92));padding:28px 28px 24px;box-shadow:var(--shadow)}
        .hero:after{content:"";position:absolute;right:-120px;top:-120px;width:320px;height:320px;border-radius:50%;background:radial-gradient(circle,rgba(140,230,0,.22),transparent 68%);filter:blur(8px)}
        .top{display:flex;gap:20px;justify-content:space-between;align-items:flex-start;flex-wrap:wrap}
        .brand-row{display:flex;align-items:center;gap:12px}
        .logo{width:38px;height:38px;border:1px solid rgba(140,230,0,.35);background:rgba(140,230,0,.08);display:grid;place-items:center;color:var(--green);font-weight:800;font-family:"Space Grotesk",sans-serif;box-shadow:0 0 24px rgba(140,230,0,.12)}
        .brand{font-size:11px;letter-spacing:.3em;text-transform:uppercase;color:var(--green);font-weight:800}
        .eyebrow{display:inline-flex;align-items:center;gap:8px;margin-top:18px;padding:6px 10px;border:1px solid rgba(140,230,0,.18);background:rgba(140,230,0,.05);color:#cfe8a8;font-size:10px;font-weight:700;letter-spacing:.16em;text-transform:uppercase}
        h1{margin:14px 0 8px;font-size:42px;line-height:1.02;font-family:"Space Grotesk",Inter,sans-serif;letter-spacing:-.02em}
        .sub{color:var(--muted);font-size:14px;max-width:720px;line-height:1.7}
        .meta{display:flex;gap:10px;flex-wrap:wrap;margin-top:18px}
        .pill{display:inline-flex;align-items:center;gap:9px;padding:10px 14px;border:1px solid var(--line2);background:rgba(0,0,0,.22);font-size:11px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;backdrop-filter:blur(8px)}
        .dot{width:8px;height:8px;border-radius:50%;background:var(--green);box-shadow:0 0 14px rgba(140,230,0,.95);flex:0 0 auto}
        .dot.red{background:var(--red);box-shadow:0 0 12px rgba(255,107,107,.8)} .dot.amber{background:var(--amber);box-shadow:0 0 10px rgba(246,196,83,.6)}
        .pulse{animation:pulse 2.2s infinite}
        @keyframes pulse{0%{box-shadow:0 0 0 0 rgba(140,230,0,.55)}70%{box-shadow:0 0 0 8px rgba(140,230,0,0)}100%{box-shadow:0 0 0 0 rgba(140,230,0,0)}}
        .grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin:18px 0 0}
        .card{position:relative;overflow:hidden;background:linear-gradient(180deg,rgba(18,28,23,.9),rgba(10,15,13,.9));border:1px solid var(--line2);padding:18px;min-height:108px}
        .card:before{content:"";position:absolute;left:0;top:0;right:0;height:2px;background:linear-gradient(90deg,var(--green),transparent 70%);opacity:.8}
        .k{font-size:10px;letter-spacing:.2em;text-transform:uppercase;color:var(--muted);font-weight:700}
        .v{margin-top:10px;font-size:34px;font-weight:800;font-family:"Space Grotesk",Inter,sans-serif;letter-spacing:-.02em}
        .v small{font-size:14px;color:var(--muted);font-weight:600;margin-left:4px}
        .hint{margin-top:8px;font-size:12px;color:#9fb3aa}
        .notice{margin-top:16px;padding:14px 16px;border:1px solid rgba(246,196,83,.28);background:linear-gradient(180deg,rgba(246,196,83,.1),rgba(246,196,83,.04));color:#f7e7b2;font-size:13px;line-height:1.7}
        .section{margin-top:20px;background:var(--panel);border:1px solid var(--line2);overflow:hidden;backdrop-filter:blur(10px);box-shadow:0 10px 30px rgba(0,0,0,.18)}
        .section-h{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:16px 18px;border-bottom:1px solid var(--line2);background:linear-gradient(180deg,rgba(255,255,255,.03),transparent)}
        .section-title{display:flex;align-items:center;gap:12px}
        .section-icon{width:28px;height:28px;display:grid;place-items:center;border:1px solid rgba(140,230,0,.2);background:rgba(140,230,0,.06);color:var(--green);font-size:12px}
        .section-h h2{margin:0;font-size:13px;letter-spacing:.18em;text-transform:uppercase;font-weight:800}
        .section-sub{margin-top:4px;font-size:12px;color:var(--muted)}
        .count{color:#cfe0d8;font-size:11px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;padding:7px 10px;border:1px solid var(--line2);background:rgba(0,0,0,.18)}
        .table-wrap{overflow:auto}
        table{width:100%;border-collapse:collapse;font-size:13px;min-width:760px}
        th,td{padding:13px 16px;text-align:left;border-bottom:1px solid rgba(255,255,255,.05);vertical-align:middle}
        th{font-size:10px;letter-spacing:.16em;text-transform:uppercase;color:#9fb3aa;font-weight:800;background:rgba(0,0,0,.16);position:sticky;top:0}
        tbody tr:hover{background:rgba(140,230,0,.03)}
        tr:last-child td{border-bottom:0}
        .name{font-weight:700;color:#f3faf6}.muted{color:var(--muted)}
        .mono{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px}
        .badge{display:inline-flex;align-items:center;gap:7px;padding:6px 10px;border:1px solid #29453a;font-size:10px;font-weight:800;letter-spacing:.08em;text-transform:uppercase;color:#d7ebe1;background:rgba(8,14,12,.7);white-space:nowrap}
        .badge.green{border-color:rgba(140,230,0,.35);color:#ddff9f;background:rgba(140,230,0,.07)}
        .badge.red{border-color:rgba(255,107,107,.35);color:#ffbcbc;background:rgba(255,107,107,.07)}
        .badge.amber{border-color:rgba(246,196,83,.35);color:#ffe6a6;background:rgba(246,196,83,.07)}
        .empty{padding:34px 18px;color:var(--muted);text-align:center;font-size:13px}
        .footer{margin-top:22px;display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;color:#7f948c;font-size:12px;padding:4px 2px}
        .footer a{color:#b8d68a;text-decoration:none}
        @media (max-width:980px){.grid{grid-template-columns:repeat(2,minmax(0,1fr))} h1{font-size:36px}}
        @media (max-width:620px){.wrap{padding:18px 14px 40px}.hero{padding:20px}.grid{grid-template-columns:1fr} h1{font-size:30px}.v{font-size:30px}}
    </style>
</head>
<body>
@php
    $nodesOnline = (int) ($totals['nodes_online'] ?? 0);
    $nodesTotal = (int) ($totals['nodes'] ?? count($nodes));
    $allGood = !$settings['maintenance'] && $nodesTotal > 0 && $nodesOnline === $nodesTotal;
    $degraded = !$settings['maintenance'] && $nodesOnline > 0 && $nodesOnline < $nodesTotal;
    $statusText = $settings['maintenance'] ? 'Maintenance mode' : ($allGood ? 'All systems operational' : ($degraded ? 'Partial service degradation' : 'Service disruption'));
    $statusDot = $settings['maintenance'] ? 'amber' : ($allGood ? '' : ($degraded ? 'amber' : 'red'));
@endphp
<div class="wrap">
    <div class="hero">
        <div class="top">
            <div>
                <div class="brand-row">
                    <div class="logo">V</div>
                    <div>
                        <div class="brand">{{ config('app.name', 'Venom') }}</div>
                        <div class="muted" style="font-size:12px;margin-top:4px;">Infrastructure status</div>
                    </div>
                </div>
                <div class="eyebrow"><span class="dot {{ $statusDot }} pulse" style="width:6px;height:6px"></span> Live service monitor</div>
                <h1>{{ $settings['title'] }}</h1>
                <div class="sub">Real-time availability for nodes, game servers, and VPS infrastructure. This page updates automatically for public visibility.</div>
                <div class="meta">
                    <div class="pill"><span class="dot {{ $statusDot }} {{ $allGood ? 'pulse' : '' }}"></span>{{ $statusText }}</div>
                    <div class="pill">Updated {{ \Carbon\Carbon::parse($generatedAt)->diffForHumans() }}</div>
                </div>
            </div>
        </div>

        @if(!empty($settings['notice']))
            <div class="notice"><strong style="color:#ffe9a8;">Notice:</strong> {!! nl2br(e($settings['notice'])) !!}</div>
        @endif

        <div class="grid">
            <div class="card">
                <div class="k">Nodes Online</div>
                <div class="v">{{ $nodesOnline }}<small>/ {{ $nodesTotal }}</small></div>
                <div class="hint">Compute nodes responding</div>
            </div>
            <div class="card">
                <div class="k">Game Servers</div>
                <div class="v">{{ count($servers) }}</div>
                <div class="hint">Tracked panel servers</div>
            </div>
            <div class="card">
                <div class="k">VPS Instances</div>
                <div class="v">{{ count($vps) }}</div>
                <div class="hint">Virtual machines provisioned</div>
            </div>
            <div class="card">
                <div class="k">Attention</div>
                <div class="v">{{ collect($servers)->where('suspended', true)->count() + collect($nodes)->where('online', false)->count() }}</div>
                <div class="hint">Suspended servers + offline nodes</div>
            </div>
        </div>
    </div>

    <div class="section">
        <div class="section-h">
            <div class="section-title">
                <div class="section-icon">◉</div>
                <div>
                    <h2>Nodes</h2>
                    <div class="section-sub">Physical/virtual nodes powering deployments</div>
                </div>
            </div>
            <div class="count">{{ count($nodes) }} total</div>
        </div>
        <div class="table-wrap"><table>
            <thead><tr><th>Node</th><th>Status</th><th>Location</th><th>Memory</th><th>Disk</th><th>Servers</th></tr></thead>
            <tbody>
            @forelse($nodes as $node)
                <tr>
                    <td>
                        <div class="name">{{ $node['name'] }}</div>
                        <div class="muted mono">{{ $node['fqdn'] ?? '—' }}</div>
                    </td>
                    <td>
                        <span class="badge {{ ($node['online'] ?? false) ? 'green' : 'red' }}">
                            <span class="dot {{ ($node['online'] ?? false) ? '' : 'red' }}" style="width:6px;height:6px"></span>
                            {{ ($node['online'] ?? false) ? 'Online' : 'Offline' }}
                        </span>
                    </td>
                    <td class="muted">{{ $node['location'] ?? '—' }}</td>
                    <td class="muted">{{ $node['memory']['used'] ?? '—' }} <span style="opacity:.5">/</span> {{ $node['memory']['total'] ?? '—' }}</td>
                    <td class="muted">{{ $node['disk']['used'] ?? '—' }} <span style="opacity:.5">/</span> {{ $node['disk']['total'] ?? '—' }}</td>
                    <td><span class="badge">{{ $node['servers_count'] ?? count($node['servers'] ?? []) }} servers</span></td>
                </tr>
            @empty
                <tr><td colspan="6" class="empty">No nodes found.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </div>

    <div class="section">
        <div class="section-h">
            <div class="section-title">
                <div class="section-icon">⬡</div>
                <div>
                    <h2>Game Servers</h2>
                    <div class="section-sub">Panel-managed game server instances</div>
                </div>
            </div>
            <div class="count">{{ count($servers) }} listed</div>
        </div>
        <div class="table-wrap"><table>
            <thead><tr><th>Server</th><th>Node</th><th>Owner</th><th>Allocation</th><th>Status</th></tr></thead>
            <tbody>
            @forelse($servers as $server)
                <tr>
                    <td><div class="name">{{ $server['name'] }}</div><div class="muted mono">{{ $server['uuid'] }}</div></td>
                    <td class="muted">{{ $server['node'] }}</td>
                    <td class="muted">{{ $server['owner'] }}</td>
                    <td class="muted mono">{{ $server['allocation'] ?? '—' }}</td>
                    <td>
                        @if($server['suspended'])
                            <span class="badge red"><span class="dot red" style="width:6px;height:6px"></span>Suspended</span>
                        @elseif($server['status'])
                            <span class="badge amber"><span class="dot amber" style="width:6px;height:6px"></span>{{ $server['status'] }}</span>
                        @else
                            <span class="badge green"><span class="dot" style="width:6px;height:6px"></span>Active</span>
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
        <div class="section-h">
            <div class="section-title">
                <div class="section-icon">▣</div>
                <div>
                    <h2>VPS Instances</h2>
                    <div class="section-sub">Virtual machines and their current state</div>
                </div>
            </div>
            <div class="count">{{ count($vps) }} listed</div>
        </div>
        <div class="table-wrap"><table>
            <thead><tr><th>VPS</th><th>Node</th><th>Owner</th><th>Image</th><th>Status</th></tr></thead>
            <tbody>
            @forelse($vps as $item)
                @php $state = strtolower((string) ($item['state'] ?? 'unknown')); @endphp
                <tr>
                    <td><div class="name">{{ $item['name'] }}</div><div class="muted mono">{{ $item['hostname'] ?: $item['uuid'] }}</div></td>
                    <td class="muted">{{ $item['node'] }}</td>
                    <td class="muted">{{ $item['owner'] }}</td>
                    <td class="muted">{{ $item['image'] ?? $item['os'] }}</td>
                    <td>
                        <span class="badge {{ in_array($state, ['running','active','online']) ? 'green' : (in_array($state, ['stopped','offline']) ? 'amber' : '') }}">
                            <span class="dot {{ in_array($state, ['running','active','online']) ? '' : (in_array($state, ['stopped','offline']) ? 'amber' : 'red') }}" style="width:6px;height:6px"></span>
                            {{ $item['state'] ?: 'unknown' }}
                        </span>
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="empty">No VPS instances found.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </div>

    <div class="footer">
        <div>{{ config('app.name', 'Venom') }} Status • Powered by Venom Panel</div>
        <div>Auto-refresh recommended • <a href="/status">Refresh now</a></div>
    </div>
</div>
</body>
</html>
