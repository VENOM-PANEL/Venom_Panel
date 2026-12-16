import React, { useEffect, useRef, useState } from 'react';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import {
    faCircleNotch,
    faCopy,
    faExternalLinkAlt,
    faPlay,
    faStop,
    faTerminal,
} from '@fortawesome/free-solid-svg-icons';
import ServerContentBlock from '@/components/elements/ServerContentBlock';
import Spinner from '@/components/elements/Spinner';
import Button from '@/components/elements/Button';
import Can from '@/components/elements/Can';
import CopyOnClick from '@/components/elements/CopyOnClick';
import { ServerContext } from '@/state/server';
import { useFlashKey } from '@/plugins/useFlash';
import {
    ExecResult,
    getVpsCommand,
    getVpsStatus,
    runVpsCommand,
    TunnelProvider,
    TunnelStatus,
    tunnelAction,
    VpsStatus,
} from '@/api/server/vps';

const tone = (status: string) => {
    if (status === 'running') return 'border-venom-500/40 bg-venom-500/10 text-venom-300';
    if (status === 'starting') return 'border-amber-500/40 bg-amber-500/10 text-amber-300';
    if (status === 'failed') return 'border-red-500/40 bg-red-500/10 text-red-300';

    return 'border-white/10 bg-white/[0.03] text-neutral-500';
};

const ProviderCard = ({
    id,
    title,
    description,
    status,
    busy,
    onAction,
}: {
    id: TunnelProvider;
    title: string;
    description: string;
    status: TunnelStatus;
    busy: string | null;
    onAction: (provider: TunnelProvider, action: 'start' | 'stop') => void;
}) => (
    <div className={'border border-white/[0.07] bg-[#08110c] p-5'}>
        <div className={'flex items-start justify-between gap-3'}>
            <div>
                <p className={'font-header text-lg text-neutral-100'}>{title}</p>
                <p className={'mt-1 max-w-md text-xs leading-relaxed text-neutral-500'}>{description}</p>
            </div>
            <span
                className={`border px-2 py-0.5 text-[9px] font-bold uppercase tracking-[0.16em] ${tone(status.status)}`}
            >
                {status.status}
            </span>
        </div>

        <div className={'mt-4 border border-white/[0.06] bg-black/25 p-3'}>
            <p className={'text-[8px] font-bold uppercase tracking-[0.22em] text-neutral-700'}>Public link</p>
            {status.url || status.ssh ? (
                <div className={'mt-1 space-y-1'}>
                    {status.url && (
                        <CopyOnClick text={status.url}>
                            <p className={'break-all font-mono text-xs text-venom-300'}>{status.url}</p>
                        </CopyOnClick>
                    )}
                    {status.ssh && (
                        <CopyOnClick text={status.ssh}>
                            <p className={'break-all font-mono text-[10px] text-neutral-400'}>{status.ssh}</p>
                        </CopyOnClick>
                    )}
                </div>
            ) : (
                <p className={'mt-1 font-mono text-[11px] text-neutral-600'}>
                    {status.message || 'Start a tunnel to receive a link.'}
                </p>
            )}
        </div>

        <div className={'mt-4 flex flex-wrap gap-2'}>
            <Can action={'vps.tunnel'}>
                <Button
                    color={'primary'}
                    size={'small'}
                    disabled={busy !== null || status.status === 'running' || status.status === 'starting'}
                    onClick={() => onAction(id, 'start')}
                >
                    {busy === id ? (
                        <FontAwesomeIcon icon={faCircleNotch} spin />
                    ) : (
                        <FontAwesomeIcon icon={faPlay} className={'mr-2 text-[9px]'} />
                    )}
                    Start {title}
                </Button>
                <Button
                    color={'red'}
                    isSecondary
                    size={'small'}
                    disabled={busy !== null || status.status === 'stopped'}
                    onClick={() => onAction(id, 'stop')}
                >
                    <FontAwesomeIcon icon={faStop} className={'mr-2 text-[9px]'} />
                    Stop
                </Button>
            </Can>
            {status.url && (
                <a
                    href={status.url}
                    target={'_blank'}
                    rel={'noreferrer'}
                    className={
                        'inline-flex items-center gap-2 border border-white/10 bg-white/[0.03] px-3 py-2 text-[10px] font-semibold uppercase tracking-[0.14em] text-neutral-300 no-underline hover:border-venom-500/30 hover:text-venom-200'
                    }
                >
                    <FontAwesomeIcon icon={faExternalLinkAlt} className={'text-[9px]'} />
                    Open
                </a>
            )}
        </div>
    </div>
);

export default () => {
    const uuid = ServerContext.useStoreState((state) => state.server.data!.uuid);
    const [status, setStatus] = useState<VpsStatus | null>(null);
    const [busy, setBusy] = useState<string | null>(null);
    const [command, setCommand] = useState('');
    const [exec, setExec] = useState<ExecResult | null>(null);
    const [running, setRunning] = useState(false);
    const poll = useRef<number | null>(null);
    const { clearFlashes, clearAndAddHttpError, addError } = useFlashKey('server:vps');

    const load = (quiet = false) => {
        if (!quiet) clearFlashes();

        return getVpsStatus(uuid)
            .then(setStatus)
            .catch((error) => {
                if (!quiet) clearAndAddHttpError(error);
            });
    };

    useEffect(() => {
        load();
        const timer = window.setInterval(() => load(true), 4000);

        return () => {
            window.clearInterval(timer);
            if (poll.current) window.clearInterval(poll.current);
        };
    }, [uuid]);

    const act = (provider: TunnelProvider, action: 'start' | 'stop') => {
        clearFlashes();
        setBusy(provider);

        tunnelAction(uuid, provider, action)
            .then(setStatus)
            .catch((error) => clearAndAddHttpError(error))
            .finally(() => setBusy(null));
    };

    const run = () => {
        const value = command.trim();
        if (!value || running) return;

        clearFlashes();
        setRunning(true);
        setExec(null);

        if (poll.current) window.clearInterval(poll.current);

        runVpsCommand(uuid, value)
            .then((id) => {
                const check = () => {
                    getVpsCommand(uuid, id)
                        .then((result) => {
                            setExec(result);
                            if (result.done) {
                                setRunning(false);
                                if (poll.current) window.clearInterval(poll.current);
                                poll.current = null;
                            }
                        })
                        .catch((error) => {
                            setRunning(false);
                            if (poll.current) window.clearInterval(poll.current);
                            poll.current = null;
                            addError(error.message || 'Could not read the command result.');
                        });
                };

                check();
                poll.current = window.setInterval(check, 1200);
            })
            .catch((error) => {
                setRunning(false);
                clearAndAddHttpError(error);
            });
    };

    if (!status) {
        return (
            <ServerContentBlock title={'VPS Access'} showFlashKey={'server:vps'}>
                <Spinner size={'large'} centered />
            </ServerContentBlock>
        );
    }

    if (!status.is_vps) {
        return (
            <ServerContentBlock title={'VPS Access'} showFlashKey={'server:vps'}>
                <div className={'border border-amber-500/25 bg-amber-500/[0.05] p-6'}>
                    <p className={'font-header text-lg text-amber-200'}>This server is not a Linux VPS.</p>
                    <p className={'mt-2 max-w-2xl text-sm leading-relaxed text-amber-200/70'}>
                        Tunnels and the web shell are only available on servers running the
                        <span className={'text-amber-100'}> Linux VPS (sshx + tmate)</span> egg. Create a new server
                        with that egg, or reinstall this one from the Startup page.
                    </p>
                </div>
            </ServerContentBlock>
        );
    }

    return (
        <ServerContentBlock
            title={'VPS Access'}
            description={
                'Generate one-click sshx or tmate links from inside the container and run shell commands without opening a port.'
            }
            showFlashKey={'server:vps'}
        >
            <div className={'mb-4 flex flex-wrap items-center gap-3'}>
                <span
                    className={
                        'border border-white/10 bg-white/[0.03] px-2 py-1 text-[9px] font-bold uppercase tracking-[0.16em] text-neutral-400'
                    }
                >
                    container {status.state}
                </span>
                <span className={'text-xs text-neutral-600'}>
                    Links are created by the VPS itself. Keep the server running while you connect.
                </span>
            </div>

            <div className={'grid gap-4 lg:grid-cols-2'}>
                <ProviderCard
                    id={'sshx'}
                    title={'sshx'}
                    description={
                        'A browser terminal with a shareable URL. Best for a quick root-style shell from any device.'
                    }
                    status={status.providers.sshx}
                    busy={busy}
                    onAction={act}
                />
                <ProviderCard
                    id={'tmate'}
                    title={'tmate'}
                    description={
                        'A terminal over SSH or the tmate web client. Useful when you want a real SSH session in your terminal.'
                    }
                    status={status.providers.tmate}
                    busy={busy}
                    onAction={act}
                />
            </div>

            <div className={'mt-4 border border-white/[0.07] bg-[#08110c] p-5'}>
                <div className={'flex flex-wrap items-center justify-between gap-3'}>
                    <div>
                        <p className={'text-[8px] font-bold uppercase tracking-[0.24em] text-neutral-600'}>Web shell</p>
                        <p className={'mt-1 text-xs text-neutral-500'}>
                            Runs inside /home/container. Output is capped at 256 KB and commands time out after 5
                            minutes.
                        </p>
                    </div>
                    <FontAwesomeIcon icon={faTerminal} className={'text-xl text-venom-500/70'} />
                </div>

                <Can action={'vps.exec'}>
                    <div className={'mt-4 flex flex-col gap-2 sm:flex-row'}>
                        <input
                            value={command}
                            onChange={(event) => setCommand(event.currentTarget.value)}
                            onKeyDown={(event) => {
                                if (event.key === 'Enter' && !event.shiftKey) {
                                    event.preventDefault();
                                    run();
                                }
                            }}
                            placeholder={'apt list --installed | head  •  ls -la  •  uname -a'}
                            className={
                                'min-w-0 flex-1 border border-white/10 bg-black/30 px-3 py-2 font-mono text-xs text-neutral-200 outline-none focus:border-venom-500/40'
                            }
                        />
                        <Button color={'primary'} size={'small'} disabled={running || !command.trim()} onClick={run}>
                            {running ? <FontAwesomeIcon icon={faCircleNotch} spin className={'mr-2'} /> : null}
                            Run command
                        </Button>
                    </div>

                    {exec && (
                        <div className={'mt-4'}>
                            <div className={'flex items-center justify-between'}>
                                <span className={'text-[8px] font-bold uppercase tracking-[0.2em] text-neutral-600'}>
                                    {exec.done ? `exit ${exec.code ?? '?'}` : 'running…'}
                                </span>
                                {exec.output && (
                                    <CopyOnClick text={exec.output} showInNotification={false}>
                                        <span className={'text-[10px] text-neutral-600 hover:text-venom-300'}>
                                            <FontAwesomeIcon icon={faCopy} className={'mr-1'} /> copy output
                                        </span>
                                    </CopyOnClick>
                                )}
                            </div>
                            <pre
                                className={
                                    'mt-2 max-h-80 overflow-auto border border-white/[0.06] bg-black/40 p-3 font-mono text-[11px] leading-relaxed text-neutral-300'
                                }
                            >
                                {exec.output || '(no output)'}
                                {exec.error ? `\n${exec.error}` : ''}
                            </pre>
                        </div>
                    )}
                </Can>
            </div>

            <div className={'mt-4 grid gap-4 lg:grid-cols-2'}>
                {(['sshx', 'tmate'] as TunnelProvider[]).map((provider) => (
                    <div key={provider} className={'border border-white/[0.07] bg-[#08110c] p-4'}>
                        <p className={'text-[8px] font-bold uppercase tracking-[0.22em] text-neutral-600'}>
                            {provider} log
                        </p>
                        <pre
                            className={
                                'mt-2 max-h-48 overflow-auto border border-white/[0.06] bg-black/30 p-3 font-mono text-[10px] leading-relaxed text-neutral-500'
                            }
                        >
                            {status.logs[provider] || 'No log output yet.'}
                        </pre>
                    </div>
                ))}
            </div>
        </ServerContentBlock>
    );
};
