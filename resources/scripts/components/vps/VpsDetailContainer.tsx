import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useHistory, useLocation, useParams } from 'react-router-dom';
import useSWR, { mutate as globalMutate } from 'swr';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import {
    faArrowDown,
    faArrowLeft,
    faArrowUp,
    faBoxOpen,
    faChartArea,
    faChevronRight,
    faCircleNotch,
    faClock,
    faCopy,
    faDatabase,
    faDesktop,
    faDownload,
    faExpand,
    faFile,
    faFolder,
    faFolderPlus,
    faTachometerAlt,
    faGlobe,
    faHdd,
    faKey,
    faKeyboard,
    faMemory,
    faMicrochip,
    faNetworkWired,
    faPen,
    faPlay,
    faPlus,
    faPowerOff,
    faRedoAlt,
    faSave,
    faServer,
    faShieldAlt,
    faStop,
    faSyncAlt,
    faTerminal,
    faTrashAlt,
    faUpload,
} from '@fortawesome/free-solid-svg-icons';
import PageContentBlock from '@/components/elements/PageContentBlock';
import Spinner from '@/components/elements/Spinner';
import Button from '@/components/elements/Button';
import { useFlashKey } from '@/plugins/useFlash';
import {
    createVpsBackup,
    createVpsConsoleSession,
    clearVpsBackground,
    deleteVpsBackup,
    deleteVpsFile,
    downloadVpsFile,
    getVpsBackups,
    getVpsCredentials,
    getVpsFiles,
    getVpsInstance,
    getVpsOperation,
    getVpsStats,
    mkdirVps,
    renameVpsFile,
    restoreVpsBackup,
    runVpsConsole,
    updateVpsBackground,
    updateVpsSettings,
    uploadVpsFile,
    VpsBackup,
    VpsCredentials,
    VpsFileEntry,
    VpsImage,
    VpsInstance,
    VpsListing,
    VpsStats,
    VpsTunnel,
    vpsAction,
    vpsTunnel,
} from '@/api/vps';

const panelClass = 'border border-white/[0.08] bg-[#070b09]';
const inputClass =
    'w-full border border-white/10 bg-black/40 px-3 py-2.5 text-sm text-neutral-100 outline-none transition-colors focus:border-venom-500/60';

type Tab = 'overview' | 'status' | 'console' | 'files' | 'network' | 'backups' | 'settings';

const tabs: { key: Tab; label: string; icon: any }[] = [
    { key: 'overview', label: 'Overview', icon: faServer },
    { key: 'status', label: 'Live status', icon: faChartArea },
    { key: 'console', label: 'Console', icon: faTerminal },
    { key: 'files', label: 'Files', icon: faFolder },
    { key: 'network', label: 'Tunneling', icon: faNetworkWired },
    { key: 'backups', label: 'Backups', icon: faDatabase },
    { key: 'settings', label: 'Settings', icon: faShieldAlt },
];

const quickPaths = ['/', '/home/venom', '/etc', '/var/log', '/tmp'];
const quickCommands = ['uptime', 'free -h', 'df -h', 'ls -la', 'whoami', 'ip addr'];

const stateColor = (state?: string): string => {
    switch (state) {
        case 'running':
            return 'text-venom-300 border-venom-500/40 bg-venom-500/10';
        case 'provisioning':
        case 'restoring':
            return 'text-amber-300 border-amber-500/40 bg-amber-500/10';
        case 'error':
        case 'failed':
            return 'text-red-300 border-red-500/40 bg-red-500/10';
        default:
            return 'text-neutral-400 border-white/15 bg-white/[0.04]';
    }
};

const dateLabel = (value?: string | number | null): string => {
    if (!value) return '—';
    const date = typeof value === 'number' ? new Date(value * 1000) : new Date(value);

    return isNaN(date.getTime()) ? '—' : date.toLocaleString();
};

const uptimeLabel = (seconds?: number | null): string => {
    if (!seconds || seconds <= 0) return '—';
    const days = Math.floor(seconds / 86400);
    const hours = Math.floor((seconds % 86400) / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    if (days) return `${days}d ${hours}h`;
    if (hours) return `${hours}h ${minutes}m`;
    if (minutes) return `${minutes}m`;

    return `${seconds}s`;
};

const bytesLabel = (value?: number | null): string => {
    if (value === null || value === undefined || value < 0) return '—';
    if (value === 0) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let index = 0;
    let size = value;
    while (size >= 1024 && index < units.length - 1) {
        size /= 1024;
        index++;
    }

    return `${index === 0 ? Math.round(size) : size.toFixed(size >= 100 ? 0 : 1)} ${units[index]}`;
};

const rateLabel = (value?: number | null): string => {
    if (value === null || value === undefined) return '—';

    return `${bytesLabel(value)}/s`;
};

const percentOf = (used?: number | null, total?: number | null): number | null => {
    if (used === null || used === undefined || !total || total <= 0) return null;

    return Math.max(0, Math.min(100, (used / total) * 100));
};

const copyText = (value: string) => {
    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(value).catch(() => undefined);
        return;
    }
    const area = document.createElement('textarea');
    area.value = value;
    area.style.position = 'fixed';
    area.style.opacity = '0';
    document.body.appendChild(area);
    area.select();
    try {
        document.execCommand('copy');
    } catch {
        // ignore
    }
    document.body.removeChild(area);
};

const CopyButton = ({ value, label = 'Copy' }: { value: string; label?: string }) => (
    <button
        type={'button'}
        title={label}
        className={
            'shrink-0 border border-white/10 px-2 py-1 text-[9px] uppercase tracking-[0.14em] text-neutral-500 transition-colors hover:border-venom-500/40 hover:text-venom-300'
        }
        onClick={() => copyText(value)}
    >
        <FontAwesomeIcon icon={faCopy} className={'mr-1 text-[9px]'} />
        {label}
    </button>
);

const Stat = ({ icon, label, value, hint }: { icon: any; label: string; value: React.ReactNode; hint?: string }) => (
    <div className={'border border-white/[0.06] bg-white/[0.01] px-3 py-3'}>
        <p className={'flex items-center gap-1.5 text-[9px] uppercase tracking-[0.16em] text-neutral-600'}>
            <FontAwesomeIcon icon={icon} />
            {label}
        </p>
        <p className={'mt-1.5 truncate text-sm text-neutral-200'}>{value}</p>
        {hint && <p className={'mt-0.5 truncate text-[10px] text-neutral-600'}>{hint}</p>}
    </div>
);

const Meter = ({
    label,
    percent,
    detail,
    color = 'bg-venom-500',
}: {
    label: string;
    percent: number | null;
    detail: string;
    color?: string;
}) => (
    <div>
        <div className={'flex items-end justify-between gap-3'}>
            <p className={'text-[10px] font-semibold uppercase tracking-[0.16em] text-neutral-400'}>{label}</p>
            <p className={'font-mono text-xs text-neutral-200'}>{percent === null ? '—' : `${percent.toFixed(1)}%`}</p>
        </div>
        <div className={'mt-2 h-1.5 w-full overflow-hidden bg-white/[0.06]'}>
            <div
                className={`h-full transition-all duration-700 ${color}`}
                style={{ width: `${percent === null ? 0 : Math.max(1.5, percent)}%` }}
            />
        </div>
        <p className={'mt-1.5 text-[10px] text-neutral-600'}>{detail}</p>
    </div>
);

const Sparkline = ({ values, color = '#8ce600' }: { values: number[]; color?: string }) => {
    const points = useMemo(() => {
        if (values.length < 2) return '';
        const max = Math.max(100, ...values);
        return values
            .map((value, index) => {
                const x = (index / (values.length - 1)) * 100;
                const y = 32 - (Math.max(0, Math.min(max, value)) / max) * 30;
                return `${x.toFixed(2)},${y.toFixed(2)}`;
            })
            .join(' ');
    }, [values]);

    return (
        <svg viewBox={'0 0 100 32'} preserveAspectRatio={'none'} className={'h-16 w-full'}>
            <defs>
                <linearGradient id={'vps-spark'} x1={'0'} y1={'0'} x2={'0'} y2={'1'}>
                    <stop offset={'0%'} stopColor={color} stopOpacity={'0.35'} />
                    <stop offset={'100%'} stopColor={color} stopOpacity={'0'} />
                </linearGradient>
            </defs>
            {points ? (
                <>
                    <polygon points={`0,32 ${points} 100,32`} fill={'url(#vps-spark)'} />
                    <polyline
                        points={points}
                        fill={'none'}
                        stroke={color}
                        strokeWidth={'1.5'}
                        vectorEffect={'non-scaling-stroke'}
                    />
                </>
            ) : (
                <line
                    x1={'0'}
                    y1={'16'}
                    x2={'100'}
                    y2={'16'}
                    stroke={'#333'}
                    strokeWidth={'1'}
                    strokeDasharray={'2 3'}
                />
            )}
        </svg>
    );
};

const CredentialsModal = ({
    credentials,
    nodeHost,
    onClose,
}: {
    credentials: VpsCredentials;
    nodeHost: string;
    onClose: () => void;
}) => {
    const ssh =
        credentials.ssh_port && credentials.password
            ? `ssh ${credentials.username}@${credentials.host || nodeHost} -p ${credentials.ssh_port}`
            : '';
    const vnc =
        credentials.vnc_port && credentials.ssh_port
            ? `ssh -N -L 5900:127.0.0.1:${credentials.vnc_port} ${credentials.username}@${credentials.host || nodeHost} -p ${credentials.ssh_port}`
            : '';

    return (
        <div className={'fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-4'} onClick={onClose}>
            <div
                className={'max-h-[90vh] w-full max-w-xl overflow-auto border border-venom-500/40 bg-[#050806] p-6'}
                onClick={(event) => event.stopPropagation()}
            >
                <p className={'text-[9px] font-bold uppercase tracking-[0.28em] text-venom-400'}>VPS credentials</p>
                <p className={'mt-1 text-xs text-neutral-500'}>
                    Keep these secret. Anyone with them can access this virtual machine.
                </p>
                <dl className={'mt-5 space-y-4 text-sm'}>
                    {ssh && (
                        <div>
                            <dt className={'text-[10px] uppercase tracking-[0.16em] text-neutral-500'}>SSH</dt>
                            <dd className={'mt-1 flex items-start gap-2'}>
                                <code className={'min-w-0 flex-1 break-all font-mono text-xs text-venom-200'}>
                                    {ssh}
                                </code>
                                <CopyButton value={ssh} />
                            </dd>
                        </div>
                    )}
                    {credentials.password && (
                        <div>
                            <dt className={'text-[10px] uppercase tracking-[0.16em] text-neutral-500'}>
                                Password for {credentials.username}
                            </dt>
                            <dd className={'mt-1 flex items-start gap-2'}>
                                <code className={'min-w-0 flex-1 break-all font-mono text-xs text-neutral-100'}>
                                    {credentials.password}
                                </code>
                                <CopyButton value={credentials.password} />
                            </dd>
                        </div>
                    )}
                    {credentials.vnc_password && (
                        <div>
                            <dt className={'text-[10px] uppercase tracking-[0.16em] text-neutral-500'}>VNC password</dt>
                            <dd className={'mt-1 flex items-start gap-2'}>
                                <code className={'min-w-0 flex-1 break-all font-mono text-xs text-neutral-100'}>
                                    {credentials.vnc_password}
                                </code>
                                <CopyButton value={credentials.vnc_password} />
                            </dd>
                        </div>
                    )}
                    {vnc && (
                        <div>
                            <dt className={'text-[10px] uppercase tracking-[0.16em] text-neutral-500'}>
                                One-command VNC tunnel
                            </dt>
                            <dd className={'mt-1 flex items-start gap-2'}>
                                <code className={'min-w-0 flex-1 break-all font-mono text-xs text-neutral-300'}>
                                    {vnc}
                                </code>
                                <CopyButton value={vnc} />
                            </dd>
                            <p className={'mt-1 text-[10px] text-neutral-600'}>
                                Then connect a VNC client to 127.0.0.1:5900.
                            </p>
                        </div>
                    )}
                </dl>
                <button
                    type={'button'}
                    className={
                        'mt-6 w-full border border-venom-500/50 bg-venom-500/15 px-4 py-2.5 text-[10px] font-bold uppercase tracking-[0.18em] text-venom-200 hover:bg-venom-500/25'
                    }
                    onClick={onClose}
                >
                    Close
                </button>
            </div>
        </div>
    );
};

type ConsoleLine = { type: 'cmd' | 'out' | 'error' | 'meta'; text: string };

export default () => {
    const { uuid } = useParams<{ uuid: string }>();
    const history = useHistory();
    const location = useLocation();
    const { clearFlashes, addError } = useFlashKey('vps-detail');

    const initialTab = (new URLSearchParams(location.search).get('tab') as Tab) || 'overview';
    const [tab, setTab] = useState<Tab>(tabs.some((item) => item.key === initialTab) ? initialTab : 'overview');
    const [operation, setOperation] = useState<{ id: string; message: string } | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    const [credentials, setCredentials] = useState<VpsCredentials | null>(null);
    const [filesPath, setFilesPath] = useState('/');
    const [fileBusy, setFileBusy] = useState(false);
    const [nameDraft, setNameDraft] = useState('');
    const [backupLabel, setBackupLabel] = useState('');
    const [memoryDraft, setMemoryDraft] = useState('');
    const [vcpuDraft, setVcpuDraft] = useState('');
    const [command, setCommand] = useState('');
    const [reinstallImage, setReinstallImage] = useState('');
    const [consoleBusy, setConsoleBusy] = useState(false);
    const [consoleLines, setConsoleLines] = useState<ConsoleLine[]>([]);
    const [consoleMode, setConsoleMode] = useState<'screen' | 'ssh'>('screen');
    const [vncSession, setVncSession] = useState<{ src: string; mode: 'serial' | 'vnc' } | null>(null);
    const [vncBusy, setVncBusy] = useState(false);
    const [vncError, setVncError] = useState<string | null>(null);
    const [vncKey, setVncKey] = useState(0);
    const [commandHistory, setCommandHistory] = useState<string[]>([]);
    const [uploadProgress, setUploadProgress] = useState<number | null>(null);
    const [uploadName, setUploadName] = useState('');
    const [tunnel, setTunnel] = useState<VpsTunnel | null>(null);
    const [tunnelBusy, setTunnelBusy] = useState(false);
    const [tunnelProvider, setTunnelProvider] = useState<'pinggy' | 'localhost.run'>('pinggy');
    const [tunnelMode, setTunnelMode] = useState<'tcp' | 'http'>('tcp');
    const [tunnelGuestPort, setTunnelGuestPort] = useState('22');
    const [tunnelLog, setTunnelLog] = useState('');
    const [bgBusy, setBgBusy] = useState(false);
    const [bgUrl, setBgUrl] = useState('');
    const [historyIndex, setHistoryIndex] = useState(-1);
    const [cpuSeries, setCpuSeries] = useState<number[]>([]);
    const [rxSeries, setRxSeries] = useState<number[]>([]);
    const timer = useRef<number | null>(null);
    const uploadInput = useRef<HTMLInputElement>(null);
    const bgInput = useRef<HTMLInputElement>(null);
    const consoleRef = useRef<HTMLDivElement>(null);
    const consoleInput = useRef<HTMLInputElement>(null);
    const vncFrame = useRef<HTMLIFrameElement>(null);
    const autoVnc = useRef('');

    const { data, error, mutate } = useSWR<{ instance: VpsInstance; node_host: string; images: VpsImage[] }>(
        uuid ? ['vps-instance', uuid] : null,
        () => getVpsInstance(uuid),
        { refreshInterval: 5000, revalidateOnFocus: true }
    );

    const instance = data?.instance;
    const images = data?.images || [];
    const nodeHost = data?.node_host || window.location.hostname;

    useEffect(() => {
        if (!instance) return;
        setMemoryDraft(String(instance.memory_mb ?? ''));
        setVcpuDraft(String(instance.vcpu ?? ''));
    }, [instance?.uuid, instance?.memory_mb, instance?.vcpu]);

    const { data: stats } = useSWR<VpsStats>(uuid ? ['vps-stats', uuid] : null, () => getVpsStats(uuid), {
        refreshInterval: 4000,
        revalidateOnFocus: true,
        shouldRetryOnError: false,
    });

    const { data: backupsData, mutate: mutateBackups } = useSWR<{ backups: VpsBackup[] }>(
        tab === 'backups' && uuid ? ['vps-backups', uuid] : null,
        () => getVpsBackups(uuid),
        { refreshInterval: 15000 }
    );

    const {
        data: filesData,
        error: filesError,
        mutate: mutateFiles,
    } = useSWR<VpsListing>(
        tab === 'files' && uuid && instance?.state === 'running' ? ['vps-files', uuid, filesPath] : null,
        () => getVpsFiles(uuid, filesPath),
        { refreshInterval: 20000, shouldRetryOnError: false }
    );

    const stopTimer = () => {
        if (timer.current) {
            window.clearTimeout(timer.current);
            timer.current = null;
        }
    };

    const refreshTunnel = useCallback(async () => {
        if (!uuid) return;
        try {
            const next = await vpsTunnel(uuid, 'status');
            setTunnel(next);
            setTunnelLog(next.log || '');
            if (next.active && next.provider) setTunnelProvider(next.provider);
            if (next.active && next.mode) setTunnelMode(next.mode);
            if (next.active && next.guest_port) setTunnelGuestPort(String(next.guest_port));
        } catch {
            // The helper may still be booting; keep the last known state.
        }
    }, [uuid]);

    useEffect(() => {
        if (!instance) return;
        setTunnelGuestPort((current) => {
            if (current !== '22' && current !== '3389') return current;
            return instance.os === 'windows' ? '3389' : '22';
        });
    }, [instance?.uuid, instance?.os]);

    useEffect(() => {
        if (!instance || instance.state !== 'running') {
            setTunnel(null);
            setTunnelLog('');
            return;
        }
        void refreshTunnel();
        const interval = window.setInterval(() => void refreshTunnel(), tunnel?.active ? 8000 : 30000);

        return () => window.clearInterval(interval);
    }, [instance?.state, refreshTunnel, tunnel?.active]);

    const toggleTunnel = async (options?: {
        provider?: 'pinggy' | 'localhost.run';
        mode?: 'tcp' | 'http';
        guest_port?: number;
    }) => {
        if (!uuid) return;
        setTunnelBusy(true);
        try {
            const next = await vpsTunnel(uuid, tunnel?.active ? 'stop' : 'start', options);
            setTunnel(next);
            setTunnelLog(next.log || '');
            if (next.active) {
                setNotice('Public tunnel is live.');
            } else {
                setNotice('Public tunnel stopped.');
            }
        } catch (exception: any) {
            addError(exception?.response?.data?.error || 'Could not open the public tunnel.');
            void refreshTunnel();
        } finally {
            setTunnelBusy(false);
        }
    };

    const track = (id: string, done?: () => void) => {
        stopTimer();
        setNotice(null);
        setOperation({ id, message: 'Queued…' });

        const tick = async () => {
            try {
                const status = await getVpsOperation(id);
                if (!status.done) {
                    setOperation({ id, message: status.message || 'Working…' });
                    timer.current = window.setTimeout(tick, 2500);
                    return;
                }
                setOperation(null);
                if (status.ok === false) {
                    addError(status.error || status.message || 'The operation failed.');
                } else {
                    setNotice(status.message || 'Operation completed.');
                }
                mutate();
                globalMutate(['vps-backups', uuid]);
                globalMutate(['vps-files', uuid, filesPath]);
                done?.();
            } catch (exception: any) {
                setOperation(null);
                addError(exception?.response?.data?.error || 'Could not read the operation status.');
            }
        };

        timer.current = window.setTimeout(tick, 1200);
    };

    useEffect(() => {
        clearFlashes();
        return stopTimer;
    }, []);

    useEffect(() => {
        if (instance?.name) setNameDraft(instance.name);
    }, [instance?.name]);

    useEffect(() => {
        if (instance?.image && !reinstallImage) setReinstallImage(instance.image);
    }, [instance?.image]);

    useEffect(() => {
        if (error) addError(error?.response?.data?.error || 'Could not load this VPS.');
    }, [error]);

    useEffect(() => {
        if (!stats || stats.cpu_percent === null) return;
        setCpuSeries((series) => [...series.slice(-39), stats.cpu_percent as number]);
        setRxSeries((series) => [...series.slice(-39), (stats.network_rx_bps || 0) / 1024]);
    }, [stats?.sampled_at]);

    useEffect(() => {
        if (tab !== 'console') return;
        const element = consoleRef.current;
        if (element) element.scrollTop = element.scrollHeight;
        consoleInput.current?.focus();
    }, [consoleLines, tab]);

    useEffect(() => {
        if (tab === 'console' && instance && consoleLines.length === 0) {
            setConsoleLines([
                { type: 'meta', text: `Venom guest console · ${instance.hostname || instance.uuid}` },
                {
                    type: 'meta',
                    text: `Connected as ${instance.ssh_username || 'venom'} over SSH. ${
                        instance.os === 'windows' ? 'Use RDP for Windows.' : ''
                    }`,
                },
                { type: 'meta', text: 'Commands run non-interactively inside the guest. Type "exit" is not needed.' },
            ]);
        }
    }, [tab, instance?.uuid]);

    const startVnc = useCallback(async () => {
        if (!uuid || vncBusy) return;

        setVncBusy(true);
        setVncError(null);
        try {
            const session = await createVpsConsoleSession(uuid);
            if (session.mode === 'serial') {
                const params = new URLSearchParams({ path: session.path || 'console-ws', token: session.token });
                setVncSession({
                    src: `/console/venom-terminal.html#${params.toString()}`,
                    mode: 'serial',
                });
            } else {
                const params = new URLSearchParams({
                    path: session.path || 'vnc-ws',
                    token: session.token,
                    password: session.password,
                });
                setVncSession({ src: `/novnc/vnc_venom.html#${params.toString()}`, mode: 'vnc' });
            }
            setVncKey((key) => key + 1);
        } catch (exception: any) {
            setVncSession(null);
            setVncError(exception?.response?.data?.error || 'Could not open the console.');
        } finally {
            setVncBusy(false);
        }
    }, [uuid, vncBusy]);

    useEffect(() => {
        if (tab !== 'console' || consoleMode !== 'screen') {
            setVncSession(null);
            autoVnc.current = '';
            return;
        }
        if (instance?.state !== 'running' || !(instance?.serial_port || instance?.vnc_port)) {
            setVncSession(null);
            autoVnc.current = '';
            return;
        }

        const key = `${uuid}:${instance.serial_port || instance.vnc_port}:${instance.state}`;
        if (autoVnc.current === key) return;
        autoVnc.current = key;
        void startVnc();
    }, [tab, consoleMode, instance?.state, instance?.serial_port, instance?.vnc_port, uuid, startVnc]);

    const consoleControl = (message: unknown) => vncFrame.current?.contentWindow?.postMessage(message, '*');

    // The terminal page asks for the boot log before it opens the live socket.
    useEffect(() => {
        const onMessage = (event: MessageEvent) => {
            if (event.data?.type === 'venom-console-ready' && vncSession?.mode === 'serial') {
                vncFrame.current?.contentWindow?.postMessage(
                    { type: 'venom-history', text: instance?.serial_tail || '' },
                    '*'
                );
            }
        };
        window.addEventListener('message', onMessage);

        return () => window.removeEventListener('message', onMessage);
    }, [vncSession?.mode, instance?.serial_tail]);

    const fullscreenVnc = () => {
        const frame = vncFrame.current;
        if (frame?.requestFullscreen) {
            frame.requestFullscreen().catch(() => undefined);
        }
    };

    const selectTab = (next: Tab) => {
        setTab(next);
        setNotice(null);
        history.replace(`/vps/${uuid}${next === 'overview' ? '' : `?tab=${next}`}`);
    };

    const runAction = async (action: string, payload: Record<string, unknown> = {}) => {
        if (
            action === 'destroy' &&
            !window.confirm(`Destroy ${instance?.name}? The disk and all backups will be deleted.`)
        ) {
            return;
        }
        if (action === 'reinstall') {
            const target = images.find((image) => image.key === reinstallImage);
            if (
                !window.confirm(
                    `Reinstall ${instance?.name} with ${
                        target?.label || instance?.image
                    }? The disk will be wiped and a new password generated.`
                )
            ) {
                return;
            }
            if (reinstallImage) payload = { ...payload, image: reinstallImage };
        }

        try {
            const result = await vpsAction(uuid, action, payload);
            track(result.operation, action === 'destroy' ? () => history.push('/vps') : undefined);
        } catch (exception: any) {
            addError(exception?.response?.data?.error || `Could not queue ${action}.`);
        }
    };

    const showCredentials = async () => {
        try {
            setCredentials(await getVpsCredentials(uuid));
        } catch (exception: any) {
            addError(exception?.response?.data?.error || 'Could not load credentials.');
        }
    };

    const saveName = async () => {
        const name = nameDraft.trim();
        if (!name || name === instance?.name) return;

        try {
            await updateVpsSettings(uuid, { name });
            setNotice('Name updated.');
            mutate();
        } catch (exception: any) {
            addError(exception?.response?.data?.error || 'Could not rename this VPS.');
        }
    };

    const toggleAutostart = async () => {
        if (!instance) return;
        try {
            await updateVpsSettings(uuid, { autostart: !instance.autostart });
            setNotice(instance.autostart ? 'Autostart disabled.' : 'Autostart enabled.');
            mutate();
        } catch (exception: any) {
            addError(exception?.response?.data?.error || 'Could not change autostart.');
        }
    };

    const saveResize = async () => {
        if (!instance) return;
        const memory = parseInt(memoryDraft, 10);
        const vcpu = parseInt(vcpuDraft, 10);
        if (!Number.isFinite(memory) || memory < 256) {
            addError('Memory must be at least 256 MB.');

            return;
        }
        if (!Number.isFinite(vcpu) || vcpu < 1) {
            addError('Choose at least 1 vCPU.');

            return;
        }

        try {
            await updateVpsSettings(uuid, { memory_mb: memory, vcpu });
            setNotice('Resources updated. Start the VPS to apply them.');
            mutate();
        } catch (exception: any) {
            addError(exception?.response?.data?.error || 'Could not resize this VPS.');
        }
    };

    const uploadBackground = async (file?: File) => {
        if (!file) return;
        if (file.size > 16 * 1024 * 1024) {
            addError('Background images must be smaller than 16 MB.');

            return;
        }

        setBgBusy(true);
        try {
            await updateVpsBackground(uuid, { file });
            setNotice('VPS background updated.');
            mutate();
        } catch (exception: any) {
            addError(exception?.response?.data?.error || 'Could not upload that background.');
        } finally {
            setBgBusy(false);
        }
    };

    const setBackgroundUrl = async () => {
        const url = bgUrl.trim();
        if (!url) return;

        setBgBusy(true);
        try {
            await updateVpsBackground(uuid, { url });
            setBgUrl('');
            setNotice('VPS background updated.');
            mutate();
        } catch (exception: any) {
            addError(exception?.response?.data?.error || 'Could not set that background URL.');
        } finally {
            setBgBusy(false);
        }
    };

    const clearBackground = async () => {
        setBgBusy(true);
        try {
            await clearVpsBackground(uuid);
            setNotice('VPS background cleared.');
            mutate();
        } catch (exception: any) {
            addError(exception?.response?.data?.error || 'Could not clear the background.');
        } finally {
            setBgBusy(false);
        }
    };

    const createBackup = async () => {
        const label = backupLabel.trim() || `Backup ${new Date().toLocaleString()}`;
        try {
            const result = await createVpsBackup(uuid, label);
            setBackupLabel('');
            track(result.operation, () => mutateBackups());
        } catch (exception: any) {
            addError(exception?.response?.data?.error || 'Could not queue a backup.');
        }
    };

    const restoreBackup = async (backup: VpsBackup) => {
        if (!window.confirm(`Restore "${backup.label || backup.id}"? The current disk will be replaced.`)) return;
        try {
            const result = await restoreVpsBackup(uuid, backup.id);
            track(result.operation, () => mutateBackups());
        } catch (exception: any) {
            addError(exception?.response?.data?.error || 'Could not queue the restore.');
        }
    };

    const destroyBackup = async (backup: VpsBackup) => {
        if (!window.confirm(`Delete backup "${backup.label || backup.id}"?`)) return;
        try {
            await deleteVpsBackup(uuid, backup.id);
            setNotice('Backup deleted.');
            mutateBackups();
        } catch (exception: any) {
            addError(exception?.response?.data?.error || 'Could not delete that backup.');
        }
    };

    const refreshFiles = () => globalMutate(['vps-files', uuid, filesPath]);

    const downloadEntry = async (entry: VpsFileEntry) => {
        try {
            setFileBusy(true);
            const blob = await downloadVpsFile(uuid, entry.path);
            const url = URL.createObjectURL(blob);
            const anchor = document.createElement('a');
            anchor.href = url;
            anchor.download = entry.name;
            document.body.appendChild(anchor);
            anchor.click();
            anchor.remove();
            URL.revokeObjectURL(url);
        } catch (exception: any) {
            addError(exception?.response?.data?.error || 'Could not download that file.');
        } finally {
            setFileBusy(false);
        }
    };

    const openEntry = (entry: VpsFileEntry) => {
        if (entry.type === 'dir') {
            setFilesPath(entry.path);
        } else if (entry.type === 'file') {
            downloadEntry(entry);
        }
    };

    const uploadFile = async (file: File) => {
        if (file.size > 1024 * 1024 * 1024) {
            addError(`${file.name} is larger than the 1 GB upload limit.`);
            if (uploadInput.current) uploadInput.current.value = '';

            return;
        }

        try {
            setFileBusy(true);
            setUploadName(file.name);
            setUploadProgress(0);
            await uploadVpsFile(uuid, filesPath, file, setUploadProgress);
            setNotice(`${file.name} uploaded.`);
            mutateFiles();
        } catch (exception: any) {
            addError(exception?.response?.data?.error || 'Could not upload that file.');
        } finally {
            setFileBusy(false);
            setUploadProgress(null);
            setUploadName('');
            if (uploadInput.current) uploadInput.current.value = '';
        }
    };

    const makeFolder = async () => {
        const name = window.prompt('Folder name')?.trim();
        if (!name) return;
        try {
            setFileBusy(true);
            await mkdirVps(uuid, filesPath, name);
            setNotice('Folder created.');
            mutateFiles();
        } catch (exception: any) {
            addError(exception?.response?.data?.error || 'Could not create that folder.');
        } finally {
            setFileBusy(false);
        }
    };

    const renameEntry = async (entry: VpsFileEntry) => {
        const name = window.prompt('New name', entry.name)?.trim();
        if (!name || name === entry.name) return;
        try {
            setFileBusy(true);
            await renameVpsFile(uuid, entry.path, name);
            setNotice('Renamed.');
            mutateFiles();
        } catch (exception: any) {
            addError(exception?.response?.data?.error || 'Could not rename that item.');
        } finally {
            setFileBusy(false);
        }
    };

    const removeEntry = async (entry: VpsFileEntry) => {
        if (!window.confirm(`Delete ${entry.name}?`)) return;
        try {
            setFileBusy(true);
            await deleteVpsFile(uuid, entry.path);
            setNotice('Deleted.');
            mutateFiles();
        } catch (exception: any) {
            addError(exception?.response?.data?.error || 'Could not delete that item.');
        } finally {
            setFileBusy(false);
        }
    };

    const submitCommand = async (raw?: string) => {
        const value = (raw ?? command).trim();
        if (!value || consoleBusy) return;

        setConsoleLines((lines) => [...lines, { type: 'cmd', text: value }]);
        setCommandHistory((items) => [value, ...items.filter((item) => item !== value)].slice(0, 50));
        setHistoryIndex(-1);
        setCommand('');
        setConsoleBusy(true);

        try {
            const result = await runVpsConsole(uuid, value);
            const output = result.output.trim();
            setConsoleLines((lines) => [
                ...lines,
                ...(output ? [{ type: 'out' as const, text: output }] : []),
                {
                    type: 'meta' as const,
                    text: `exit ${result.exit_code ?? '?'} · ${result.duration_ms} ms`,
                },
            ]);
        } catch (exception: any) {
            setConsoleLines((lines) => [
                ...lines,
                { type: 'error', text: exception?.response?.data?.error || 'The command could not be executed.' },
            ]);
        } finally {
            setConsoleBusy(false);
            window.setTimeout(() => consoleInput.current?.focus(), 50);
        }
    };

    const onConsoleKey = (event: React.KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            submitCommand();
            return;
        }
        if (event.key === 'ArrowUp') {
            event.preventDefault();
            const next = Math.min(commandHistory.length - 1, historyIndex + 1);
            if (next >= 0 && commandHistory[next]) {
                setHistoryIndex(next);
                setCommand(commandHistory[next]);
            }
            return;
        }
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            const next = historyIndex - 1;
            setHistoryIndex(next);
            setCommand(next >= 0 ? commandHistory[next] || '' : '');
        }
    };

    if (!instance) {
        if (error) {
            return (
                <PageContentBlock title={'VPS'}>
                    <div className={`${panelClass} mx-auto max-w-xl px-6 py-10 text-center`}>
                        <FontAwesomeIcon icon={faServer} className={'text-2xl text-neutral-700'} />
                        <h2 className={'mt-4 font-header text-xl text-neutral-200'}>VPS not found</h2>
                        <p className={'mt-2 text-sm text-neutral-500'}>
                            It may have been destroyed, or it belongs to another account.
                        </p>
                        <Link
                            to={'/vps'}
                            className={
                                'mt-6 inline-flex items-center gap-2 border border-white/10 px-4 py-2 text-[10px] uppercase tracking-[0.16em] text-neutral-300 hover:border-venom-500/40'
                            }
                        >
                            <FontAwesomeIcon icon={faArrowLeft} /> Back to VPS
                        </Link>
                    </div>
                </PageContentBlock>
            );
        }

        return (
            <PageContentBlock title={'VPS'}>
                <Spinner centered size={'large'} />
            </PageContentBlock>
        );
    }

    const endpoint =
        instance.os === 'windows'
            ? instance.rdp_port
                ? `${nodeHost}:${instance.rdp_port}`
                : 'RDP starting…'
            : instance.ssh_port
            ? `${nodeHost}:${instance.ssh_port}`
            : 'SSH starting…';
    const locked = instance.state === 'provisioning' || instance.state === 'destroying' || !!operation;
    const running = instance.state === 'running';
    const crumbs = filesPath.split('/').filter(Boolean);

    const memoryPercent =
        stats?.available && stats.memory_total_bytes
            ? percentOf(stats.memory_used_bytes, stats.memory_total_bytes)
            : percentOf(stats?.memory_used_bytes, stats?.memory_total_bytes);
    const diskPercent = stats?.disk_total_bytes ? percentOf(stats.disk_used_bytes, stats.disk_total_bytes) : null;
    const cpuPercent = stats?.cpu_percent ?? null;

    return (
        <PageContentBlock title={instance.name} showFlashKey={'vps-detail'}>
            <div className={'relative mb-5 overflow-hidden border border-white/[0.08] bg-[#070b09]'}>
                {instance.background ? (
                    <>
                        <div
                            className={'pointer-events-none absolute inset-0 bg-cover bg-center opacity-60'}
                            style={{ backgroundImage: `url(${instance.background})` }}
                        />
                        <div className={'pointer-events-none absolute inset-0 bg-black/55'} />
                    </>
                ) : null}
                <div
                    className={
                        'pointer-events-none absolute inset-0 bg-[radial-gradient(ellipse_at_top_left,rgba(140,230,0,0.10),transparent_55%)]'
                    }
                />
                <div className={'relative flex flex-wrap items-center gap-3 px-4 py-4 sm:px-5'}>
                    <Link
                        to={'/vps'}
                        className={
                            'flex h-8 w-8 shrink-0 items-center justify-center border border-white/10 text-neutral-500 transition-colors hover:border-venom-500/40 hover:text-venom-300'
                        }
                        title={'Back to all VPS'}
                    >
                        <FontAwesomeIcon icon={faArrowLeft} className={'text-xs'} />
                    </Link>
                    <div className={'min-w-0 flex-1'}>
                        <div className={'flex flex-wrap items-center gap-2'}>
                            <h1 className={'truncate font-header text-xl font-semibold text-neutral-50 sm:text-2xl'}>
                                {instance.name}
                            </h1>
                            <span
                                className={`border px-2 py-0.5 text-[9px] font-semibold uppercase tracking-[0.14em] ${stateColor(
                                    instance.state
                                )}`}
                            >
                                {instance.state}
                            </span>
                            {!running && instance.state !== 'provisioning' && (
                                <span className={'text-[9px] uppercase tracking-[0.14em] text-neutral-600'}>
                                    · {instance.os}
                                </span>
                            )}
                        </div>
                        <p className={'mt-1 truncate text-[10px] uppercase tracking-[0.16em] text-neutral-600'}>
                            {instance.hostname || instance.uuid} · {instance.os} · {instance.image} ·{' '}
                            {(instance.accel || 'auto').toUpperCase()}
                        </p>
                    </div>
                    <div className={'flex w-full flex-wrap items-center gap-2 sm:w-auto'}>
                        {!running && instance.state !== 'provisioning' && (
                            <Button size={'small'} color={'green'} disabled={locked} onClick={() => runAction('start')}>
                                <FontAwesomeIcon icon={faPlay} className={'mr-1.5'} /> Start
                            </Button>
                        )}
                        {running && (
                            <>
                                <Button
                                    size={'small'}
                                    color={'grey'}
                                    disabled={locked}
                                    onClick={() => runAction('stop')}
                                >
                                    <FontAwesomeIcon icon={faStop} className={'mr-1.5'} /> Stop
                                </Button>
                                <Button
                                    size={'small'}
                                    color={'grey'}
                                    disabled={locked}
                                    onClick={() => runAction('reboot')}
                                >
                                    <FontAwesomeIcon icon={faPowerOff} className={'mr-1.5'} /> Restart
                                </Button>
                            </>
                        )}
                        <Button size={'small'} color={'grey'} onClick={() => selectTab('console')}>
                            <FontAwesomeIcon icon={faTerminal} className={'mr-1.5'} /> Console
                        </Button>
                    </div>
                </div>
                {running && (
                    <div
                        className={
                            'relative flex flex-wrap items-center gap-x-4 gap-y-1 border-t border-white/[0.06] px-4 py-2 text-[9px] uppercase tracking-[0.14em] text-neutral-600 sm:px-5'
                        }
                    >
                        <span>
                            CPU{' '}
                            <b className={'text-neutral-300'}>
                                {cpuPercent === null ? '—' : `${cpuPercent.toFixed(0)}%`}
                            </b>
                        </span>
                        <span>
                            RAM{' '}
                            <b className={'text-neutral-300'}>
                                {bytesLabel(stats?.memory_used_bytes)} / {bytesLabel(stats?.memory_total_bytes)}
                            </b>
                        </span>
                        <span>
                            Disk{' '}
                            <b className={'text-neutral-300'}>
                                {bytesLabel(stats?.disk_used_bytes)} / {bytesLabel(stats?.disk_total_bytes)}
                            </b>
                        </span>
                        <span>
                            Up{' '}
                            <b className={'text-neutral-300'}>
                                {uptimeLabel(stats?.guest_uptime_seconds ?? instance.uptime_seconds)}
                            </b>
                        </span>
                        <span className={'ml-auto flex items-center gap-1.5'}>
                            <span className={'h-1.5 w-1.5 bg-venom-500 shadow-[0_0_8px_rgba(140,230,0,0.8)]'} /> Live
                        </span>
                    </div>
                )}
            </div>

            {operation && (
                <div className={'mb-4 border border-amber-500/30 bg-amber-500/[0.06] px-4 py-3 text-xs text-amber-200'}>
                    <FontAwesomeIcon icon={faCircleNotch} spin className={'mr-2'} />
                    {operation.message}
                </div>
            )}
            {notice && !operation && (
                <div className={'mb-4 border border-venom-500/30 bg-venom-500/[0.06] px-4 py-3 text-xs text-venom-200'}>
                    {notice}
                </div>
            )}

            <div className={'-mx-1 mb-5 flex gap-1 overflow-x-auto border-b border-white/[0.08] px-1 pb-0'}>
                {tabs.map((item) => (
                    <button
                        key={item.key}
                        type={'button'}
                        onClick={() => selectTab(item.key)}
                        className={`shrink-0 border-b-2 px-3 py-2.5 text-[10px] font-bold uppercase tracking-[0.16em] transition-colors sm:px-4 ${
                            tab === item.key
                                ? 'border-venom-500 text-venom-300'
                                : 'border-transparent text-neutral-500 hover:text-neutral-200'
                        }`}
                    >
                        <FontAwesomeIcon icon={item.icon} className={'mr-1.5'} />
                        {item.label}
                    </button>
                ))}
            </div>

            {tab === 'overview' && (
                <div className={'grid gap-4 xl:grid-cols-3'}>
                    <section className={`${panelClass} p-4 sm:p-5 xl:col-span-2`}>
                        <div className={'flex flex-wrap items-center justify-between gap-2'}>
                            <div>
                                <p className={'text-[9px] font-bold uppercase tracking-[0.28em] text-neutral-500'}>
                                    Live resources
                                </p>
                                <p className={'mt-1 text-[10px] text-neutral-600'}>
                                    {stats?.available
                                        ? 'Read from the guest over SSH every 4 seconds.'
                                        : running
                                        ? 'Waiting for the guest SSH service; showing host-side QEMU stats.'
                                        : 'Start the VPS to collect guest statistics.'}
                                </p>
                            </div>
                            <span
                                className={`border px-2 py-1 text-[9px] uppercase tracking-[0.14em] ${
                                    stats?.available
                                        ? 'border-venom-500/30 text-venom-300'
                                        : 'border-white/10 text-neutral-500'
                                }`}
                            >
                                {stats?.available ? 'guest' : 'host'}
                            </span>
                        </div>

                        <div className={'mt-4 grid gap-4 sm:grid-cols-3'}>
                            <Meter
                                label={'CPU'}
                                percent={cpuPercent}
                                detail={
                                    instance.vcpu
                                        ? `${instance.vcpu} vCPU · load ${stats?.load_1 ?? '—'}`
                                        : 'Acceleration: ' + (instance.accel || 'auto')
                                }
                                color={'bg-venom-500'}
                            />
                            <Meter
                                label={'Memory'}
                                percent={memoryPercent}
                                detail={`${bytesLabel(stats?.memory_used_bytes)} used of ${bytesLabel(
                                    stats?.memory_total_bytes
                                )}`}
                                color={'bg-sky-500'}
                            />
                            <Meter
                                label={'Disk'}
                                percent={diskPercent}
                                detail={`${bytesLabel(stats?.disk_used_bytes)} used of ${
                                    bytesLabel(stats?.disk_total_bytes) || `${instance.disk_gb ?? '—'} GB`
                                }`}
                                color={'bg-amber-500'}
                            />
                        </div>

                        <div className={'mt-5 grid gap-3 sm:grid-cols-2 lg:grid-cols-3'}>
                            <Stat icon={faMicrochip} label={'vCPU'} value={instance.vcpu ?? '—'} />
                            <Stat icon={faMemory} label={'Memory plan'} value={`${instance.memory_mb ?? '—'} MB`} />
                            <Stat icon={faHdd} label={'Disk plan'} value={`${instance.disk_gb ?? '—'} GB`} />
                            <Stat
                                icon={faClock}
                                label={'Uptime'}
                                value={uptimeLabel(stats?.guest_uptime_seconds ?? instance.uptime_seconds)}
                            />
                            <Stat icon={faServer} label={'Host RSS'} value={`${instance.memory_rss_mb ?? '—'} MB`} />
                            <Stat icon={faDatabase} label={'Backups'} value={instance.backup_count ?? 0} />
                        </div>

                        <div className={'mt-5 border-t border-white/[0.06] pt-4'}>
                            <p className={'text-[9px] font-bold uppercase tracking-[0.2em] text-neutral-500'}>
                                Network & allocations
                            </p>
                            <div className={'mt-3 grid gap-2 sm:grid-cols-2'}>
                                <div className={'flex items-center gap-2 border border-white/[0.04] px-3 py-2'}>
                                    <FontAwesomeIcon icon={faGlobe} className={'text-neutral-600'} />
                                    <span className={'w-12 text-[9px] uppercase tracking-[0.14em] text-neutral-600'}>
                                        {instance.os === 'windows' ? 'RDP' : 'SSH'}
                                    </span>
                                    <code className={'min-w-0 flex-1 truncate font-mono text-xs text-venom-200'}>
                                        {endpoint}
                                    </code>
                                    <CopyButton value={endpoint} label={'Copy'} />
                                </div>
                                <div className={'flex items-center gap-2 border border-white/[0.04] px-3 py-2'}>
                                    <FontAwesomeIcon icon={faNetworkWired} className={'text-neutral-600'} />
                                    <span className={'w-12 text-[9px] uppercase tracking-[0.14em] text-neutral-600'}>
                                        VNC
                                    </span>
                                    <code className={'min-w-0 flex-1 truncate font-mono text-xs text-neutral-300'}>
                                        127.0.0.1:{instance.vnc_port ?? '—'}
                                    </code>
                                    <CopyButton
                                        value={`ssh -N -L 5900:127.0.0.1:${instance.vnc_port} ${
                                            instance.ssh_username || 'venom'
                                        }@${nodeHost} -p ${instance.ssh_port || 22}`}
                                        label={'Tunnel'}
                                    />
                                </div>
                            </div>
                        </div>

                        <div className={'mt-5 flex flex-wrap gap-2 border-t border-white/[0.06] pt-4'}>
                            <Button size={'small'} color={'grey'} onClick={showCredentials}>
                                <FontAwesomeIcon icon={faKey} className={'mr-1.5'} /> Credentials
                            </Button>
                            <Button
                                size={'small'}
                                color={'grey'}
                                disabled={!running}
                                onClick={() => selectTab('files')}
                            >
                                <FontAwesomeIcon icon={faFolder} className={'mr-1.5'} /> Files
                            </Button>
                            <Button size={'small'} color={'grey'} onClick={() => selectTab('backups')}>
                                <FontAwesomeIcon icon={faDatabase} className={'mr-1.5'} /> Backups
                            </Button>
                            <Button size={'small'} color={'grey'} onClick={() => selectTab('settings')}>
                                <FontAwesomeIcon icon={faShieldAlt} className={'mr-1.5'} /> Settings
                            </Button>
                        </div>
                    </section>

                    <aside className={'space-y-4'}>
                        <section className={`${panelClass} p-5`}>
                            <p className={'text-[9px] font-bold uppercase tracking-[0.28em] text-neutral-500'}>
                                Machine details
                            </p>
                            <dl className={'mt-3 space-y-2 text-xs'}>
                                {[
                                    ['Node', nodeHost],
                                    ['Hostname', instance.hostname || '—'],
                                    ['Image', instance.image],
                                    ['Acceleration', (instance.accel || 'auto').toUpperCase()],
                                    ['Created', dateLabel(instance.created_at)],
                                    ['Autostart', instance.autostart ? 'Enabled' : 'Disabled'],
                                ].map(([label, value]) => (
                                    <div key={label} className={'flex items-start justify-between gap-3'}>
                                        <dt className={'text-neutral-600'}>{label}</dt>
                                        <dd className={'max-w-[65%] break-all text-right text-neutral-300'}>{value}</dd>
                                    </div>
                                ))}
                            </dl>
                        </section>

                        {instance.error && (
                            <section className={'border border-red-500/30 bg-red-500/[0.06] p-4 text-xs text-red-300'}>
                                {instance.error}
                            </section>
                        )}

                        <section className={`${panelClass} p-5`}>
                            <p className={'text-[9px] font-bold uppercase tracking-[0.28em] text-neutral-500'}>
                                Live console
                            </p>
                            <p className={'mt-2 text-xs text-neutral-500'}>
                                Open the console tab for the interactive terminal. It connects automatically while the
                                VPS is running.
                            </p>
                            <button
                                type={'button'}
                                className={
                                    'mt-3 text-[9px] uppercase tracking-[0.16em] text-neutral-500 hover:text-venom-300'
                                }
                                onClick={() => selectTab('console')}
                            >
                                Open guest console <FontAwesomeIcon icon={faChevronRight} className={'ml-1'} />
                            </button>
                        </section>
                    </aside>
                </div>
            )}

            {tab === 'status' && (
                <div className={'space-y-4'}>
                    <section className={`${panelClass} p-4 sm:p-6`}>
                        <div className={'flex flex-wrap items-start justify-between gap-3'}>
                            <div>
                                <p className={'text-[9px] font-bold uppercase tracking-[0.28em] text-neutral-500'}>
                                    Live status
                                </p>
                                <p className={'mt-1 text-xs text-neutral-500'}>
                                    Guest CPU, memory, disk and network are sampled every 4 seconds.
                                </p>
                            </div>
                            <div className={'flex items-center gap-2'}>
                                <span
                                    className={`border px-2 py-1 text-[9px] uppercase tracking-[0.14em] ${
                                        stats?.available
                                            ? 'border-venom-500/30 text-venom-300'
                                            : 'border-white/10 text-neutral-500'
                                    }`}
                                >
                                    {stats?.available ? 'guest metrics' : 'host fallback'}
                                </span>
                                <span className={'text-[10px] text-neutral-600'}>
                                    {stats?.sampled_at ? dateLabel(stats.sampled_at) : '—'}
                                </span>
                            </div>
                        </div>

                        <div className={'mt-5 grid gap-3 sm:grid-cols-2 xl:grid-cols-4'}>
                            <div className={'border border-white/[0.06] p-4'}>
                                <p className={'text-[9px] uppercase tracking-[0.18em] text-neutral-500'}>CPU usage</p>
                                <p className={'mt-2 font-header text-3xl text-neutral-100'}>
                                    {cpuPercent === null ? '—' : `${cpuPercent.toFixed(0)}%`}
                                </p>
                                <p className={'mt-1 text-[10px] text-neutral-600'}>
                                    load {stats?.load_1 ?? '—'} / {stats?.load_5 ?? '—'} / {stats?.load_15 ?? '—'}
                                </p>
                            </div>
                            <div className={'border border-white/[0.06] p-4'}>
                                <p className={'text-[9px] uppercase tracking-[0.18em] text-neutral-500'}>Memory</p>
                                <p className={'mt-2 font-header text-3xl text-neutral-100'}>
                                    {memoryPercent === null ? '—' : `${memoryPercent.toFixed(0)}%`}
                                </p>
                                <p className={'mt-1 text-[10px] text-neutral-600'}>
                                    {bytesLabel(stats?.memory_used_bytes)} / {bytesLabel(stats?.memory_total_bytes)}
                                </p>
                            </div>
                            <div className={'border border-white/[0.06] p-4'}>
                                <p className={'text-[9px] uppercase tracking-[0.18em] text-neutral-500'}>Disk</p>
                                <p className={'mt-2 font-header text-3xl text-neutral-100'}>
                                    {diskPercent === null ? '—' : `${diskPercent.toFixed(0)}%`}
                                </p>
                                <p className={'mt-1 text-[10px] text-neutral-600'}>
                                    {bytesLabel(stats?.disk_used_bytes)} / {bytesLabel(stats?.disk_total_bytes)}
                                </p>
                            </div>
                            <div className={'border border-white/[0.06] p-4'}>
                                <p className={'text-[9px] uppercase tracking-[0.18em] text-neutral-500'}>Network</p>
                                <p className={'mt-2 flex items-center gap-2 font-header text-2xl text-neutral-100'}>
                                    <FontAwesomeIcon icon={faArrowDown} className={'text-xs text-venom-400'} />
                                    {rateLabel(stats?.network_rx_bps)}
                                </p>
                                <p className={'mt-1 flex items-center gap-2 text-[10px] text-neutral-600'}>
                                    <FontAwesomeIcon icon={faArrowUp} className={'text-[9px]'} />
                                    {rateLabel(stats?.network_tx_bps)} out
                                </p>
                            </div>
                        </div>

                        <div className={'mt-5 grid gap-4 lg:grid-cols-2'}>
                            <div className={'border border-white/[0.06] p-4'}>
                                <div className={'flex items-center justify-between'}>
                                    <p className={'text-[9px] uppercase tracking-[0.18em] text-neutral-500'}>
                                        CPU history
                                    </p>
                                    <span className={'font-mono text-[10px] text-neutral-500'}>
                                        {cpuSeries.length
                                            ? `${cpuSeries[cpuSeries.length - 1].toFixed(0)}% now`
                                            : 'sampling…'}
                                    </span>
                                </div>
                                <Sparkline values={cpuSeries} />
                            </div>
                            <div className={'border border-white/[0.06] p-4'}>
                                <div className={'flex items-center justify-between'}>
                                    <p className={'text-[9px] uppercase tracking-[0.18em] text-neutral-500'}>
                                        Inbound traffic (KB/s)
                                    </p>
                                    <span className={'font-mono text-[10px] text-neutral-500'}>
                                        {rateLabel(stats?.network_rx_bps)}
                                    </span>
                                </div>
                                <Sparkline values={rxSeries} color={'#38bdf8'} />
                            </div>
                        </div>

                        <div className={'mt-5 grid gap-3 sm:grid-cols-2 lg:grid-cols-4'}>
                            <Stat
                                icon={faTachometerAlt}
                                label={'Guest uptime'}
                                value={uptimeLabel(stats?.guest_uptime_seconds ?? instance.uptime_seconds)}
                            />
                            <Stat
                                icon={faArrowDown}
                                label={'Total received'}
                                value={bytesLabel(stats?.network_rx_bytes)}
                            />
                            <Stat icon={faArrowUp} label={'Total sent'} value={bytesLabel(stats?.network_tx_bytes)} />
                            <Stat
                                icon={faMicrochip}
                                label={'QEMU CPU time'}
                                value={instance.cpu_seconds ? `${instance.cpu_seconds.toFixed(0)}s` : '—'}
                            />
                        </div>

                        {!stats?.available && running && (
                            <p
                                className={
                                    'mt-4 border-l-2 border-amber-500/50 bg-amber-500/[0.06] px-3 py-2 text-[11px] text-amber-200/80'
                                }
                            >
                                Guest statistics are not available yet.{' '}
                                {stats?.reason || 'The SSH service may still be starting.'}
                            </p>
                        )}
                    </section>
                </div>
            )}

            {tab === 'console' && (
                <div className={'space-y-4'}>
                    <section className={`${panelClass} overflow-hidden`}>
                        <div
                            className={
                                'flex flex-wrap items-center justify-between gap-2 border-b border-white/[0.08] px-3 py-3 sm:px-4'
                            }
                        >
                            <div>
                                <p className={'text-[10px] font-bold uppercase tracking-[0.2em] text-neutral-200'}>
                                    VPS console
                                </p>
                                <p className={'mt-0.5 text-[9px] uppercase tracking-[0.14em] text-neutral-600'}>
                                    {consoleMode === 'screen'
                                        ? instance.os === 'windows'
                                            ? 'Live screen · boot output · full keyboard input'
                                            : 'Interactive serial terminal · keyboard input'
                                        : 'SSH command runner · non-interactive'}
                                </p>
                            </div>
                            <div className={'flex flex-wrap items-center gap-2'}>
                                <div className={'flex border border-white/10'}>
                                    <button
                                        type={'button'}
                                        onClick={() => setConsoleMode('screen')}
                                        className={`px-2.5 py-1 text-[9px] uppercase tracking-[0.14em] transition-colors ${
                                            consoleMode === 'screen'
                                                ? 'bg-venom-500/15 text-venom-300'
                                                : 'text-neutral-500 hover:text-neutral-200'
                                        }`}
                                    >
                                        <FontAwesomeIcon icon={faDesktop} className={'mr-1'} /> Console
                                    </button>
                                    <button
                                        type={'button'}
                                        onClick={() => setConsoleMode('ssh')}
                                        className={`px-2.5 py-1 text-[9px] uppercase tracking-[0.14em] transition-colors ${
                                            consoleMode === 'ssh'
                                                ? 'bg-venom-500/15 text-venom-300'
                                                : 'text-neutral-500 hover:text-neutral-200'
                                        }`}
                                    >
                                        <FontAwesomeIcon icon={faTerminal} className={'mr-1'} /> SSH
                                    </button>
                                </div>
                                <span className={'flex items-center gap-1.5 text-[9px] text-neutral-600'}>
                                    <span
                                        className={`h-1.5 w-1.5 ${
                                            running
                                                ? 'bg-venom-500 shadow-[0_0_8px_rgba(140,230,0,0.8)]'
                                                : 'bg-neutral-600'
                                        }`}
                                    />
                                    {instance.state}
                                </span>
                                {consoleMode === 'screen' && (
                                    <>
                                        <button
                                            type={'button'}
                                            className={
                                                'border border-white/10 px-2 py-1 text-[9px] uppercase tracking-[0.14em] text-neutral-400 hover:text-white disabled:opacity-40'
                                            }
                                            disabled={!running || vncBusy}
                                            title={'Reconnect console'}
                                            onClick={() => {
                                                autoVnc.current = '';
                                                void startVnc();
                                            }}
                                        >
                                            <FontAwesomeIcon icon={faSyncAlt} spin={vncBusy} />
                                        </button>
                                        {vncSession?.mode === 'vnc' && (
                                            <button
                                                type={'button'}
                                                className={
                                                    'border border-white/10 px-2 py-1 text-[9px] uppercase tracking-[0.14em] text-neutral-400 hover:text-white disabled:opacity-40'
                                                }
                                                disabled={!vncSession}
                                                title={'Send Ctrl+Alt+Del'}
                                                onClick={() => consoleControl('ctrl-alt-del')}
                                            >
                                                <FontAwesomeIcon icon={faKeyboard} />
                                            </button>
                                        )}
                                        {vncSession?.mode === 'serial' && (
                                            <>
                                                <button
                                                    type={'button'}
                                                    className={
                                                        'border border-white/10 px-2 py-1 text-[9px] uppercase tracking-[0.14em] text-neutral-400 hover:text-white disabled:opacity-40'
                                                    }
                                                    disabled={!vncSession}
                                                    title={'Send Ctrl+C'}
                                                    onClick={() =>
                                                        consoleControl({ type: 'venom-input', text: '\u0003' })
                                                    }
                                                >
                                                    <FontAwesomeIcon icon={faKeyboard} />
                                                </button>
                                                <button
                                                    type={'button'}
                                                    className={
                                                        'border border-white/10 px-2 py-1 text-[9px] uppercase tracking-[0.14em] text-neutral-400 hover:text-white disabled:opacity-40'
                                                    }
                                                    disabled={!vncSession}
                                                    title={'Clear terminal'}
                                                    onClick={() => consoleControl({ type: 'venom-clear' })}
                                                >
                                                    <FontAwesomeIcon icon={faTrashAlt} />
                                                </button>
                                            </>
                                        )}
                                        <button
                                            type={'button'}
                                            className={
                                                'border border-white/10 px-2 py-1 text-[9px] uppercase tracking-[0.14em] text-neutral-400 hover:text-white disabled:opacity-40'
                                            }
                                            disabled={!vncSession}
                                            title={'Fullscreen'}
                                            onClick={fullscreenVnc}
                                        >
                                            <FontAwesomeIcon icon={faExpand} />
                                        </button>
                                    </>
                                )}
                            </div>
                        </div>

                        {consoleMode === 'screen' ? (
                            <div className={'relative bg-black'}>
                                {running && vncSession ? (
                                    <iframe
                                        key={vncKey}
                                        ref={vncFrame}
                                        src={vncSession.src}
                                        title={
                                            vncSession.mode === 'vnc' ? 'VPS screen console' : 'VPS terminal console'
                                        }
                                        className={'h-[420px] w-full border-0 bg-black sm:h-[560px] xl:h-[640px]'}
                                        allow={'clipboard-read; clipboard-write; fullscreen'}
                                        onLoad={() => {
                                            if (vncSession.mode === 'serial') {
                                                vncFrame.current?.contentWindow?.postMessage(
                                                    { type: 'venom-history', text: instance.serial_tail || '' },
                                                    '*'
                                                );
                                            }
                                        }}
                                    />
                                ) : running ? (
                                    <div
                                        className={
                                            'flex h-[420px] flex-col items-center justify-center gap-3 px-5 text-center sm:h-[560px] xl:h-[640px]'
                                        }
                                    >
                                        {vncError ? (
                                            <>
                                                <FontAwesomeIcon
                                                    icon={faDesktop}
                                                    className={'text-2xl text-neutral-700'}
                                                />
                                                <p className={'max-w-md text-xs text-red-300'}>{vncError}</p>
                                                <Button
                                                    size={'small'}
                                                    color={'grey'}
                                                    disabled={vncBusy}
                                                    onClick={() => void startVnc()}
                                                >
                                                    <FontAwesomeIcon icon={faSyncAlt} className={'mr-1.5'} /> Retry
                                                </Button>
                                            </>
                                        ) : (
                                            <>
                                                <FontAwesomeIcon
                                                    icon={faDesktop}
                                                    className={'text-2xl text-neutral-700'}
                                                />
                                                <p className={'text-xs text-neutral-500'}>
                                                    {vncBusy
                                                        ? 'Preparing the console…'
                                                        : instance.os === 'windows'
                                                        ? 'Waiting for the VNC display…'
                                                        : 'Waiting for the serial terminal…'}
                                                </p>
                                                <p className={'max-w-md text-[10px] text-neutral-600'}>
                                                    {instance.os === 'windows'
                                                        ? 'The screen connects as soon as QEMU exposes its VNC display.'
                                                        : 'The terminal connects as soon as QEMU exposes its serial port.'}
                                                </p>
                                            </>
                                        )}
                                    </div>
                                ) : (
                                    <div
                                        className={
                                            'flex h-[420px] flex-col items-center justify-center gap-3 px-5 text-center sm:h-[560px] xl:h-[640px]'
                                        }
                                    >
                                        <span
                                            className={
                                                'flex h-10 w-10 items-center justify-center border border-white/10 text-neutral-500'
                                            }
                                        >
                                            <FontAwesomeIcon icon={faPowerOff} />
                                        </span>
                                        <p className={'text-xs text-neutral-300'}>VPS is {instance.state}.</p>
                                        <p className={'max-w-md text-[10px] text-neutral-600'}>
                                            Start it and the live console will connect automatically. The terminal only
                                            shows output while the VPS is running.
                                        </p>
                                    </div>
                                )}
                            </div>
                        ) : (
                            <>
                                <div
                                    ref={consoleRef}
                                    className={
                                        'h-[420px] overflow-auto bg-black/80 p-4 font-mono text-[11px] leading-relaxed text-neutral-300 sm:h-[520px]'
                                    }
                                >
                                    {instance.os === 'windows' ? (
                                        <p className={'text-neutral-500'}>
                                            The SSH runner is for Linux guests. Use the Console tab for Windows.
                                        </p>
                                    ) : !running ? (
                                        <p className={'text-neutral-500'}>Start the VPS to open a guest console.</p>
                                    ) : (
                                        consoleLines.map((line, index) => (
                                            <div
                                                key={`${index}-${line.type}`}
                                                className={'whitespace-pre-wrap break-words'}
                                            >
                                                {line.type === 'cmd' && (
                                                    <span>
                                                        <span className={'text-venom-400'}>
                                                            {instance.ssh_username || 'venom'}@
                                                            {instance.hostname || 'vps'}
                                                        </span>
                                                        <span className={'text-neutral-500'}>:~$ </span>
                                                        <span className={'text-neutral-100'}>{line.text}</span>
                                                    </span>
                                                )}
                                                {line.type === 'out' && (
                                                    <span className={'text-neutral-300'}>{line.text}</span>
                                                )}
                                                {line.type === 'error' && (
                                                    <span className={'text-red-300'}>{line.text}</span>
                                                )}
                                                {line.type === 'meta' && (
                                                    <span className={'text-neutral-600'}>{line.text}</span>
                                                )}
                                            </div>
                                        ))
                                    )}
                                    {consoleBusy && (
                                        <p className={'mt-1 text-neutral-500'}>
                                            <FontAwesomeIcon icon={faCircleNotch} spin /> running…
                                        </p>
                                    )}
                                </div>

                                <div className={'border-t border-white/[0.08] p-3'}>
                                    <div className={'flex items-center gap-2'}>
                                        <span className={'font-mono text-xs text-venom-400'}>$</span>
                                        <input
                                            ref={consoleInput}
                                            type={'text'}
                                            value={command}
                                            disabled={!running || instance.os === 'windows' || consoleBusy}
                                            onChange={(event) => setCommand(event.target.value)}
                                            onKeyDown={onConsoleKey}
                                            placeholder={
                                                running ? 'Type a command and press Enter' : 'Start the VPS first'
                                            }
                                            className={
                                                'min-w-0 flex-1 border border-white/10 bg-black/50 px-3 py-2 font-mono text-xs text-neutral-100 outline-none focus:border-venom-500/60 disabled:opacity-50'
                                            }
                                            autoComplete={'off'}
                                            spellCheck={false}
                                        />
                                        <Button
                                            size={'small'}
                                            color={'green'}
                                            disabled={
                                                !running || instance.os === 'windows' || consoleBusy || !command.trim()
                                            }
                                            onClick={() => submitCommand()}
                                        >
                                            <FontAwesomeIcon icon={faTerminal} className={'mr-1.5'} /> Run
                                        </Button>
                                    </div>
                                    <div className={'mt-2 flex flex-wrap gap-1.5'}>
                                        {quickCommands.map((item) => (
                                            <button
                                                key={item}
                                                type={'button'}
                                                disabled={!running || instance.os === 'windows' || consoleBusy}
                                                onClick={() => submitCommand(item)}
                                                className={
                                                    'border border-white/10 px-2 py-1 font-mono text-[10px] text-neutral-500 transition-colors hover:border-venom-500/40 hover:text-venom-300 disabled:opacity-40'
                                                }
                                            >
                                                {item}
                                            </button>
                                        ))}
                                    </div>
                                </div>
                            </>
                        )}
                    </section>

                    <div className={'grid gap-4'}>
                        <section className={`${panelClass} p-5`}>
                            <p className={'text-[9px] font-bold uppercase tracking-[0.28em] text-neutral-500'}>
                                Console guide
                            </p>
                            <ul className={'mt-2 space-y-2 text-xs text-neutral-500'}>
                                <li>
                                    {instance.os === 'windows'
                                        ? 'Windows uses the graphical screen console: boot, login and every keystroke.'
                                        : 'This is a real serial terminal: BIOS/boot messages, the login prompt and live keystrokes from the moment the VM starts.'}
                                </li>
                                <li>
                                    Click or tap the console first, then type. Log in as{' '}
                                    <code className={'text-neutral-300'}>{instance.ssh_username || 'venom'}</code> with
                                    the password from Show credentials.
                                </li>
                                <li>The SSH tab is only for quick one-off commands.</li>
                            </ul>
                            {instance.os === 'windows' && instance.vnc_port && instance.ssh_port ? (
                                <div className={'mt-4 space-y-2'}>
                                    <p className={'text-[10px] uppercase tracking-[0.14em] text-neutral-600'}>
                                        External VNC through SSH
                                    </p>
                                    <code
                                        className={
                                            'block break-all bg-black/50 p-3 font-mono text-[10px] text-venom-200'
                                        }
                                    >
                                        ssh -N -L 5900:127.0.0.1:{instance.vnc_port} {instance.ssh_username || 'venom'}@
                                        {nodeHost} -p {instance.ssh_port}
                                    </code>
                                    <div className={'flex flex-wrap items-center gap-2'}>
                                        <CopyButton
                                            value={`ssh -N -L 5900:127.0.0.1:${instance.vnc_port} ${
                                                instance.ssh_username || 'venom'
                                            }@${nodeHost} -p ${instance.ssh_port}`}
                                            label={'Copy command'}
                                        />
                                        {instance.vnc_password && (
                                            <CopyButton value={instance.vnc_password} label={'Copy VNC password'} />
                                        )}
                                    </div>
                                </div>
                            ) : null}
                            <Button size={'small'} color={'grey'} className={'mt-4'} onClick={showCredentials}>
                                <FontAwesomeIcon icon={faKey} className={'mr-1.5'} /> Show credentials
                            </Button>
                        </section>

                        <section className={`${panelClass} p-5`}>
                            <div className={'flex items-center justify-between gap-3'}>
                                <p className={'text-[9px] font-bold uppercase tracking-[0.28em] text-neutral-500'}>
                                    Public access
                                </p>
                                <span
                                    className={`border px-1.5 py-0.5 text-[8px] uppercase tracking-[0.14em] ${
                                        tunnel?.active
                                            ? 'border-venom-500/40 text-venom-300'
                                            : 'border-white/15 text-neutral-500'
                                    }`}
                                >
                                    {tunnel?.active ? 'Live' : 'Off'}
                                </span>
                            </div>
                            <p className={'mt-2 text-xs text-neutral-500'}>
                                {instance.os === 'windows'
                                    ? 'Publish RDP on a public hostname in one click, then connect your Remote Desktop client to the address below. No router or port-forward needed.'
                                    : 'Publish SSH on a public hostname with one click. No router, firewall rule or port-forward needed.'}
                            </p>
                            {tunnel?.active && tunnel.host && tunnel.port ? (
                                <div className={'mt-3 space-y-2'}>
                                    {instance.os === 'windows' ? (
                                        <>
                                            <code
                                                className={
                                                    'block break-all bg-black/50 p-3 font-mono text-[10px] text-venom-200'
                                                }
                                            >
                                                {tunnel.host}:{tunnel.port}
                                            </code>
                                            <div className={'flex flex-wrap items-center gap-2'}>
                                                <CopyButton
                                                    value={`${tunnel.host}:${tunnel.port}`}
                                                    label={'Copy RDP address'}
                                                />
                                                <span
                                                    className={'flex items-center gap-1.5 text-[10px] text-neutral-500'}
                                                >
                                                    <FontAwesomeIcon icon={faClock} className={'text-neutral-600'} />
                                                    {Math.max(0, Math.ceil((tunnel.remaining_seconds || 0) / 60))} min
                                                    left
                                                </span>
                                            </div>
                                            <p className={'text-[10px] text-neutral-600'}>
                                                Use the RDP username and password from Show credentials.
                                            </p>
                                        </>
                                    ) : (
                                        <>
                                            <code
                                                className={
                                                    'block break-all bg-black/50 p-3 font-mono text-[10px] text-venom-200'
                                                }
                                            >
                                                ssh -p {tunnel.port} {instance.ssh_username || 'venom'}@{tunnel.host}
                                            </code>
                                            <div className={'flex flex-wrap items-center gap-2'}>
                                                <CopyButton
                                                    value={`ssh -p ${tunnel.port} ${instance.ssh_username || 'venom'}@${
                                                        tunnel.host
                                                    }`}
                                                    label={'Copy command'}
                                                />
                                                <span
                                                    className={'flex items-center gap-1.5 text-[10px] text-neutral-500'}
                                                >
                                                    <FontAwesomeIcon icon={faClock} className={'text-neutral-600'} />
                                                    {Math.max(0, Math.ceil((tunnel.remaining_seconds || 0) / 60))} min
                                                    left
                                                </span>
                                            </div>
                                        </>
                                    )}
                                </div>
                            ) : null}
                            <Button
                                size={'small'}
                                color={tunnel?.active ? 'grey' : 'primary'}
                                className={'mt-3'}
                                disabled={!running || tunnelBusy}
                                onClick={() => void toggleTunnel()}
                            >
                                <FontAwesomeIcon
                                    icon={tunnelBusy ? faCircleNotch : faGlobe}
                                    spin={tunnelBusy}
                                    className={'mr-1.5'}
                                />
                                {tunnel?.active ? 'Stop public link' : 'Create public link'}
                            </Button>
                            {!running && <p className={'mt-2 text-[10px] text-neutral-600'}>Start the VPS first.</p>}
                            <p className={'mt-2 text-[10px] text-neutral-600'}>
                                Free public links last 60 minutes. Create a new one whenever you need it.
                            </p>
                        </section>
                    </div>
                </div>
            )}

            {tab === 'network' && (
                <div className={'grid gap-4 lg:grid-cols-[1.15fr_0.85fr]'}>
                    <section className={`${panelClass} p-5`}>
                        <div className={'flex items-center justify-between gap-3'}>
                            <div>
                                <p className={'text-[9px] font-bold uppercase tracking-[0.28em] text-neutral-500'}>
                                    Port forwarding
                                </p>
                                <h2 className={'mt-1 text-lg font-semibold text-neutral-100'}>Public tunnel</h2>
                            </div>
                            <span
                                className={`border px-2 py-0.5 text-[8px] uppercase tracking-[0.14em] ${
                                    tunnel?.active
                                        ? 'border-venom-500/40 bg-venom-500/10 text-venom-300'
                                        : 'border-white/15 text-neutral-500'
                                }`}
                            >
                                {tunnel?.active ? 'Live' : 'Off'}
                            </span>
                        </div>
                        <p className={'mt-2 text-xs text-neutral-500'}>
                            Forward any TCP port from the virtual machine to the internet. Choose a provider, enter the
                            guest port (for example 22 for SSH, 80 for a web server or 3389 for RDP) and start the
                            tunnel. No router or firewall change is needed.
                        </p>

                        <div className={'mt-4 grid gap-3 sm:grid-cols-3'}>
                            <label className={'block'}>
                                <span className={'text-[9px] font-bold uppercase tracking-[0.16em] text-neutral-500'}>
                                    Provider
                                </span>
                                <select
                                    className={`${inputClass} mt-1`}
                                    value={tunnelProvider}
                                    disabled={tunnel?.active || !running}
                                    onChange={(event) => {
                                        const provider = event.target.value as 'pinggy' | 'localhost.run';
                                        setTunnelProvider(provider);
                                        if (provider === 'localhost.run') setTunnelMode('http');
                                    }}
                                >
                                    <option value={'pinggy'}>Pinggy</option>
                                    <option value={'localhost.run'}>localhost.run</option>
                                </select>
                            </label>
                            <label className={'block'}>
                                <span className={'text-[9px] font-bold uppercase tracking-[0.16em] text-neutral-500'}>
                                    Protocol
                                </span>
                                <select
                                    className={`${inputClass} mt-1`}
                                    value={tunnelProvider === 'localhost.run' ? 'http' : tunnelMode}
                                    disabled={tunnel?.active || !running || tunnelProvider === 'localhost.run'}
                                    onChange={(event) => setTunnelMode(event.target.value as 'tcp' | 'http')}
                                >
                                    <option value={'tcp'}>TCP</option>
                                    <option value={'http'}>HTTP / HTTPS</option>
                                </select>
                            </label>
                            <label className={'block'}>
                                <span className={'text-[9px] font-bold uppercase tracking-[0.16em] text-neutral-500'}>
                                    Guest port
                                </span>
                                <input
                                    type={'number'}
                                    min={1}
                                    max={65535}
                                    className={`${inputClass} mt-1`}
                                    value={tunnelGuestPort}
                                    disabled={tunnel?.active || !running}
                                    onChange={(event) => setTunnelGuestPort(event.target.value)}
                                />
                            </label>
                        </div>

                        <div className={'mt-4 flex flex-wrap items-center gap-2'}>
                            <Button
                                color={tunnel?.active ? 'grey' : 'primary'}
                                size={'small'}
                                disabled={!running || tunnelBusy}
                                onClick={() =>
                                    void toggleTunnel({
                                        provider: tunnelProvider,
                                        mode: tunnelProvider === 'localhost.run' ? 'http' : tunnelMode,
                                        guest_port: Number(tunnelGuestPort) || 22,
                                    })
                                }
                            >
                                <FontAwesomeIcon
                                    icon={tunnelBusy ? faCircleNotch : faGlobe}
                                    spin={tunnelBusy}
                                    className={'mr-1.5'}
                                />
                                {tunnel?.active ? 'Stop tunnel' : 'Start tunnel'}
                            </Button>
                            <Button
                                color={'grey'}
                                size={'small'}
                                disabled={tunnelBusy}
                                onClick={() => void refreshTunnel()}
                            >
                                <FontAwesomeIcon icon={faSyncAlt} className={'mr-1.5'} /> Refresh status
                            </Button>
                            {!running && <p className={'text-[10px] text-neutral-600'}>Start the VPS first.</p>}
                        </div>

                        {tunnel?.active && tunnel.host ? (
                            <div className={'mt-4 space-y-3 border border-venom-500/25 bg-venom-500/[0.06] p-4'}>
                                <div>
                                    <p className={'text-[9px] font-bold uppercase tracking-[0.16em] text-neutral-500'}>
                                        Public address
                                    </p>
                                    <code className={'mt-1 block break-all font-mono text-sm text-venom-200'}>
                                        {tunnel.mode === 'http'
                                            ? tunnel.url || `https://${tunnel.host}`
                                            : `${tunnel.host}:${tunnel.port}`}
                                    </code>
                                </div>
                                <div className={'flex flex-wrap items-center gap-2'}>
                                    <CopyButton
                                        value={
                                            tunnel.mode === 'http'
                                                ? tunnel.url || `https://${tunnel.host}`
                                                : `${tunnel.host}:${tunnel.port}`
                                        }
                                        label={'Copy address'}
                                    />
                                    {tunnel.guest_port ? (
                                        <span
                                            className={
                                                'border border-white/10 px-2 py-0.5 font-mono text-[10px] text-neutral-400'
                                            }
                                        >
                                            guest :{tunnel.guest_port}
                                        </span>
                                    ) : null}
                                    <span className={'flex items-center gap-1.5 text-[10px] text-neutral-500'}>
                                        <FontAwesomeIcon icon={faClock} className={'text-neutral-600'} />
                                        {Math.max(0, Math.ceil((tunnel.remaining_seconds || 0) / 60))} min left
                                    </span>
                                </div>
                                {tunnel.mode !== 'http' && tunnel.port ? (
                                    <p className={'text-[10px] text-neutral-500'}>
                                        Connect with{' '}
                                        <code className={'text-neutral-300'}>
                                            ssh -p {tunnel.port} user@{tunnel.host}
                                        </code>{' '}
                                        or use this host and port in your client.
                                    </p>
                                ) : null}
                            </div>
                        ) : null}

                        <p className={'mt-3 text-[10px] text-neutral-600'}>
                            Free tunnels last up to 60 minutes. Stop and start again to get a new address.
                        </p>
                    </section>

                    <section className={`${panelClass} flex flex-col overflow-hidden`}>
                        <div
                            className={'flex items-center justify-between gap-2 border-b border-white/[0.08] px-4 py-3'}
                        >
                            <p className={'text-[9px] font-bold uppercase tracking-[0.24em] text-neutral-500'}>
                                Tunnel log
                            </p>
                            <span className={'font-mono text-[9px] text-neutral-700'}>
                                {tunnel?.provider || tunnelProvider}
                                {tunnel?.guest_port ? ` · :${tunnel.guest_port}` : ''}
                            </span>
                        </div>
                        <pre
                            className={
                                'min-h-[16rem] flex-1 overflow-auto whitespace-pre-wrap break-all bg-black/40 p-3 font-mono text-[10px] leading-relaxed text-neutral-400'
                            }
                        >
                            {tunnelLog || 'No tunnel output yet. Start a tunnel to see the provider log here.'}
                        </pre>
                    </section>
                </div>
            )}

            {tab === 'files' && (
                <section className={`${panelClass} overflow-hidden`}>
                    <div className={'flex flex-wrap items-center gap-2 border-b border-white/[0.08] px-3 py-3 sm:px-4'}>
                        <button
                            type={'button'}
                            className={
                                'border border-white/10 px-2 py-1 text-[9px] uppercase tracking-[0.14em] text-neutral-400 hover:text-white disabled:opacity-40'
                            }
                            disabled={filesPath === '/'}
                            onClick={() => setFilesPath('/' + crumbs.slice(0, -1).join('/'))}
                        >
                            <FontAwesomeIcon icon={faArrowLeft} className={'mr-1'} /> Up
                        </button>
                        <div className={'flex min-w-0 flex-1 flex-wrap items-center gap-1 text-[11px]'}>
                            <button
                                type={'button'}
                                className={'text-neutral-500 hover:text-venom-300'}
                                onClick={() => setFilesPath('/')}
                            >
                                /
                            </button>
                            {crumbs.map((crumb, index) => (
                                <React.Fragment key={`${crumb}-${index}`}>
                                    <button
                                        type={'button'}
                                        className={'text-neutral-500 hover:text-venom-300'}
                                        onClick={() => setFilesPath('/' + crumbs.slice(0, index + 1).join('/'))}
                                    >
                                        {crumb}
                                    </button>
                                    {index < crumbs.length - 1 && <span className={'text-neutral-700'}>/</span>}
                                </React.Fragment>
                            ))}
                        </div>
                        <input
                            ref={uploadInput}
                            type={'file'}
                            className={'hidden'}
                            onChange={(event) => {
                                const file = event.target.files?.[0];
                                if (file) uploadFile(file);
                            }}
                        />
                        <Button
                            size={'xsmall'}
                            color={'grey'}
                            disabled={fileBusy || !running}
                            onClick={() => uploadInput.current?.click()}
                        >
                            <FontAwesomeIcon icon={faUpload} className={'mr-1.5'} /> Upload
                        </Button>
                        <Button size={'xsmall'} color={'grey'} disabled={fileBusy || !running} onClick={makeFolder}>
                            <FontAwesomeIcon icon={faFolderPlus} className={'mr-1.5'} /> Folder
                        </Button>
                        <button
                            type={'button'}
                            className={
                                'border border-white/10 px-2 py-1 text-[9px] uppercase tracking-[0.14em] text-neutral-400 hover:text-white'
                            }
                            onClick={refreshFiles}
                        >
                            <FontAwesomeIcon icon={faSyncAlt} /> <span className={'hidden sm:inline'}>Refresh</span>
                        </button>
                    </div>

                    {uploadProgress !== null && (
                        <div className={'border-b border-white/[0.06] px-3 py-2 sm:px-4'}>
                            <div className={'flex items-center justify-between gap-3 text-[10px] text-neutral-400'}>
                                <span className={'truncate'}>Uploading {uploadName || 'file'}…</span>
                                <span className={'shrink-0 font-mono text-venom-300'}>
                                    {uploadProgress < 0 ? '…' : `${uploadProgress}%`}
                                </span>
                            </div>
                            <div className={'mt-1.5 h-1 w-full overflow-hidden bg-white/10'}>
                                <div
                                    className={
                                        uploadProgress < 0
                                            ? 'h-full w-1/3 animate-pulse bg-venom-500'
                                            : 'h-full bg-venom-500 transition-[width] duration-200'
                                    }
                                    style={uploadProgress < 0 ? undefined : { width: `${uploadProgress}%` }}
                                />
                            </div>
                        </div>
                    )}

                    <div
                        className={'flex flex-wrap items-center gap-1.5 border-b border-white/[0.06] px-3 py-2 sm:px-4'}
                    >
                        <span className={'text-[9px] uppercase tracking-[0.14em] text-neutral-600'}>Shortcuts</span>
                        {quickPaths.map((path) => (
                            <button
                                key={path}
                                type={'button'}
                                onClick={() => setFilesPath(path)}
                                className={`border px-2 py-0.5 font-mono text-[10px] transition-colors ${
                                    filesPath === path
                                        ? 'border-venom-500/40 text-venom-300'
                                        : 'border-white/10 text-neutral-500 hover:text-neutral-200'
                                }`}
                            >
                                {path === '/home/venom' ? `/home/${instance.ssh_username || 'venom'}` : path}
                            </button>
                        ))}
                    </div>

                    {instance.os !== 'linux' ? (
                        <div className={'px-5 py-10 text-center text-sm text-neutral-500'}>
                            The file manager works on Linux VPS instances over SFTP. For Windows, connect with RDP and
                            use Explorer or WinSCP.
                        </div>
                    ) : !running ? (
                        <div className={'px-5 py-10 text-center'}>
                            <FontAwesomeIcon icon={faFolder} className={'text-2xl text-neutral-700'} />
                            <p className={'mt-3 text-sm text-neutral-400'}>Start the VPS to browse its files.</p>
                            {instance.state !== 'provisioning' && (
                                <Button
                                    size={'small'}
                                    color={'green'}
                                    className={'mt-4'}
                                    onClick={() => runAction('start')}
                                >
                                    <FontAwesomeIcon icon={faPlay} className={'mr-1.5'} /> Start VPS
                                </Button>
                            )}
                        </div>
                    ) : filesError ? (
                        <div className={'px-5 py-10 text-center'}>
                            <p className={'text-sm text-red-300'}>
                                {filesError?.response?.data?.error || 'Could not reach the guest over SFTP.'}
                            </p>
                            <p className={'mx-auto mt-2 max-w-lg text-xs text-neutral-600'}>
                                Give the guest a minute to finish booting, then retry. VPS created before helper v1.3.0
                                have no injected SSH account — reinstall them from Settings.
                            </p>
                            <Button size={'small'} color={'grey'} className={'mt-4'} onClick={refreshFiles}>
                                <FontAwesomeIcon icon={faSyncAlt} className={'mr-1.5'} /> Retry
                            </Button>
                        </div>
                    ) : !filesData ? (
                        <Spinner centered />
                    ) : filesData.entries.length === 0 ? (
                        <div className={'px-5 py-10 text-center'}>
                            <FontAwesomeIcon icon={faBoxOpen} className={'text-2xl text-neutral-700'} />
                            <p className={'mt-3 text-sm text-neutral-400'}>This folder is empty.</p>
                            <div className={'mt-4 flex flex-wrap justify-center gap-2'}>
                                <Button size={'xsmall'} color={'grey'} onClick={() => setFilesPath('/')}>
                                    <FontAwesomeIcon icon={faFolder} className={'mr-1'} /> Open root
                                </Button>
                                <Button size={'xsmall'} color={'grey'} onClick={() => setFilesPath('/home/venom')}>
                                    <FontAwesomeIcon icon={faFolder} className={'mr-1'} /> Home
                                </Button>
                            </div>
                        </div>
                    ) : (
                        <div className={'divide-y divide-white/[0.04]'}>
                            {filesData.entries.map((entry) => (
                                <div
                                    key={entry.path}
                                    className={
                                        'group flex items-center gap-2 px-3 py-2.5 hover:bg-white/[0.02] sm:gap-3 sm:px-4'
                                    }
                                >
                                    <FontAwesomeIcon
                                        icon={entry.type === 'dir' ? faFolder : faFile}
                                        className={entry.type === 'dir' ? 'text-venom-400' : 'text-neutral-600'}
                                    />
                                    <button
                                        type={'button'}
                                        className={
                                            'min-w-0 flex-1 truncate text-left text-xs text-neutral-200 hover:text-venom-300'
                                        }
                                        onClick={() => openEntry(entry)}
                                        title={entry.type === 'file' ? 'Download' : 'Open folder'}
                                    >
                                        {entry.name}
                                    </button>
                                    <span
                                        className={
                                            'hidden w-20 text-right font-mono text-[10px] text-neutral-600 sm:block'
                                        }
                                    >
                                        {entry.type === 'dir' ? 'folder' : bytesLabel(entry.size)}
                                    </span>
                                    <span
                                        className={
                                            'hidden w-40 text-right font-mono text-[10px] text-neutral-600 lg:block'
                                        }
                                    >
                                        {dateLabel(entry.modified)}
                                    </span>
                                    <div
                                        className={
                                            'flex shrink-0 items-center gap-0.5 opacity-70 group-hover:opacity-100'
                                        }
                                    >
                                        {entry.type === 'file' && (
                                            <button
                                                type={'button'}
                                                title={'Download'}
                                                className={'px-1.5 py-1 text-neutral-500 hover:text-venom-300'}
                                                onClick={() => downloadEntry(entry)}
                                            >
                                                <FontAwesomeIcon icon={faDownload} className={'text-[10px]'} />
                                            </button>
                                        )}
                                        <button
                                            type={'button'}
                                            title={'Rename'}
                                            className={'px-1.5 py-1 text-neutral-500 hover:text-venom-300'}
                                            onClick={() => renameEntry(entry)}
                                        >
                                            <FontAwesomeIcon icon={faPen} className={'text-[10px]'} />
                                        </button>
                                        <button
                                            type={'button'}
                                            title={'Delete'}
                                            className={'px-1.5 py-1 text-neutral-500 hover:text-red-300'}
                                            onClick={() => removeEntry(entry)}
                                        >
                                            <FontAwesomeIcon icon={faTrashAlt} className={'text-[10px]'} />
                                        </button>
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}

                    <div
                        className={
                            'flex flex-wrap items-center justify-between gap-2 border-t border-white/[0.06] px-3 py-2 text-[10px] text-neutral-600 sm:px-4'
                        }
                    >
                        <span>
                            {filesData?.entries.length ?? 0} items · SFTP as {instance.ssh_username || 'venom'} · 1 GB
                            max per upload
                        </span>
                        <span>
                            {filesData?.free_bytes !== null && filesData?.free_bytes !== undefined
                                ? `${bytesLabel(filesData.free_bytes)} free`
                                : ''}
                        </span>
                    </div>
                </section>
            )}

            {tab === 'backups' && (
                <section className={`${panelClass} overflow-hidden`}>
                    <div className={'border-b border-white/[0.08] px-4 py-3'}>
                        <div className={'flex flex-wrap items-center justify-between gap-3'}>
                            <div>
                                <p className={'text-[10px] font-bold uppercase tracking-[0.2em] text-neutral-200'}>
                                    Disk backups
                                </p>
                                <p className={'mt-0.5 text-[10px] text-neutral-600'}>
                                    Compressed qcow2 copies stored on this node. The guest pauses briefly while a backup
                                    is taken.
                                </p>
                            </div>
                            <div className={'flex w-full flex-wrap items-center gap-2 sm:w-auto'}>
                                <input
                                    type={'text'}
                                    value={backupLabel}
                                    maxLength={80}
                                    onChange={(event) => setBackupLabel(event.target.value)}
                                    placeholder={'Backup label (optional)'}
                                    className={`${inputClass} h-8 flex-1 py-1.5 text-xs sm:w-56 sm:flex-none`}
                                />
                                <Button size={'xsmall'} color={'green'} disabled={locked} onClick={createBackup}>
                                    <FontAwesomeIcon icon={faPlus} className={'mr-1.5'} /> Create backup
                                </Button>
                            </div>
                        </div>
                    </div>

                    {!backupsData ? (
                        <Spinner centered />
                    ) : backupsData.backups.length === 0 ? (
                        <div className={'px-5 py-10 text-center'}>
                            <FontAwesomeIcon icon={faBoxOpen} className={'text-2xl text-neutral-700'} />
                            <p className={'mt-3 text-sm text-neutral-400'}>No backups yet.</p>
                            <p className={'mt-1 text-xs text-neutral-600'}>
                                Create a backup before risky changes. Restoring replaces the current disk.
                            </p>
                        </div>
                    ) : (
                        <div className={'divide-y divide-white/[0.04]'}>
                            {backupsData.backups.map((backup) => (
                                <div key={backup.id} className={'flex flex-wrap items-center gap-3 px-4 py-3'}>
                                    <FontAwesomeIcon icon={faDatabase} className={'text-neutral-600'} />
                                    <div className={'min-w-0 flex-1'}>
                                        <p className={'truncate text-xs text-neutral-200'}>
                                            {backup.label || 'Manual backup'}
                                        </p>
                                        <p className={'mt-0.5 text-[10px] text-neutral-600'}>
                                            {dateLabel(backup.created_at)} · {bytesLabel(backup.size_bytes)} ·{' '}
                                            {backup.id}
                                        </p>
                                    </div>
                                    <div className={'flex items-center gap-2'}>
                                        <Button
                                            size={'xsmall'}
                                            color={'grey'}
                                            disabled={locked}
                                            onClick={() => restoreBackup(backup)}
                                        >
                                            <FontAwesomeIcon icon={faRedoAlt} className={'mr-1'} /> Restore
                                        </Button>
                                        <Button
                                            size={'xsmall'}
                                            color={'red'}
                                            isSecondary
                                            disabled={!!operation}
                                            onClick={() => destroyBackup(backup)}
                                        >
                                            <FontAwesomeIcon icon={faTrashAlt} />
                                        </Button>
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}
                </section>
            )}

            {tab === 'settings' && (
                <div className={'grid gap-4 xl:grid-cols-2'}>
                    <section className={`${panelClass} p-4 sm:p-5`}>
                        <p className={'text-[9px] font-bold uppercase tracking-[0.28em] text-neutral-500'}>General</p>
                        <div className={'mt-4 space-y-4'}>
                            <div>
                                <label className={'text-[10px] uppercase tracking-[0.14em] text-neutral-500'}>
                                    Display name
                                </label>
                                <div className={'mt-1.5 flex gap-2'}>
                                    <input
                                        type={'text'}
                                        className={inputClass}
                                        value={nameDraft}
                                        maxLength={64}
                                        onChange={(event) => setNameDraft(event.target.value)}
                                    />
                                    <Button
                                        size={'small'}
                                        color={'grey'}
                                        disabled={!nameDraft.trim() || nameDraft.trim() === instance.name}
                                        onClick={saveName}
                                    >
                                        <FontAwesomeIcon icon={faSave} />
                                    </Button>
                                </div>
                                <p className={'mt-1 text-[10px] text-neutral-600'}>
                                    The hostname inside the guest is {instance.hostname || 'not set'}.
                                </p>
                            </div>

                            <div className={'flex items-start justify-between gap-4 border-t border-white/[0.06] pt-4'}>
                                <div>
                                    <p className={'text-xs text-neutral-200'}>Start automatically on boot</p>
                                    <p className={'mt-1 text-[10px] text-neutral-600'}>
                                        The VPS helper starts this machine when the node reboots.
                                    </p>
                                </div>
                                <button
                                    type={'button'}
                                    className={`relative h-6 w-11 shrink-0 border transition-colors ${
                                        instance.autostart
                                            ? 'border-venom-500/60 bg-venom-500/20'
                                            : 'border-white/15 bg-white/[0.04]'
                                    }`}
                                    onClick={toggleAutostart}
                                    aria-pressed={!!instance.autostart}
                                >
                                    <span
                                        className={`absolute top-0.5 h-4 w-4 transition-all ${
                                            instance.autostart ? 'left-6 bg-venom-400' : 'left-0.5 bg-neutral-500'
                                        }`}
                                    />
                                </button>
                            </div>

                            <div className={'border-t border-white/[0.06] pt-4'}>
                                <p className={'text-xs text-neutral-200'}>Access</p>
                                <div className={'mt-2 flex flex-wrap gap-2'}>
                                    <Button size={'xsmall'} color={'grey'} onClick={showCredentials}>
                                        <FontAwesomeIcon icon={faKey} className={'mr-1.5'} /> Credentials
                                    </Button>
                                    <CopyButton
                                        value={`${nodeHost}:${instance.ssh_port || instance.rdp_port || ''}`}
                                        label={'Endpoint'}
                                    />
                                </div>
                                <p className={'mt-2 text-[10px] text-neutral-600'}>
                                    Password authentication is enabled for the{' '}
                                    {instance.os === 'windows' ? 'RDP' : 'SSH'} account.
                                </p>
                            </div>
                        </div>
                    </section>

                    <section className={`${panelClass} p-4 sm:p-5`}>
                        <p className={'text-[9px] font-bold uppercase tracking-[0.28em] text-neutral-500'}>
                            Resize CPU &amp; RAM
                        </p>
                        <div className={'mt-4 space-y-4'}>
                            <p className={'text-[10px] text-neutral-600'}>
                                Currently {instance.memory_mb ?? '—'} MB and {instance.vcpu ?? '—'} vCPU. Stop the VPS
                                before changing these values; they take effect on the next start. Disk size cannot be
                                shrunk.
                            </p>
                            <div className={'grid gap-3 sm:grid-cols-2'}>
                                <div>
                                    <label className={'text-[10px] uppercase tracking-[0.14em] text-neutral-500'}>
                                        Memory (MB)
                                    </label>
                                    <input
                                        type={'number'}
                                        min={256}
                                        step={256}
                                        className={`${inputClass} mt-1.5`}
                                        value={memoryDraft}
                                        onChange={(event) => setMemoryDraft(event.target.value)}
                                    />
                                </div>
                                <div>
                                    <label className={'text-[10px] uppercase tracking-[0.14em] text-neutral-500'}>
                                        vCPU
                                    </label>
                                    <input
                                        type={'number'}
                                        min={1}
                                        step={1}
                                        className={`${inputClass} mt-1.5`}
                                        value={vcpuDraft}
                                        onChange={(event) => setVcpuDraft(event.target.value)}
                                    />
                                </div>
                            </div>
                            <div className={'flex flex-wrap items-center gap-3'}>
                                <Button
                                    size={'xsmall'}
                                    color={'grey'}
                                    disabled={
                                        locked ||
                                        instance.state === 'running' ||
                                        (Number(memoryDraft) === instance.memory_mb &&
                                            Number(vcpuDraft) === instance.vcpu)
                                    }
                                    onClick={saveResize}
                                >
                                    <FontAwesomeIcon icon={faSave} className={'mr-1.5'} /> Save resources
                                </Button>
                                {instance.state === 'running' && (
                                    <span className={'text-[10px] text-amber-300/80'}>
                                        Stop the VPS to enable resizing.
                                    </span>
                                )}
                            </div>
                        </div>
                    </section>

                    <section className={`${panelClass} p-4 sm:p-5`}>
                        <p className={'text-[9px] font-bold uppercase tracking-[0.28em] text-neutral-500'}>
                            Backdrop &amp; branding
                        </p>
                        <div className={'mt-4 space-y-3'}>
                            <p className={'text-[10px] text-neutral-600'}>
                                Personalise this VPS page with a GIF, image or a public URL. The backdrop is shown
                                behind the machine header.
                            </p>
                            {instance.background ? (
                                <div className={'overflow-hidden border border-white/10'}>
                                    <div
                                        className={'h-24 bg-cover bg-center'}
                                        style={{ backgroundImage: `url(${instance.background})` }}
                                    />
                                </div>
                            ) : null}
                            <input
                                ref={bgInput}
                                type={'file'}
                                accept={'image/png,image/jpeg,image/webp,image/gif'}
                                className={'hidden'}
                                onChange={(event) => {
                                    void uploadBackground(event.target.files?.[0]);
                                    event.target.value = '';
                                }}
                            />
                            <div className={'flex flex-wrap gap-2'}>
                                <Button
                                    size={'xsmall'}
                                    color={'grey'}
                                    disabled={bgBusy}
                                    onClick={() => bgInput.current?.click()}
                                >
                                    <FontAwesomeIcon
                                        icon={bgBusy ? faCircleNotch : faUpload}
                                        spin={bgBusy}
                                        className={'mr-1.5'}
                                    />
                                    Upload image / GIF
                                </Button>
                                {instance.background ? (
                                    <Button size={'xsmall'} color={'grey'} disabled={bgBusy} onClick={clearBackground}>
                                        <FontAwesomeIcon icon={faTrashAlt} className={'mr-1.5'} /> Clear
                                    </Button>
                                ) : null}
                            </div>
                            <div className={'flex gap-2'}>
                                <input
                                    type={'text'}
                                    className={inputClass}
                                    placeholder={'https://example.com/backdrop.gif'}
                                    value={bgUrl}
                                    onChange={(event) => setBgUrl(event.target.value)}
                                />
                                <Button
                                    size={'small'}
                                    color={'grey'}
                                    disabled={bgBusy || !bgUrl.trim()}
                                    onClick={setBackgroundUrl}
                                >
                                    Set URL
                                </Button>
                            </div>
                            <p className={'text-[10px] text-neutral-600'}>PNG, JPEG, WebP or GIF up to 16 MB.</p>
                        </div>
                    </section>

                    <section className={`${panelClass} p-4 sm:p-5`}>
                        <p className={'text-[9px] font-bold uppercase tracking-[0.28em] text-neutral-500'}>
                            Maintenance
                        </p>
                        <div className={'mt-4 space-y-4'}>
                            <div className={'border border-white/[0.06] p-4'}>
                                <p className={'text-xs text-neutral-200'}>Reinstall the operating system</p>
                                <p className={'mt-1 text-[10px] text-neutral-600'}>
                                    Wipes the disk and provisions a fresh install with a new password. Backups are kept.
                                    Choose another image to switch operating systems.
                                </p>
                                <div className={'mt-3 flex flex-wrap items-center gap-2'}>
                                    <select
                                        value={reinstallImage || instance.image}
                                        onChange={(event) => setReinstallImage(event.target.value)}
                                        className={`${inputClass} max-w-xs py-2 text-xs`}
                                    >
                                        {images.length === 0 && (
                                            <option value={instance.image}>{instance.image}</option>
                                        )}
                                        {images.map((image) => (
                                            <option
                                                key={image.key}
                                                value={image.key}
                                                disabled={image.min_disk_gb > (instance.disk_gb || 0)}
                                            >
                                                {image.label} · min {image.min_disk_gb} GB
                                            </option>
                                        ))}
                                    </select>
                                    <Button
                                        size={'xsmall'}
                                        color={'grey'}
                                        disabled={locked}
                                        onClick={() => runAction('reinstall')}
                                    >
                                        <FontAwesomeIcon icon={faRedoAlt} className={'mr-1.5'} /> Reinstall
                                    </Button>
                                </div>
                                {reinstallImage && reinstallImage !== instance.image && (
                                    <p className={'mt-2 text-[10px] text-amber-300/80'}>
                                        Switching from {instance.image} to {reinstallImage}. The disk must be large
                                        enough for the new image.
                                    </p>
                                )}
                            </div>

                            <div className={'border border-red-500/30 bg-red-500/[0.04] p-4'}>
                                <p className={'text-xs text-red-200'}>Destroy this VPS</p>
                                <p className={'mt-1 text-[10px] text-red-300/60'}>
                                    Deletes the VM, its disk and all backups. This cannot be undone.
                                </p>
                                <Button
                                    size={'xsmall'}
                                    color={'red'}
                                    isSecondary
                                    className={'mt-3'}
                                    disabled={locked}
                                    onClick={() => runAction('destroy')}
                                >
                                    <FontAwesomeIcon icon={faTrashAlt} className={'mr-1.5'} /> Destroy VPS
                                </Button>
                            </div>
                        </div>
                    </section>
                </div>
            )}

            {credentials && (
                <CredentialsModal credentials={credentials} nodeHost={nodeHost} onClose={() => setCredentials(null)} />
            )}
        </PageContentBlock>
    );
};
