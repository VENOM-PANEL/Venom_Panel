import React, { useEffect, useMemo, useRef, useState } from 'react';
import { useHistory } from 'react-router-dom';
import useSWR from 'swr';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import {
    faCircleNotch,
    faCopy,
    faDesktop,
    faEraser,
    faExpand,
    faHdd,
    faKeyboard,
    faMemory,
    faMicrochip,
    faNetworkWired,
    faPen,
    faPlay,
    faPlus,
    faPowerOff,
    faServer,
    faStop,
    faSyncAlt,
    faTerminal,
    faTrashAlt,
} from '@fortawesome/free-solid-svg-icons';
import PageContentBlock from '@/components/elements/PageContentBlock';
import Spinner from '@/components/elements/Spinner';
import Button from '@/components/elements/Button';
import { useFlashKey } from '@/plugins/useFlash';
import {
    createVpsConsoleSession,
    deployVps,
    getVpsCatalogue,
    getVpsOperation,
    renameVps,
    VpsCatalogue,
    VpsImage,
    VpsInstance,
    VpsNode,
    VpsPlan,
    vpsAction,
} from '@/api/vps';

const inputClass =
    'w-full border border-white/10 bg-black/40 px-3 py-2.5 text-sm text-neutral-100 outline-none transition-colors focus:border-venom-500/60';
const panelClass = 'border border-white/[0.08] bg-[#070b09]';

const planIssue = (plan: VpsPlan | undefined, image?: VpsImage, node?: VpsNode): string | null => {
    if (!plan) return 'Choose a plan';
    if (node) {
        if (!node.online) return 'That node is offline';
        if (node.out_of_stock) return 'Out of stock on this node';
        if (plan.memory_mb > node.free_memory_mb) return 'Not enough RAM on this node';
        if (plan.disk_gb + 2 > node.free_disk_gb) return 'Not enough disk on this node';
    } else if (!plan.fits_node) {
        return 'Not enough node capacity';
    }
    if (!plan.fits_quota) return 'Exceeds your quota';
    if (image && (plan.memory_mb < image.min_memory_mb || plan.disk_gb < image.min_disk_gb)) {
        return `${image.label} needs more resources`;
    }

    return null;
};

const stateColor = (state: string): string => {
    switch (state) {
        case 'running':
            return 'text-venom-300 border-venom-500/40 bg-venom-500/10';
        case 'provisioning':
            return 'text-amber-300 border-amber-500/40 bg-amber-500/10';
        case 'error':
        case 'failed':
            return 'text-red-300 border-red-500/40 bg-red-500/10';
        default:
            return 'text-neutral-400 border-white/15 bg-white/[0.04]';
    }
};

const dateLabel = (value?: string | number | null): string => {
    if (!value) return '';
    const date = typeof value === 'number' ? new Date(value * 1000) : new Date(value);

    return isNaN(date.getTime()) ? '' : date.toLocaleString();
};

const uptimeLabel = (seconds?: number | null): string => {
    if (!seconds || seconds <= 0) return '';
    const days = Math.floor(seconds / 86400);
    const hours = Math.floor((seconds % 86400) / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    if (days) return `${days}d ${hours}h`;
    if (hours) return `${hours}h ${minutes}m`;

    return `${minutes}m`;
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

const ConsoleModal = ({ instance, onClose }: { instance: VpsInstance; onClose: () => void }) => {
    const frame = useRef<HTMLIFrameElement | null>(null);
    const [session, setSession] = useState<{ src: string; mode: 'serial' | 'vnc' } | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [key, setKey] = useState(0);

    const running = instance.state === 'running';

    const applyTicket = (ticket: Awaited<ReturnType<typeof createVpsConsoleSession>>) => {
        if (ticket.mode === 'serial') {
            const params = new URLSearchParams({ path: ticket.path || 'console-ws', token: ticket.token });
            setSession({ src: `/console/venom-terminal.html#${params.toString()}`, mode: 'serial' });
        } else {
            const params = new URLSearchParams({
                path: ticket.path || 'vnc-ws',
                token: ticket.token,
                password: ticket.password,
            });
            setSession({ src: `/novnc/vnc_venom.html#${params.toString()}`, mode: 'vnc' });
        }
        setKey((value) => value + 1);
    };

    useEffect(() => {
        if (!running) return;
        let cancelled = false;
        setBusy(true);
        setError(null);

        createVpsConsoleSession(instance.uuid)
            .then((ticket) => {
                if (cancelled) return;
                applyTicket(ticket);
            })
            .catch((exception: any) => {
                if (cancelled) return;
                setError(exception?.response?.data?.error || 'Could not open the console.');
            })
            .finally(() => {
                if (!cancelled) setBusy(false);
            });

        return () => {
            cancelled = true;
        };
    }, [instance.uuid, running]);

    useEffect(() => {
        const onMessage = (event: MessageEvent) => {
            if (event.data?.type !== 'venom-console-ready' || session?.mode !== 'serial') return;
            frame.current?.contentWindow?.postMessage({ type: 'venom-history', text: instance.serial_tail || '' }, '*');
        };
        window.addEventListener('message', onMessage);

        return () => window.removeEventListener('message', onMessage);
    }, [session?.mode, instance.serial_tail]);

    const control = (message: unknown) => frame.current?.contentWindow?.postMessage(message, '*');

    const reconnect = () => {
        if (!running) return;
        setSession(null);
        setBusy(true);
        createVpsConsoleSession(instance.uuid)
            .then(applyTicket)
            .catch((exception: any) => setError(exception?.response?.data?.error || 'Could not open the console.'))
            .finally(() => setBusy(false));
    };

    const headerButton =
        'border border-white/10 px-2.5 py-1 text-[10px] uppercase tracking-[0.16em] text-neutral-400 hover:text-white disabled:opacity-40';

    return (
        <div className={'fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-3 sm:p-4'} onClick={onClose}>
            <div
                className={
                    'flex max-h-[90vh] w-full max-w-4xl flex-col overflow-hidden border border-white/15 bg-[#050806]'
                }
                onClick={(event) => event.stopPropagation()}
            >
                <div className={'flex flex-wrap items-center justify-between gap-2 border-b border-white/10 px-4 py-3'}>
                    <div>
                        <p className={'font-header text-sm font-semibold uppercase tracking-[0.18em] text-neutral-100'}>
                            Console · {instance.name}
                        </p>
                        <p className={'mt-1 text-[10px] uppercase tracking-[0.2em] text-neutral-600'}>
                            {instance.hostname || instance.uuid}
                            {running
                                ? session?.mode === 'vnc'
                                    ? ' · live screen'
                                    : ' · live serial terminal'
                                : ' · VPS is stopped'}
                        </p>
                    </div>
                    <div className={'flex flex-wrap items-center gap-2'}>
                        <button
                            type={'button'}
                            className={headerButton}
                            disabled={!running || busy}
                            onClick={reconnect}
                        >
                            <FontAwesomeIcon icon={faSyncAlt} spin={busy} className={'mr-1.5'} />
                            Reconnect
                        </button>
                        {session && (
                            <>
                                <button
                                    type={'button'}
                                    className={headerButton}
                                    title={session.mode === 'vnc' ? 'Send Ctrl+Alt+Del' : 'Send Ctrl+C'}
                                    onClick={() =>
                                        control(
                                            session.mode === 'vnc'
                                                ? 'ctrl-alt-del'
                                                : { type: 'venom-input', text: '\u0003' }
                                        )
                                    }
                                >
                                    <FontAwesomeIcon icon={faKeyboard} />
                                </button>
                                <button
                                    type={'button'}
                                    className={headerButton}
                                    title={'Clear terminal'}
                                    onClick={() => control({ type: 'venom-clear' })}
                                >
                                    <FontAwesomeIcon icon={faEraser} />
                                </button>
                                <button
                                    type={'button'}
                                    className={headerButton}
                                    title={'Fullscreen'}
                                    onClick={() => frame.current?.requestFullscreen?.().catch(() => undefined)}
                                >
                                    <FontAwesomeIcon icon={faExpand} />
                                </button>
                            </>
                        )}
                        <button type={'button'} className={headerButton} onClick={onClose}>
                            Close
                        </button>
                    </div>
                </div>

                {running && session ? (
                    <iframe
                        key={key}
                        ref={frame}
                        src={session.src}
                        title={'VPS console'}
                        className={'h-[58vh] w-full border-0 bg-black sm:h-[62vh]'}
                        allow={'clipboard-read; clipboard-write; fullscreen'}
                        onLoad={() =>
                            session.mode === 'serial' &&
                            frame.current?.contentWindow?.postMessage(
                                { type: 'venom-history', text: instance.serial_tail || '' },
                                '*'
                            )
                        }
                    />
                ) : (
                    <div className={'flex min-h-[240px] flex-col items-center justify-center gap-3 px-5 text-center'}>
                        <span className={'text-[10px] uppercase tracking-[0.16em] text-neutral-600'}>
                            Console offline
                        </span>
                        <p className={'max-w-sm text-xs text-neutral-400'}>
                            {running
                                ? busy
                                    ? 'Preparing the console…'
                                    : error || 'Console unavailable.'
                                : 'Start the VPS to open the interactive console. It connects by itself once the machine is running.'}
                        </p>
                    </div>
                )}

                <div className={'flex items-center justify-between gap-2 border-t border-white/10 px-4 py-2'}>
                    <span className={'text-[10px] uppercase tracking-[0.16em] text-neutral-600'}>
                        {running ? 'Click the console, then type.' : 'VPS stopped'}
                    </span>
                    <a
                        href={`/vps/${instance.uuid}?tab=console`}
                        className={'text-[10px] uppercase tracking-[0.16em] text-venom-300 hover:text-venom-200'}
                    >
                        Open full console →
                    </a>
                </div>
            </div>
        </div>
    );
};

export interface VpsCredentials {
    name: string;
    os: string;
    host: string;
    port: number | null;
    username?: string;
    password: string;
    vnc: string | null;
    vncPort: number | null;
}

const storedChoice = (key: string, fallback: string): string => {
    try {
        return window.localStorage.getItem(key) || fallback;
    } catch {
        return fallback;
    }
};

const CopyButton = ({ value }: { value: string }) => (
    <button
        type={'button'}
        title={'Copy'}
        className={
            'shrink-0 border border-white/10 px-1.5 py-1 text-neutral-500 transition-colors hover:border-venom-500/40 hover:text-venom-300'
        }
        onClick={() => copyText(value)}
    >
        <FontAwesomeIcon icon={faCopy} className={'text-[10px]'} />
    </button>
);

const CredentialsModal = ({ credentials, onClose }: { credentials: VpsCredentials; onClose: () => void }) => (
    <div className={'fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-4'} onClick={onClose}>
        <div
            className={'w-full max-w-lg border border-venom-500/40 bg-[#050806] p-6'}
            onClick={(event) => event.stopPropagation()}
        >
            <p className={'text-[9px] font-bold uppercase tracking-[0.28em] text-venom-400'}>Deployment complete</p>
            <h2 className={'mt-2 font-header text-2xl font-semibold text-neutral-50'}>{credentials.name}</h2>
            <p className={'mt-1 text-xs text-neutral-500'}>
                Save these credentials now. For security they are only shown after the operation completes.
            </p>

            <dl className={'mt-5 space-y-4 text-sm'}>
                {credentials.os === 'linux' && (
                    <>
                        <div>
                            <dt className={'text-[10px] uppercase tracking-[0.16em] text-neutral-500'}>SSH</dt>
                            <dd className={'mt-1 flex items-start gap-2'}>
                                <code className={'min-w-0 flex-1 break-all font-mono text-xs text-venom-200'}>
                                    {credentials.port
                                        ? `ssh ${credentials.username || 'venom'}@${credentials.host} -p ${
                                              credentials.port
                                          }`
                                        : `ssh ${credentials.username || 'venom'}@${credentials.host}`}
                                </code>
                                <CopyButton
                                    value={
                                        credentials.port
                                            ? `ssh ${credentials.username || 'venom'}@${credentials.host} -p ${
                                                  credentials.port
                                              }`
                                            : `ssh ${credentials.username || 'venom'}@${credentials.host}`
                                    }
                                />
                            </dd>
                        </div>
                        <div>
                            <dt className={'text-[10px] uppercase tracking-[0.16em] text-neutral-500'}>
                                Password for user{' '}
                                <span className={'text-neutral-300'}>{credentials.username || 'venom'}</span>
                            </dt>
                            <dd className={'mt-1 flex items-start gap-2'}>
                                <code className={'min-w-0 flex-1 break-all font-mono text-xs text-neutral-100'}>
                                    {credentials.password}
                                </code>
                                <CopyButton value={credentials.password} />
                            </dd>
                        </div>
                    </>
                )}
                {credentials.os !== 'linux' && (
                    <div>
                        <dt className={'text-[10px] uppercase tracking-[0.16em] text-neutral-500'}>RDP</dt>
                        <dd className={'mt-1 flex items-start gap-2'}>
                            <code className={'min-w-0 flex-1 font-mono text-xs text-venom-200'}>
                                {credentials.port ? `${credentials.host}:${credentials.port}` : credentials.host}
                            </code>
                            <CopyButton
                                value={credentials.port ? `${credentials.host}:${credentials.port}` : credentials.host}
                            />
                        </dd>
                    </div>
                )}
                {credentials.vnc && (
                    <div>
                        <dt className={'text-[10px] uppercase tracking-[0.16em] text-neutral-500'}>
                            VNC (localhost only)
                        </dt>
                        <dd className={'mt-1 flex items-start gap-2'}>
                            <code className={'min-w-0 flex-1 font-mono text-xs text-neutral-300'}>
                                {credentials.vncPort ? `127.0.0.1:${credentials.vncPort}` : 'localhost'} ·{' '}
                                {credentials.vnc}
                            </code>
                            <CopyButton
                                value={`${credentials.vncPort ? `127.0.0.1:${credentials.vncPort}` : 'localhost'} ${
                                    credentials.vnc
                                }`}
                            />
                        </dd>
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
                I saved these credentials
            </button>
        </div>
    </div>
);

export default () => {
    const { clearFlashes, addError, clearAndAddHttpError } = useFlashKey('vps');
    const history = useHistory();

    const { data, error, mutate } = useSWR<VpsCatalogue>('/api/client/vps', getVpsCatalogue, {
        refreshInterval: 5000,
        revalidateOnFocus: true,
    });

    const [imageKey, setImageKey] = useState(() => storedChoice('venom:vps:image', 'debian-12'));
    const [planKey, setPlanKey] = useState(() => storedChoice('venom:vps:plan', 'starter'));
    const [nodeId, setNodeId] = useState<number | null>(null);
    const [sshUsername, setSshUsername] = useState('venom');
    const [name, setName] = useState('');
    const [hostname, setHostname] = useState('');
    const [sshKey, setSshKey] = useState('');
    const [password, setPassword] = useState('');
    const [busy, setBusy] = useState(false);
    const [actionBusy, setActionBusy] = useState<string | null>(null);
    const [operation, setOperation] = useState<{ id: string; message: string } | null>(null);
    const [consoleUuid, setConsoleUuid] = useState<string | null>(null);
    const [credentials, setCredentials] = useState<VpsCredentials | null>(null);
    const timer = useRef<number | null>(null);

    const image = useMemo(() => data?.images.find((item) => item.key === imageKey), [data, imageKey]);
    const plan = useMemo(() => data?.plans.find((item) => item.key === planKey), [data, planKey]);
    const nodes = data?.nodes || [];
    const node = useMemo(() => nodes.find((item) => item.id === nodeId), [nodes, nodeId]);
    const nodePlans = useMemo(
        () => (data?.plans || []).filter((item) => !item.node_id || item.node_id === nodeId),
        [data, nodeId]
    );

    useEffect(() => {
        if (!data || !nodes.length) return;
        if (nodeId && nodes.some((item) => item.id === nodeId)) return;
        const next = nodes.find((item) => item.online && !item.out_of_stock) || nodes[0];
        setNodeId(next.id);
    }, [data, nodes, nodeId]);

    useEffect(() => {
        if (!nodePlans.length) return;
        if (nodePlans.some((item) => item.key === planKey)) return;
        const next = nodePlans.find((item) => !planIssue(item, image, node));
        setPlanKey(next?.key || nodePlans[0].key);
    }, [nodePlans, planKey, image, node]);

    useEffect(() => {
        if (error) clearAndAddHttpError(error);
    }, [error]);

    useEffect(() => {
        if (!data || !image || !plan) return;
        if (planIssue(plan, image, node)) {
            const next = data.plans.find((item) => !planIssue(item, image, node));
            if (next) setPlanKey(next.key);
        }
    }, [data, imageKey, image, plan, node]);

    useEffect(() => {
        try {
            window.localStorage.setItem('venom:vps:image', imageKey);
        } catch {
            // ignore storage failures (private mode)
        }
    }, [imageKey]);

    useEffect(() => {
        try {
            window.localStorage.setItem('venom:vps:plan', planKey);
        } catch {
            // ignore storage failures (private mode)
        }
    }, [planKey]);

    useEffect(() => {
        clearFlashes();

        return () => {
            if (timer.current) window.clearTimeout(timer.current);
        };
    }, []);

    const stopPolling = () => {
        if (timer.current) {
            window.clearTimeout(timer.current);
            timer.current = null;
        }
    };

    const track = (id: string, done: () => void, label?: { name: string; os: string; username?: string }) => {
        stopPolling();
        setOperation({ id, message: 'Queued…' });

        const tick = async () => {
            try {
                const status = await getVpsOperation(id);
                if (!status.done) {
                    setOperation({ id, message: status.message || 'Working…' });
                    timer.current = window.setTimeout(tick, 2500);
                    return;
                }

                stopPolling();
                setOperation(null);
                if (status.ok === false) {
                    addError(status.error || status.message || 'The operation failed.');
                } else if (label) {
                    const result = (status.result || {}) as Record<string, unknown>;
                    const generated = typeof result.password === 'string' ? result.password : '';
                    if (generated) {
                        setCredentials({
                            name: label.name,
                            os: label.os,
                            host: node?.fqdn || data?.node_host || window.location.hostname,
                            username: label.username || 'venom',
                            port: typeof result.ssh_port === 'number' ? result.ssh_port : null,
                            password: generated,
                            vnc: typeof result.vnc_password === 'string' ? result.vnc_password : null,
                            vncPort: typeof result.vnc_port === 'number' ? result.vnc_port : null,
                        });
                    }
                }
                done();
            } catch (exception) {
                stopPolling();
                setOperation(null);
                clearAndAddHttpError(exception as Error);
            }
        };

        timer.current = window.setTimeout(tick, 1500);
    };

    const onDeploy = async () => {
        if (!data || !image || !plan) return;
        clearFlashes();

        if (!name.trim()) {
            addError('Give your VPS a name first.');
            return;
        }
        if (!node) {
            addError('Choose a location.');
            return;
        }
        if (!node.online) {
            addError('That location is offline. Choose another node.');
            return;
        }
        if (node.out_of_stock) {
            addError('That node is out of stock. Choose another location.');
            return;
        }
        if (planIssue(plan, image, node)) {
            addError(planIssue(plan, image, node) as string);
            return;
        }

        const username = sshUsername.trim().toLowerCase() || 'venom';
        if (image.os === 'linux' && !/^[a-z_][a-z0-9_-]{0,31}$/.test(username)) {
            addError('SSH username must start with a letter or underscore and use only letters, numbers, _ or -.');
            return;
        }

        setBusy(true);
        const deployName = name.trim();
        try {
            const result = await deployVps({
                name: deployName,
                hostname: hostname.trim() || undefined,
                node_id: node.id,
                ssh_username: image.os === 'linux' ? username : undefined,
                plan: plan.key,
                image: image.key,
                ssh_key: image.os === 'linux' ? sshKey.trim() || undefined : undefined,
                password: image.os === 'linux' ? password.trim() || undefined : undefined,
            });
            setName('');
            setHostname('');
            setSshKey('');
            setPassword('');
            track(result.operation, () => mutate(), { name: deployName, os: image.os, username });
        } catch (exception: any) {
            addError(exception?.response?.data?.error || 'Could not queue the deployment.');
        } finally {
            setBusy(false);
        }
    };

    const runAction = async (instance: VpsInstance, action: string) => {
        if (action === 'destroy' && !window.confirm(`Destroy ${instance.name}? This cannot be undone.`)) {
            return;
        }
        if (
            action === 'reinstall' &&
            !window.confirm(`Reinstall ${instance.name}? The disk will be wiped and a new password generated.`)
        ) {
            return;
        }

        clearFlashes();
        setActionBusy(`${instance.uuid}:${action}`);
        try {
            const result = await vpsAction(instance.uuid, action);
            track(result.operation, () => mutate(), {
                name: instance.name,
                os: instance.os,
                username: instance.ssh_username,
            });
        } catch (exception: any) {
            addError(exception?.response?.data?.error || `Could not queue ${action}.`);
        } finally {
            setActionBusy(null);
        }
    };

    const renameInstance = async (instance: VpsInstance) => {
        const name = window.prompt('New name for this VPS', instance.name)?.trim();
        if (!name || name === instance.name) {
            return;
        }
        clearFlashes();
        try {
            await renameVps(instance.uuid, name);
            mutate();
        } catch (exception: any) {
            addError(exception?.response?.data?.error || 'Could not rename this VPS.');
        }
    };

    const consoleInstance = data?.instances.find((item) => item.uuid === consoleUuid);
    const nodeHost = consoleInstance?.node_host || data?.node_host || window.location.hostname;
    const quota = data?.quota;
    const memoryPercent = quota ? Math.min(100, Math.round((quota.used_memory_mb / quota.max_memory_mb) * 100)) : 0;
    const diskPercent = quota ? Math.min(100, Math.round((quota.used_disk_gb / quota.max_disk_gb) * 100)) : 0;

    return (
        <PageContentBlock title={'Deploy VPS'} showFlashKey={'vps'}>
            <section className={`${panelClass} relative mb-6 overflow-hidden px-6 py-7 sm:px-8`}>
                <div
                    className={
                        'pointer-events-none absolute -right-4 -top-10 select-none font-header text-[8rem] font-bold leading-none text-white/[0.02] sm:text-[11rem]'
                    }
                >
                    CLOUD
                </div>
                <div className={'relative'}>
                    <div className={'flex items-center gap-2.5'}>
                        <span className={'h-1.5 w-1.5 bg-venom-500 shadow-[0_0_10px_rgba(140,230,0,0.9)]'} />
                        <p className={'text-[9px] font-bold uppercase tracking-[0.32em] text-neutral-500'}>
                            Venom / virtual machines
                        </p>
                    </div>
                    <h1
                        className={'mt-3 font-header text-4xl font-semibold tracking-tight text-neutral-50 sm:text-5xl'}
                    >
                        Deploy a VPS
                    </h1>
                    <p className={'mt-2 max-w-2xl text-sm leading-relaxed text-neutral-500'}>
                        Pick an operating system and a plan. Your machine boots on this node with its own SSH or RDP
                        endpoint in under a minute.
                    </p>
                    <div className={'mt-5 flex flex-wrap gap-2'}>
                        <span
                            className={
                                'border border-white/10 bg-white/[0.03] px-2.5 py-1 text-[9px] font-semibold uppercase tracking-[0.16em] text-neutral-400'
                            }
                        >
                            {(data?.capabilities.accel || '…').toUpperCase()} acceleration
                        </span>
                        <span
                            className={
                                'border border-white/10 bg-white/[0.03] px-2.5 py-1 text-[9px] font-semibold uppercase tracking-[0.16em] text-neutral-400'
                            }
                        >
                            {data?.capabilities.cpus ?? '—'} vCPU ·{' '}
                            {Math.round((data?.capabilities.memory_mb || 0) / 1024)} GB RAM
                        </span>
                        <span
                            className={
                                'border border-white/10 bg-white/[0.03] px-2.5 py-1 text-[9px] font-semibold uppercase tracking-[0.16em] text-neutral-400'
                            }
                        >
                            {data?.capabilities.disk_free_gb ?? '—'} GB free
                        </span>
                    </div>
                </div>
            </section>

            {data && !data.available && (
                <div className={'mb-6 border border-amber-500/30 bg-amber-500/[0.07] px-4 py-3 text-sm text-amber-200'}>
                    The VPS helper is not ready on this node. Ask an administrator to install it with{' '}
                    <code className={'text-amber-100'}>php artisan venom:vps:install-helper</code>.
                </div>
            )}

            {data && data.deploy_enabled === false && (
                <div className={'mb-6 border border-red-500/30 bg-red-500/[0.07] px-4 py-3 text-sm text-red-200'}>
                    VPS deployment is currently disabled by an administrator. Existing machines can still be managed.
                </div>
            )}

            {!data && !error && <Spinner centered />}

            {data && (
                <div className={'grid gap-6 lg:grid-cols-[minmax(0,1fr)_340px]'}>
                    <div className={'min-w-0 space-y-6'}>
                        {data.permission && !data.permission.allowed && (
                            <div
                                className={
                                    'border-l-2 border-amber-500 bg-amber-500/[0.07] px-4 py-3 text-xs text-amber-200'
                                }
                            >
                                VPS deployment is disabled for your account. Ask an administrator to enable it in your
                                user profile.
                            </div>
                        )}
                        <section className={`${panelClass} p-5 sm:p-6`}>
                            <div className={'flex items-end justify-between gap-4'}>
                                <div>
                                    <p className={'text-[9px] font-bold uppercase tracking-[0.28em] text-venom-400'}>
                                        Step 01
                                    </p>
                                    <h2 className={'mt-1 font-header text-xl font-semibold text-neutral-100'}>
                                        Operating system
                                    </h2>
                                </div>
                                {image?.cached && (
                                    <span className={'text-[9px] uppercase tracking-[0.16em] text-venom-400'}>
                                        Image cached
                                    </span>
                                )}
                            </div>
                            <div className={'mt-4 grid gap-3 sm:grid-cols-2'}>
                                {data.images.map((item) => {
                                    const active = item.key === imageKey;
                                    return (
                                        <button
                                            key={item.key}
                                            type={'button'}
                                            onClick={() => setImageKey(item.key)}
                                            className={`group border p-4 text-left transition-all ${
                                                active
                                                    ? 'border-venom-500/60 bg-venom-500/[0.07]'
                                                    : 'border-white/10 bg-black/20 hover:border-white/20'
                                            }`}
                                        >
                                            <div className={'flex items-start justify-between gap-3'}>
                                                <span
                                                    className={
                                                        'flex items-center gap-2.5 text-sm font-semibold text-neutral-100'
                                                    }
                                                >
                                                    <FontAwesomeIcon
                                                        icon={item.os === 'windows' ? faDesktop : faServer}
                                                        className={active ? 'text-venom-400' : 'text-neutral-500'}
                                                    />
                                                    {item.icon && (
                                                        <img
                                                            src={item.icon}
                                                            alt={''}
                                                            className={'h-5 w-5 shrink-0 object-contain'}
                                                        />
                                                    )}
                                                    {item.label}
                                                </span>
                                                <span
                                                    className={`border px-1.5 py-0.5 text-[8px] uppercase tracking-[0.14em] ${
                                                        item.os === 'windows'
                                                            ? 'border-sky-500/40 text-sky-300'
                                                            : 'border-white/15 text-neutral-500'
                                                    }`}
                                                >
                                                    {item.os}
                                                </span>
                                            </div>
                                            <p className={'mt-2 text-xs leading-relaxed text-neutral-500'}>
                                                {item.description}
                                            </p>
                                            <p
                                                className={
                                                    'mt-2 text-[9px] uppercase tracking-[0.16em] text-neutral-600'
                                                }
                                            >
                                                min {Math.round((item.min_memory_mb / 1024) * 10) / 10} GB RAM ·{' '}
                                                {item.min_disk_gb} GB disk
                                            </p>
                                        </button>
                                    );
                                })}
                            </div>
                        </section>

                        <section className={`${panelClass} p-5 sm:p-6`}>
                            <div className={'flex items-end justify-between gap-4'}>
                                <div>
                                    <p className={'text-[9px] font-bold uppercase tracking-[0.28em] text-venom-400'}>
                                        Step 02
                                    </p>
                                    <h2 className={'mt-1 font-header text-xl font-semibold text-neutral-100'}>
                                        Location &amp; node
                                    </h2>
                                </div>
                                <span className={'text-[9px] uppercase tracking-[0.16em] text-neutral-600'}>
                                    {nodes.filter((item) => item.online && !item.out_of_stock).length} available
                                </span>
                            </div>
                            <p className={'mt-1 text-xs text-neutral-500'}>
                                Every node shows its remaining capacity. Full nodes are marked out of stock.
                            </p>
                            <div className={'mt-4 grid gap-3 sm:grid-cols-2'}>
                                {nodes.length === 0 && (
                                    <div className={'border border-white/10 bg-black/20 p-4 text-xs text-neutral-500'}>
                                        No nodes are configured yet.
                                    </div>
                                )}
                                {nodes.map((item) => {
                                    const active = item.id === nodeId;
                                    const blocked = !item.online || item.out_of_stock;
                                    const statusLabel = !item.online
                                        ? 'Offline'
                                        : item.out_of_stock
                                        ? 'Out of stock'
                                        : 'Available';
                                    const statusClass = !item.online
                                        ? 'border-red-500/40 text-red-300'
                                        : item.out_of_stock
                                        ? 'border-amber-500/40 text-amber-300'
                                        : 'border-venom-500/40 text-venom-300';
                                    return (
                                        <button
                                            key={item.id}
                                            type={'button'}
                                            disabled={blocked}
                                            onClick={() => setNodeId(item.id)}
                                            className={`border p-4 text-left transition-all ${
                                                active
                                                    ? 'border-venom-500/60 bg-venom-500/[0.07]'
                                                    : 'border-white/10 bg-black/20 hover:border-white/20'
                                            } ${blocked ? 'cursor-not-allowed opacity-60' : ''}`}
                                        >
                                            <div className={'flex items-start justify-between gap-3'}>
                                                <div className={'min-w-0'}>
                                                    <p className={'truncate text-sm font-semibold text-neutral-100'}>
                                                        {item.location.long}
                                                    </p>
                                                    <p
                                                        className={
                                                            'mt-0.5 truncate font-mono text-[10px] text-neutral-500'
                                                        }
                                                    >
                                                        {item.name} · {item.fqdn}
                                                    </p>
                                                </div>
                                                <span
                                                    className={`shrink-0 border px-1.5 py-0.5 text-[8px] uppercase tracking-[0.14em] ${statusClass}`}
                                                >
                                                    {statusLabel}
                                                </span>
                                            </div>
                                            <div
                                                className={'mt-3 flex items-center gap-4 text-[10px] text-neutral-400'}
                                            >
                                                <span className={'flex items-center gap-1.5'}>
                                                    <FontAwesomeIcon icon={faMemory} className={'text-neutral-600'} />
                                                    {item.free_memory_mb} MB free
                                                </span>
                                                <span className={'flex items-center gap-1.5'}>
                                                    <FontAwesomeIcon icon={faHdd} className={'text-neutral-600'} />
                                                    {item.free_disk_gb} GB free
                                                </span>
                                            </div>
                                        </button>
                                    );
                                })}
                            </div>
                        </section>

                        <section className={`${panelClass} p-5 sm:p-6`}>
                            <p className={'text-[9px] font-bold uppercase tracking-[0.28em] text-venom-400'}>Step 03</p>
                            <h2 className={'mt-1 font-header text-xl font-semibold text-neutral-100'}>Plan</h2>
                            <div className={'mt-4 space-y-2.5'}>
                                {nodePlans.map((item) => {
                                    const active = item.key === planKey;
                                    const issue = planIssue(item, image, node);
                                    return (
                                        <button
                                            key={item.key}
                                            type={'button'}
                                            disabled={!!issue}
                                            onClick={() => setPlanKey(item.key)}
                                            className={`flex w-full flex-wrap items-center justify-between gap-3 border px-4 py-3 text-left transition-all ${
                                                active
                                                    ? 'border-venom-500/60 bg-venom-500/[0.07]'
                                                    : 'border-white/10 bg-black/20 hover:border-white/20'
                                            } ${issue ? 'cursor-not-allowed opacity-50' : ''}`}
                                        >
                                            <div className={'min-w-0'}>
                                                <p className={'text-sm font-semibold text-neutral-100'}>{item.label}</p>
                                                <p className={'mt-0.5 truncate text-[10px] text-neutral-500'}>
                                                    {item.description}
                                                </p>
                                                {item.price_cents !== null && item.price_cents !== undefined && (
                                                    <p className={'mt-1 text-[10px] font-semibold text-venom-300'}>
                                                        {item.currency || 'USD'} {(item.price_cents / 100).toFixed(2)}
                                                        <span className={'font-normal text-neutral-600'}> / month</span>
                                                    </p>
                                                )}
                                            </div>
                                            <div
                                                className={
                                                    'flex items-center gap-4 text-[10px] uppercase tracking-[0.12em] text-neutral-400'
                                                }
                                            >
                                                <span className={'flex items-center gap-1.5'}>
                                                    <FontAwesomeIcon icon={faMemory} className={'text-neutral-600'} />
                                                    {Math.round((item.memory_mb / 1024) * 10) / 10} GB
                                                </span>
                                                <span className={'flex items-center gap-1.5'}>
                                                    <FontAwesomeIcon
                                                        icon={faMicrochip}
                                                        className={'text-neutral-600'}
                                                    />
                                                    {item.vcpu} vCPU
                                                </span>
                                                <span className={'flex items-center gap-1.5'}>
                                                    <FontAwesomeIcon icon={faHdd} className={'text-neutral-600'} />
                                                    {item.disk_gb} GB
                                                </span>
                                            </div>
                                            {issue && (
                                                <span
                                                    className={
                                                        'w-full text-[9px] uppercase tracking-[0.14em] text-amber-500/80'
                                                    }
                                                >
                                                    {issue}
                                                </span>
                                            )}
                                        </button>
                                    );
                                })}
                            </div>
                        </section>

                        <section className={`${panelClass} p-5 sm:p-6`}>
                            <p className={'text-[9px] font-bold uppercase tracking-[0.28em] text-venom-400'}>Step 04</p>
                            <h2 className={'mt-1 font-header text-xl font-semibold text-neutral-100'}>Details</h2>
                            <div className={'mt-4 grid gap-4 sm:grid-cols-2'}>
                                <label className={'block'}>
                                    <span
                                        className={
                                            'mb-1.5 block text-[10px] uppercase tracking-[0.18em] text-neutral-500'
                                        }
                                    >
                                        Name
                                    </span>
                                    <input
                                        className={inputClass}
                                        value={name}
                                        maxLength={64}
                                        placeholder={'My production VPS'}
                                        onChange={(event) => setName(event.target.value)}
                                    />
                                </label>
                                <label className={'block'}>
                                    <span
                                        className={
                                            'mb-1.5 block text-[10px] uppercase tracking-[0.18em] text-neutral-500'
                                        }
                                    >
                                        Hostname <span className={'text-neutral-700'}>(optional)</span>
                                    </span>
                                    <input
                                        className={inputClass}
                                        value={hostname}
                                        maxLength={64}
                                        placeholder={'auto-generated'}
                                        onChange={(event) => setHostname(event.target.value.toLowerCase())}
                                    />
                                </label>
                            </div>

                            {image?.os === 'linux' ? (
                                <div className={'mt-4 space-y-4'}>
                                    <label className={'block'}>
                                        <span
                                            className={
                                                'mb-1.5 block text-[10px] uppercase tracking-[0.18em] text-neutral-500'
                                            }
                                        >
                                            SSH username
                                        </span>
                                        <input
                                            className={inputClass}
                                            value={sshUsername}
                                            maxLength={32}
                                            placeholder={'venom'}
                                            onChange={(event) =>
                                                setSshUsername(
                                                    event.target.value.toLowerCase().replace(/[^a-z0-9_-]/g, '')
                                                )
                                            }
                                        />
                                        <span className={'mt-1 block text-[10px] text-neutral-600'}>
                                            This guest account gets sudo. Defaults to <code>venom</code>.
                                        </span>
                                    </label>
                                    <label className={'block'}>
                                        <span
                                            className={
                                                'mb-1.5 block text-[10px] uppercase tracking-[0.18em] text-neutral-500'
                                            }
                                        >
                                            SSH public key <span className={'text-neutral-700'}>(recommended)</span>
                                        </span>
                                        <textarea
                                            className={`${inputClass} h-24 resize-y font-mono text-[11px]`}
                                            value={sshKey}
                                            placeholder={'ssh-ed25519 AAAA... you@laptop'}
                                            onChange={(event) => setSshKey(event.target.value)}
                                        />
                                    </label>
                                    <label className={'block'}>
                                        <span
                                            className={
                                                'mb-1.5 block text-[10px] uppercase tracking-[0.18em] text-neutral-500'
                                            }
                                        >
                                            SSH password{' '}
                                            <span className={'text-neutral-700'}>(optional, auto-generated)</span>
                                        </span>
                                        <input
                                            className={inputClass}
                                            type={'password'}
                                            value={password}
                                            maxLength={128}
                                            placeholder={'Leave blank to generate one'}
                                            onChange={(event) => setPassword(event.target.value)}
                                        />
                                    </label>
                                </div>
                            ) : (
                                <div
                                    className={
                                        'mt-4 border border-sky-500/20 bg-sky-500/[0.05] px-4 py-3 text-xs leading-relaxed text-sky-200'
                                    }
                                >
                                    Windows images boot into the desktop over VNC. RDP becomes available after the image
                                    finishes its first boot. Use the console button on the instance card to watch it.
                                </div>
                            )}
                        </section>
                    </div>

                    <aside className={'space-y-4 lg:sticky lg:top-24 lg:self-start'}>
                        <section className={`${panelClass} p-5`}>
                            <p className={'text-[9px] font-bold uppercase tracking-[0.28em] text-neutral-500'}>
                                Summary
                            </p>
                            <dl className={'mt-4 space-y-3 text-sm'}>
                                <div className={'flex items-center justify-between gap-3'}>
                                    <dt className={'text-neutral-500'}>Operating system</dt>
                                    <dd className={'text-right font-medium text-neutral-200'}>{image?.label || '—'}</dd>
                                </div>
                                <div className={'flex items-center justify-between gap-3'}>
                                    <dt className={'text-neutral-500'}>Plan</dt>
                                    <dd className={'text-right font-medium text-neutral-200'}>{plan?.label || '—'}</dd>
                                </div>
                                <div className={'flex items-center justify-between gap-3'}>
                                    <dt className={'text-neutral-500'}>Resources</dt>
                                    <dd className={'text-right font-medium text-neutral-200'}>
                                        {plan
                                            ? `${Math.round((plan.memory_mb / 1024) * 10) / 10} GB · ${
                                                  plan.vcpu
                                              } vCPU · ${plan.disk_gb} GB`
                                            : '—'}
                                    </dd>
                                </div>
                                <div className={'flex items-center justify-between gap-3'}>
                                    <dt className={'text-neutral-500'}>Node</dt>
                                    <dd className={'text-right font-mono text-xs text-neutral-300'}>
                                        {node ? node.name : nodeHost}
                                        {node && (
                                            <span className={'block font-sans text-[10px] text-neutral-600'}>
                                                {node.location.long} · {node.fqdn}
                                            </span>
                                        )}
                                    </dd>
                                </div>
                                {image?.os === 'linux' && (
                                    <div className={'flex items-center justify-between gap-3'}>
                                        <dt className={'text-neutral-500'}>SSH user</dt>
                                        <dd className={'text-right font-mono text-xs text-neutral-300'}>
                                            {sshUsername || 'venom'}
                                        </dd>
                                    </div>
                                )}
                            </dl>
                            <button
                                type={'button'}
                                disabled={
                                    busy ||
                                    !!operation ||
                                    !data.available ||
                                    !data.permission?.allowed ||
                                    data.deploy_enabled === false ||
                                    !node ||
                                    !node.online ||
                                    node.out_of_stock ||
                                    !!planIssue(plan, image, node)
                                }
                                onClick={onDeploy}
                                className={
                                    'mt-5 flex w-full items-center justify-center gap-2 border border-venom-500/60 bg-venom-500/15 px-4 py-3 text-[11px] font-bold uppercase tracking-[0.18em] text-venom-200 transition-colors hover:bg-venom-500/25 disabled:cursor-not-allowed disabled:opacity-40'
                                }
                            >
                                <FontAwesomeIcon
                                    icon={busy || operation ? faCircleNotch : faPlus}
                                    spin={busy || !!operation}
                                />
                                {operation ? 'Provisioning…' : busy ? 'Queueing…' : 'Deploy VPS'}
                            </button>
                            {operation && (
                                <p className={'mt-3 truncate font-mono text-[10px] text-amber-300/80'}>
                                    {operation.message}
                                </p>
                            )}
                        </section>

                        {quota && (
                            <section className={`${panelClass} p-5`}>
                                <p className={'text-[9px] font-bold uppercase tracking-[0.28em] text-neutral-500'}>
                                    Your quota
                                </p>
                                <div className={'mt-4 space-y-4'}>
                                    <div>
                                        <div
                                            className={
                                                'flex items-center justify-between text-[10px] uppercase tracking-[0.14em] text-neutral-500'
                                            }
                                        >
                                            <span>Memory</span>
                                            <span>
                                                {quota.used_memory_mb} / {quota.max_memory_mb} MB
                                            </span>
                                        </div>
                                        <div className={'mt-1.5 h-1.5 w-full bg-white/[0.06]'}>
                                            <div
                                                className={'h-full bg-venom-500'}
                                                style={{ width: `${memoryPercent}%` }}
                                            />
                                        </div>
                                    </div>
                                    <div>
                                        <div
                                            className={
                                                'flex items-center justify-between text-[10px] uppercase tracking-[0.14em] text-neutral-500'
                                            }
                                        >
                                            <span>Disk</span>
                                            <span>
                                                {quota.used_disk_gb} / {quota.max_disk_gb} GB
                                            </span>
                                        </div>
                                        <div className={'mt-1.5 h-1.5 w-full bg-white/[0.06]'}>
                                            <div
                                                className={'h-full bg-venom-500'}
                                                style={{ width: `${diskPercent}%` }}
                                            />
                                        </div>
                                    </div>
                                    <p className={'text-[10px] text-neutral-600'}>
                                        {quota.used_instances} of {quota.max_instances} machines used
                                    </p>
                                </div>
                            </section>
                        )}
                    </aside>
                </div>
            )}

            {data && (
                <section className={'mt-8'}>
                    <div className={'mb-3 flex items-end justify-between gap-4'}>
                        <div>
                            <p className={'text-[9px] font-bold uppercase tracking-[0.28em] text-neutral-500'}>
                                Your fleet
                            </p>
                            <h2 className={'mt-1 font-header text-2xl font-semibold text-neutral-100'}>
                                Virtual machines
                            </h2>
                        </div>
                        <button
                            type={'button'}
                            className={
                                'text-[10px] uppercase tracking-[0.18em] text-neutral-500 transition-colors hover:text-neutral-200'
                            }
                            onClick={() => mutate()}
                        >
                            <FontAwesomeIcon icon={faSyncAlt} className={'mr-1.5'} />
                            Refresh
                        </button>
                    </div>

                    {data.instances.length === 0 ? (
                        <div className={`${panelClass} px-5 py-10 text-center`}>
                            <FontAwesomeIcon icon={faServer} className={'text-2xl text-neutral-700'} />
                            <p className={'mt-3 text-sm text-neutral-400'}>No virtual machines yet.</p>
                            <p className={'mt-1 text-xs text-neutral-600'}>
                                Choose an OS and plan above, then deploy your first VPS.
                            </p>
                        </div>
                    ) : (
                        <div className={'grid gap-4 xl:grid-cols-2'}>
                            {data.instances.map((instance) => {
                                const endpoint =
                                    instance.os === 'windows'
                                        ? instance.rdp_port
                                            ? `${instance.node_host || nodeHost}:${instance.rdp_port}`
                                            : 'RDP starting…'
                                        : instance.ssh_port
                                        ? `ssh ${instance.ssh_username || 'venom'}@${instance.node_host || nodeHost} -p ${instance.ssh_port}`
                                        : 'SSH starting…';
                                const working = actionBusy?.startsWith(instance.uuid);
                                const locked = instance.state === 'provisioning' || instance.state === 'destroying';

                                return (
                                    <article
                                        key={instance.uuid}
                                        className={`${panelClass} cursor-pointer p-5 transition-colors hover:border-venom-500/40`}
                                        onClick={() => history.push(`/vps/${instance.uuid}`)}
                                        title={'Open VPS management'}
                                    >
                                        <div className={'flex flex-wrap items-start justify-between gap-3'}>
                                            <div className={'min-w-0'}>
                                                <div className={'flex items-center gap-2.5'}>
                                                    <span
                                                        className={`h-1.5 w-1.5 ${
                                                            instance.state === 'running'
                                                                ? 'bg-venom-500 shadow-[0_0_8px_rgba(140,230,0,0.9)]'
                                                                : 'bg-neutral-600'
                                                        }`}
                                                    />
                                                    <h3
                                                        className={
                                                            'truncate font-header text-base font-semibold text-neutral-100'
                                                        }
                                                    >
                                                        {instance.name}
                                                    </h3>
                                                </div>
                                                <p
                                                    className={
                                                        'mt-1 text-[10px] uppercase tracking-[0.16em] text-neutral-600'
                                                    }
                                                >
                                                    {instance.os} · {instance.accel || 'auto'} · created{' '}
                                                    {dateLabel(instance.created_at)}
                                                    {instance.owner ? ` · ${instance.owner}` : ''}
                                                </p>
                                            </div>
                                            <span
                                                className={`border px-2 py-0.5 text-[9px] font-semibold uppercase tracking-[0.16em] ${stateColor(
                                                    instance.state
                                                )}`}
                                            >
                                                {instance.state}
                                            </span>
                                        </div>

                                        <div
                                            className={
                                                'mt-4 grid grid-cols-3 gap-2 border-y border-white/[0.06] py-3 text-[10px] uppercase tracking-[0.12em] text-neutral-500'
                                            }
                                        >
                                            <span className={'flex items-center gap-1.5'}>
                                                <FontAwesomeIcon icon={faMemory} className={'text-neutral-700'} />
                                                {instance.memory_mb
                                                    ? `${Math.round((instance.memory_mb / 1024) * 10) / 10} GB`
                                                    : '—'}
                                            </span>
                                            <span className={'flex items-center gap-1.5'}>
                                                <FontAwesomeIcon icon={faMicrochip} className={'text-neutral-700'} />
                                                {instance.vcpu ?? '—'} vCPU
                                            </span>
                                            <span className={'flex items-center gap-1.5'}>
                                                <FontAwesomeIcon icon={faHdd} className={'text-neutral-700'} />
                                                {instance.disk_gb ?? '—'} GB
                                            </span>
                                        </div>

                                        {(instance.uptime_seconds || instance.memory_rss_mb) &&
                                            instance.state === 'running' && (
                                                <p
                                                    className={
                                                        'mt-2 text-[10px] uppercase tracking-[0.14em] text-neutral-600'
                                                    }
                                                >
                                                    Up {uptimeLabel(instance.uptime_seconds) || '—'}
                                                    {instance.memory_rss_mb
                                                        ? ` · ${instance.memory_rss_mb} MB host RSS`
                                                        : ''}
                                                </p>
                                            )}

                                        {instance.state === 'provisioning' && instance.queue_position ? (
                                            <p
                                                className={
                                                    'mt-2 border-l-2 border-venom-500/60 bg-venom-500/[0.06] px-3 py-2 text-[10px] uppercase tracking-[0.14em] text-venom-300'
                                                }
                                            >
                                                Provisioning queue · position {instance.queue_position} of{' '}
                                                {instance.queue_total || instance.queue_position}
                                            </p>
                                        ) : null}

                                        <div className={'mt-3 flex items-center gap-2 text-[11px] text-neutral-400'}>
                                            <FontAwesomeIcon icon={faNetworkWired} className={'text-neutral-600'} />
                                            <code
                                                className={
                                                    'min-w-0 flex-1 truncate font-mono text-[10px] text-venom-200'
                                                }
                                            >
                                                {endpoint}
                                            </code>
                                            <button
                                                type={'button'}
                                                title={'Copy endpoint'}
                                                className={
                                                    'shrink-0 border border-white/10 px-1.5 py-1 text-neutral-500 transition-colors hover:border-venom-500/40 hover:text-venom-300'
                                                }
                                                onClick={(event) => {
                                                    event.stopPropagation();
                                                    copyText(endpoint);
                                                }}
                                            >
                                                <FontAwesomeIcon icon={faCopy} className={'text-[10px]'} />
                                            </button>
                                        </div>

                                        {instance.error && (
                                            <p
                                                className={
                                                    'mt-3 border-l-2 border-red-500/60 bg-red-500/[0.06] px-3 py-2 text-[11px] text-red-300'
                                                }
                                            >
                                                {instance.error}
                                            </p>
                                        )}

                                        <div
                                            className={'mt-4 flex flex-wrap gap-2'}
                                            onClick={(event) => event.stopPropagation()}
                                        >
                                            <Button
                                                size={'xsmall'}
                                                color={'grey'}
                                                disabled={!!working}
                                                onClick={() => history.push(`/vps/${instance.uuid}`)}
                                            >
                                                <FontAwesomeIcon icon={faServer} className={'mr-1.5'} /> Manage
                                            </Button>
                                            {instance.state !== 'running' && instance.state !== 'provisioning' && (
                                                <Button
                                                    size={'xsmall'}
                                                    color={'green'}
                                                    disabled={!!working || locked}
                                                    onClick={() => runAction(instance, 'start')}
                                                >
                                                    <FontAwesomeIcon icon={faPlay} className={'mr-1.5'} /> Start
                                                </Button>
                                            )}
                                            {instance.state === 'running' && (
                                                <Button
                                                    size={'xsmall'}
                                                    color={'grey'}
                                                    disabled={!!working || locked}
                                                    onClick={() => runAction(instance, 'stop')}
                                                >
                                                    <FontAwesomeIcon icon={faStop} className={'mr-1.5'} /> Stop
                                                </Button>
                                            )}
                                            {instance.state === 'running' && (
                                                <Button
                                                    size={'xsmall'}
                                                    color={'grey'}
                                                    disabled={!!working || locked}
                                                    onClick={() => runAction(instance, 'reboot')}
                                                >
                                                    <FontAwesomeIcon icon={faPowerOff} className={'mr-1.5'} /> Reboot
                                                </Button>
                                            )}
                                            <Button
                                                size={'xsmall'}
                                                color={'grey'}
                                                disabled={!!working}
                                                onClick={() => setConsoleUuid(instance.uuid)}
                                            >
                                                <FontAwesomeIcon icon={faTerminal} className={'mr-1.5'} /> Console
                                            </Button>
                                            <Button
                                                size={'xsmall'}
                                                color={'grey'}
                                                disabled={!!working || locked}
                                                onClick={() => renameInstance(instance)}
                                            >
                                                <FontAwesomeIcon icon={faPen} className={'mr-1.5'} /> Rename
                                            </Button>
                                            <Button
                                                size={'xsmall'}
                                                color={'grey'}
                                                disabled={!!working || locked}
                                                onClick={() => runAction(instance, 'reinstall')}
                                            >
                                                <FontAwesomeIcon icon={faSyncAlt} className={'mr-1.5'} /> Reinstall
                                            </Button>
                                            <Button
                                                size={'xsmall'}
                                                isSecondary
                                                color={'red'}
                                                disabled={!!working}
                                                onClick={() => runAction(instance, 'destroy')}
                                            >
                                                <FontAwesomeIcon icon={faTrashAlt} className={'mr-1.5'} /> Destroy
                                            </Button>
                                        </div>
                                    </article>
                                );
                            })}
                        </div>
                    )}
                </section>
            )}

            {consoleInstance && <ConsoleModal instance={consoleInstance} onClose={() => setConsoleUuid(null)} />}

            {credentials && <CredentialsModal credentials={credentials} onClose={() => setCredentials(null)} />}
        </PageContentBlock>
    );
};
