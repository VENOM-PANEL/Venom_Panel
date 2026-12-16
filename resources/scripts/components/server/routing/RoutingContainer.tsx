import React, { useEffect, useState } from 'react';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import {
    faBroadcastTower,
    faCircleNotch,
    faCopy,
    faNetworkWired,
    faPlay,
    faStop,
} from '@fortawesome/free-solid-svg-icons';
import ServerContentBlock from '@/components/elements/ServerContentBlock';
import Spinner from '@/components/elements/Spinner';
import Button from '@/components/elements/Button';
import Can from '@/components/elements/Can';
import CopyOnClick from '@/components/elements/CopyOnClick';
import { ServerContext } from '@/state/server';
import { useFlashKey } from '@/plugins/useFlash';
import {
    getRouting,
    getRoutingLogs,
    RoutingProviderId,
    RoutingStatus,
    startRouting,
    stopRouting,
} from '@/api/server/routing';

const badge = (status: string) => {
    if (status === 'running') return 'border-venom-500/40 bg-venom-500/10 text-venom-300';
    if (status === 'starting') return 'border-amber-500/40 bg-amber-500/10 text-amber-300';
    if (status === 'installed') return 'border-sky-500/40 bg-sky-500/10 text-sky-300';
    if (status === 'failed') return 'border-red-500/40 bg-red-500/10 text-red-300';
    return 'border-white/10 bg-white/[0.03] text-neutral-500';
};

const RoutingContainer = () => {
    const uuid = ServerContext.useStoreState((state) => state.server.data!.uuid);
    const [status, setStatus] = useState<RoutingStatus | null>(null);
    const [logs, setLogs] = useState('');
    const [busy, setBusy] = useState<string | null>(null);
    const { clearFlashes, clearAndAddHttpError, addError } = useFlashKey('server:routing');

    const load = (quiet = false) => {
        if (!quiet) clearFlashes();

        return getRouting(uuid)
            .then((next) => {
                setStatus(next);
                setLogs(next.logs || '');
            })
            .catch((error) => {
                if (!quiet) clearAndAddHttpError(error);
            });
    };

    useEffect(() => {
        load();

        const timer = window.setInterval(() => load(true), 5000);

        return () => window.clearInterval(timer);
    }, [uuid]);

    const act = (provider: RoutingProviderId, action: 'start' | 'stop') => {
        clearFlashes();
        setBusy(provider);

        const request = action === 'start' ? startRouting(uuid, provider) : stopRouting(uuid);

        request
            .then((next) => {
                setStatus(next);
                setLogs(next.logs || '');
            })
            .catch((error) => clearAndAddHttpError(error))
            .finally(() => setBusy(null));
    };

    const refreshLogs = () => {
        getRoutingLogs(uuid)
            .then(setLogs)
            .catch((error) => addError(error.message || 'Could not load routing logs.'));
    };

    if (!status) {
        return (
            <ServerContentBlock title={'Routing'} showFlashKey={'server:routing'}>
                <Spinner size={'large'} centered />
            </ServerContentBlock>
        );
    }

    const activeProvider = status.provider || 'pinggy';

    return (
        <ServerContentBlock
            title={'Routing'}
            description={
                'Expose this server through a public TCP tunnel or a Minecraft Connect address without opening ports on your VPS firewall.'
            }
            showFlashKey={'server:routing'}
        >
            <div className={'grid gap-4 lg:grid-cols-[1.1fr_0.9fr]'}>
                <div className={'space-y-4'}>
                    <div className={'border border-white/[0.07] bg-[#08110c] p-5'}>
                        <div className={'flex flex-wrap items-center justify-between gap-3'}>
                            <div>
                                <p className={'text-[8px] font-bold uppercase tracking-[0.24em] text-neutral-600'}>
                                    Current route
                                </p>
                                <div className={'mt-1 flex items-center gap-2'}>
                                    <span
                                        className={`border px-2 py-0.5 text-[9px] font-bold uppercase tracking-[0.16em] ${badge(
                                            status.status
                                        )}`}
                                    >
                                        {status.status}
                                    </span>
                                    <span className={'font-mono text-[10px] text-neutral-500'}>
                                        {status.provider || 'not configured'}
                                    </span>
                                </div>
                            </div>
                            <FontAwesomeIcon icon={faBroadcastTower} className={'text-2xl text-venom-500/70'} />
                        </div>

                        <div className={'mt-5 border border-white/[0.06] bg-black/20 p-3'}>
                            <p className={'text-[8px] font-bold uppercase tracking-[0.22em] text-neutral-700'}>
                                Public address
                            </p>
                            {status.address ? (
                                <CopyOnClick text={status.address}>
                                    <p className={'mt-1 cursor-pointer break-all font-mono text-sm text-venom-300'}>
                                        {status.address}
                                    </p>
                                </CopyOnClick>
                            ) : (
                                <p className={'mt-1 font-mono text-xs text-neutral-600'}>
                                    {status.status === 'installed'
                                        ? 'Restart the server to receive a Minekube address.'
                                        : 'Start a route to receive a public address.'}
                                </p>
                            )}
                            <p className={'mt-2 font-mono text-[9px] text-neutral-700'}>
                                target {status.target.host || 'n/a'}:{status.target.port || 'n/a'}
                            </p>
                        </div>

                        <div className={'mt-4 flex flex-wrap gap-2'}>
                            <Can action={'routing.start'}>
                                <Button
                                    color={'primary'}
                                    size={'small'}
                                    disabled={
                                        busy !== null || status.status === 'running' || status.status === 'starting'
                                    }
                                    onClick={() => act(activeProvider, 'start')}
                                >
                                    {busy === activeProvider ? (
                                        <FontAwesomeIcon icon={faCircleNotch} spin />
                                    ) : (
                                        <FontAwesomeIcon icon={faPlay} className={'mr-2 text-[9px]'} />
                                    )}
                                    Start / refresh route
                                </Button>
                            </Can>
                            <Can action={'routing.stop'}>
                                <Button
                                    color={'red'}
                                    isSecondary
                                    size={'small'}
                                    disabled={
                                        busy !== null || status.status === 'stopped' || activeProvider === 'minekube'
                                    }
                                    onClick={() => act(activeProvider, 'stop')}
                                >
                                    <FontAwesomeIcon icon={faStop} className={'mr-2 text-[9px]'} />
                                    Stop route
                                </Button>
                            </Can>
                        </div>
                    </div>

                    <div className={'border border-white/[0.07] bg-[#08110c] p-5'}>
                        <div className={'flex items-center justify-between'}>
                            <div>
                                <p className={'text-[8px] font-bold uppercase tracking-[0.24em] text-neutral-600'}>
                                    Routing log
                                </p>
                                <p className={'mt-1 text-xs text-neutral-500'}>Live output from the tunnel helper.</p>
                            </div>
                            <Button color={'grey'} size={'xsmall'} onClick={refreshLogs}>
                                Refresh
                            </Button>
                        </div>
                        <pre
                            className={
                                'mt-3 max-h-64 overflow-auto border border-white/[0.06] bg-black/30 p-3 font-mono text-[10px] leading-relaxed text-neutral-400'
                            }
                        >
                            {logs || 'No log output yet.'}
                        </pre>
                    </div>
                </div>

                <div className={'space-y-3'}>
                    {status.providers.map((provider) => {
                        const active = status.provider === provider.id;

                        return (
                            <div
                                key={provider.id}
                                className={`border p-4 ${
                                    active
                                        ? 'border-venom-500/40 bg-venom-500/[0.04]'
                                        : 'border-white/[0.07] bg-[#08110c]'
                                }`}
                            >
                                <div className={'flex items-start justify-between gap-3'}>
                                    <div>
                                        <p className={'font-header text-base text-neutral-100'}>{provider.name}</p>
                                        <p className={'mt-1 text-xs leading-relaxed text-neutral-500'}>
                                            {provider.description}
                                        </p>
                                    </div>
                                    <FontAwesomeIcon
                                        icon={provider.id === 'minekube' ? faNetworkWired : faBroadcastTower}
                                        className={active ? 'text-venom-400' : 'text-neutral-700'}
                                    />
                                </div>
                                <div className={'mt-3 flex items-center justify-between'}>
                                    <span
                                        className={`text-[8px] font-bold uppercase tracking-[0.2em] ${
                                            provider.available ? 'text-neutral-500' : 'text-red-400/70'
                                        }`}
                                    >
                                        {provider.available
                                            ? provider.requires_running
                                                ? 'requires running server'
                                                : 'plugin managed'
                                            : 'not available for this egg'}
                                    </span>
                                    {!active && (
                                        <Can action={'routing.start'}>
                                            <Button
                                                color={'grey'}
                                                size={'xsmall'}
                                                disabled={!provider.available || busy !== null}
                                                onClick={() => act(provider.id, 'start')}
                                            >
                                                Use
                                            </Button>
                                        </Can>
                                    )}
                                </div>
                            </div>
                        );
                    })}

                    <div
                        className={
                            'border border-amber-500/20 bg-amber-500/[0.04] p-4 text-xs leading-relaxed text-amber-200/80'
                        }
                    >
                        <FontAwesomeIcon icon={faCopy} className={'mr-2 text-[10px]'} />
                        Public tunnels are terminated by a third-party service. Do not route sensitive services; game
                        server traffic is not encrypted end-to-end.
                    </div>
                </div>
            </div>
        </ServerContentBlock>
    );
};

export default RoutingContainer;
