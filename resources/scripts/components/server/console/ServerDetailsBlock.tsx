import React, { useEffect, useMemo, useState } from 'react';
import { ServerContext } from '@/state/server';
import { SocketEvent, SocketRequest } from '@/components/server/events';
import UptimeDuration from '@/components/server/UptimeDuration';
import useWebsocketEvent from '@/plugins/useWebsocketEvent';
import classNames from 'classnames';
import { capitalize } from '@/lib/strings';
import { bytesToString, ip, mbToBytes } from '@/lib/formatters';
import CopyOnClick from '@/components/elements/CopyOnClick';

type Stats = Record<'memory' | 'cpu' | 'disk' | 'uptime' | 'rx' | 'tx', number>;

const barColor = (ratio: number) => {
    if (ratio >= 0.9) return 'bg-red-500';
    if (ratio >= 0.75) return 'bg-amber-400';
    return 'bg-venom-500';
};

const Meter = ({
    label,
    value,
    max,
    display,
    limitText,
}: {
    label: string;
    value: number;
    max: number;
    display: string;
    limitText: string;
}) => {
    const ratio = max > 0 ? Math.min(1, value / max) : 0;
    const percent = Math.round(ratio * 100);

    return (
        <div>
            <div className={'flex items-baseline justify-between gap-3'}>
                <span className={'text-[9px] font-bold uppercase tracking-[0.2em] text-neutral-500'}>{label}</span>
                <span className={'font-mono text-[10px] text-neutral-300'}>
                    {display}
                    <span className={'text-neutral-700'}> / {limitText}</span>
                </span>
            </div>
            <div className={'relative mt-1.5 h-1.5 overflow-hidden bg-white/[0.05]'}>
                <div
                    className={classNames('h-full transition-all duration-500', barColor(ratio))}
                    style={{ width: `${Math.max(ratio * 100, 1)}%` }}
                />
                <span
                    className={'pointer-events-none absolute inset-0'}
                    style={{
                        backgroundImage: 'repeating-linear-gradient(90deg, transparent 0 7px, rgba(4,7,6,0.9) 7px 9px)',
                    }}
                />
            </div>
            <div className={'mt-0.5 text-right font-mono text-[8px] text-neutral-700'}>{percent}%</div>
        </div>
    );
};

const ServerDetailsBlock = ({ className }: { className?: string }) => {
    const [stats, setStats] = useState<Stats>({ memory: 0, cpu: 0, disk: 0, uptime: 0, tx: 0, rx: 0 });

    const status = ServerContext.useStoreState((state) => state.status.value);
    const connected = ServerContext.useStoreState((state) => state.socket.connected);
    const instance = ServerContext.useStoreState((state) => state.socket.instance);
    const limits = ServerContext.useStoreState((state) => state.server.data!.limits);

    const limitText = useMemo(
        () => ({
            cpu: limits?.cpu ? `${limits.cpu}%` : '∞',
            memory: limits?.memory ? bytesToString(mbToBytes(limits.memory)) : '∞',
            disk: limits?.disk ? bytesToString(mbToBytes(limits.disk)) : '∞',
        }),
        [limits]
    );

    const allocation = ServerContext.useStoreState((state) => {
        const match = state.server.data!.allocations.find((allocation) => allocation.isDefault);

        return !match ? 'n/a' : `${match.alias || ip(match.ip)}:${match.port}`;
    });

    useEffect(() => {
        if (!connected || !instance) {
            return;
        }

        instance.send(SocketRequest.SEND_STATS);
    }, [instance, connected]);

    useWebsocketEvent(SocketEvent.STATS, (data) => {
        let stats: any = {};
        try {
            stats = JSON.parse(data);
        } catch (e) {
            return;
        }

        setStats({
            memory: stats.memory_bytes,
            cpu: stats.cpu_absolute,
            disk: stats.disk_bytes,
            tx: stats.network.tx_bytes,
            rx: stats.network.rx_bytes,
            uptime: stats.uptime || 0,
        });
    });

    const offline = status === 'offline' || !status;

    return (
        <div className={classNames('venom-panel venom-clip overflow-hidden', className)}>
            <div className={'flex items-center justify-between border-b border-white/[0.06] bg-black/20 px-4 py-2.5'}>
                <div className={'flex items-center gap-2'}>
                    <span className={'h-1 w-1 bg-venom-500'} />
                    <h3 className={'text-[9px] font-bold uppercase tracking-[0.24em] text-neutral-400'}>Telemetry</h3>
                </div>
                <span
                    className={classNames(
                        'flex items-center gap-1.5 text-[8px] font-bold uppercase tracking-[0.18em]',
                        status === 'running'
                            ? 'text-venom-300'
                            : status === 'starting' || status === 'stopping'
                            ? 'text-amber-300'
                            : 'text-red-300'
                    )}
                >
                    <span
                        className={classNames(
                            'h-1 w-1 rounded-full',
                            status === 'running'
                                ? 'animate-pulse bg-venom-500'
                                : status === 'starting' || status === 'stopping'
                                ? 'bg-amber-400'
                                : 'bg-red-500'
                        )}
                    />
                    {status || 'offline'}
                </span>
            </div>
            <div className={'space-y-4 p-4'}>
                <div className={'flex items-center justify-between gap-3'}>
                    <span className={'text-[9px] font-bold uppercase tracking-[0.18em] text-neutral-600'}>
                        Endpoint
                    </span>
                    <CopyOnClick text={allocation}>
                        <span
                            className={
                                'cursor-pointer truncate font-mono text-[11px] text-neutral-300 transition-colors hover:text-venom-300'
                            }
                        >
                            {allocation}
                        </span>
                    </CopyOnClick>
                </div>
                <div className={'flex items-center justify-between gap-3'}>
                    <span className={'text-[9px] font-bold uppercase tracking-[0.18em] text-neutral-600'}>Uptime</span>
                    <span className={'font-mono text-[11px] text-neutral-300'}>
                        {offline ? (
                            <span className={'text-neutral-700'}>—</span>
                        ) : stats.uptime > 0 ? (
                            <UptimeDuration uptime={stats.uptime / 1000} />
                        ) : (
                            capitalize(status)
                        )}
                    </span>
                </div>

                <div className={'venom-rule'} />

                <Meter
                    label={'CPU'}
                    value={stats.cpu}
                    max={limits.cpu}
                    display={offline ? '—' : `${stats.cpu.toFixed(2)}%`}
                    limitText={limitText.cpu}
                />
                <Meter
                    label={'Memory'}
                    value={stats.memory}
                    max={mbToBytes(limits.memory)}
                    display={offline ? '—' : bytesToString(stats.memory)}
                    limitText={limitText.memory}
                />
                <Meter
                    label={'Disk'}
                    value={stats.disk}
                    max={mbToBytes(limits.disk)}
                    display={offline ? '—' : bytesToString(stats.disk)}
                    limitText={limitText.disk}
                />

                <div className={'grid grid-cols-2 gap-3 border-t border-white/[0.06] pt-3'}>
                    <div>
                        <p className={'text-[8px] font-bold uppercase tracking-[0.2em] text-neutral-700'}>Inbound</p>
                        <p className={'mt-1 font-mono text-[11px] text-neutral-300'}>
                            {offline ? '—' : bytesToString(stats.rx)}
                        </p>
                    </div>
                    <div>
                        <p className={'text-[8px] font-bold uppercase tracking-[0.2em] text-neutral-700'}>Outbound</p>
                        <p className={'mt-1 font-mono text-[11px] text-neutral-300'}>
                            {offline ? '—' : bytesToString(stats.tx)}
                        </p>
                    </div>
                </div>
            </div>
        </div>
    );
};

export default ServerDetailsBlock;
