import React, { useEffect, useRef, useState } from 'react';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import { faArrowRight, faEthernet, faHdd, faMemory, faMicrochip, faServer } from '@fortawesome/free-solid-svg-icons';
import { Link } from 'react-router-dom';
import { Server } from '@/api/server/getServer';
import getServerResourceUsage, { ServerPowerState, ServerStats } from '@/api/server/getServerResourceUsage';
import { bytesToString, ip, mbToBytes } from '@/lib/formatters';
import classNames from 'classnames';

type Timer = ReturnType<typeof setInterval>;

const statusTone = (state: string) => {
    if (state === 'running') return 'border-venom-500/40 bg-venom-500/10 text-venom-300';
    if (state === 'offline' || state === 'suspended') return 'border-red-500/30 bg-red-500/10 text-red-300';
    return 'border-amber-400/30 bg-amber-400/10 text-amber-300';
};

const railTone = (state: string) => {
    if (state === 'running') return 'bg-venom-500 shadow-[0_0_18px_rgba(140,230,0,0.7)]';
    if (state === 'offline' || state === 'suspended') return 'bg-red-500/70';
    return 'bg-amber-400/80';
};

const dotTone = (state: string) => {
    if (state === 'running') return 'bg-venom-500 shadow-[0_0_8px_rgba(140,230,0,0.9)] animate-pulse';
    if (state === 'offline' || state === 'suspended') return 'bg-red-500';
    return 'bg-amber-400';
};

const Usage = ({
    icon,
    label,
    value,
    max,
    display,
}: {
    icon: typeof faMicrochip;
    label: string;
    value: number;
    max: number;
    display: string;
}) => {
    const ratio = max > 0 ? Math.min(1, value / max) : 0;
    const alarm = ratio >= 0.9;

    return (
        <div>
            <div className={'flex items-center justify-between gap-2 text-[8px] uppercase tracking-[0.18em]'}>
                <span className={'flex items-center gap-1 text-neutral-600'}>
                    <FontAwesomeIcon icon={icon} className={alarm ? 'text-red-400' : 'text-neutral-600'} />
                    {label}
                </span>
                <span
                    className={classNames(
                        'font-mono text-[9px] normal-case tracking-normal',
                        alarm ? 'text-red-300' : 'text-neutral-400'
                    )}
                >
                    {display}
                </span>
            </div>
            <div className={'mt-1.5 h-[3px] overflow-hidden bg-white/[0.06]'}>
                <div
                    className={classNames('h-full transition-all duration-500', alarm ? 'bg-red-500' : 'bg-venom-500')}
                    style={{ width: `${Math.max(ratio * 100, display === '—' ? 0 : 2)}%` }}
                />
            </div>
        </div>
    );
};

export default ({ server, index = 0, className }: { server: Server; index?: number; className?: string }) => {
    const interval = useRef<Timer>(null) as React.MutableRefObject<Timer>;
    const [isSuspended, setIsSuspended] = useState(server.status === 'suspended');
    const [stats, setStats] = useState<ServerStats | null>(null);

    const getStats = () =>
        getServerResourceUsage(server.uuid)
            .then((data) => setStats(data))
            .catch((error) => console.error(error));

    useEffect(() => {
        setIsSuspended(stats?.isSuspended || server.status === 'suspended');
    }, [stats?.isSuspended, server.status]);

    useEffect(() => {
        if (isSuspended || server.isNodeUnderMaintenance) return;

        getStats();

        // Keep the dashboard power state near real-time. The panel no longer
        // caches the resources response, so each poll reflects Wings directly.
        // The interval is started immediately (not after the first success) so a
        // single failed request cannot stop live stats forever.
        interval.current = setInterval(() => getStats(), 10000);

        const refreshWhenVisible = () => {
            if (document.visibilityState === 'visible') {
                getStats();
            }
        };
        document.addEventListener('visibilitychange', refreshWhenVisible);

        return () => {
            interval.current && clearInterval(interval.current);
            document.removeEventListener('visibilitychange', refreshWhenVisible);
        };
    }, [isSuspended, server.isNodeUnderMaintenance, server.uuid]);

    const diskLimit = server.limits.disk !== 0 ? bytesToString(mbToBytes(server.limits.disk)) : 'Unlimited';
    const memoryLimit = server.limits.memory !== 0 ? bytesToString(mbToBytes(server.limits.memory)) : 'Unlimited';
    const cpuLimit = server.limits.cpu !== 0 ? server.limits.cpu + ' %' : 'Unlimited';

    const state = isSuspended
        ? 'suspended'
        : server.isNodeUnderMaintenance
        ? 'maintenance'
        : server.isTransferring
        ? 'transferring'
        : server.status === 'installing'
        ? 'installing'
        : server.status === 'restoring_backup'
        ? 'restoring'
        : (stats?.status as ServerPowerState) || server.status || 'offline';

    const address = server.allocations
        .filter((alloc) => alloc.isDefault)
        .map((allocation) => `${allocation.alias || ip(allocation.ip)}:${allocation.port}`)
        .join(', ');

    const backgroundStyle = server.background
        ? {
              backgroundImage: `linear-gradient(90deg, rgba(3, 8, 5, 0.92) 0%, rgba(3, 8, 5, 0.62) 55%, rgba(3, 8, 5, 0.25) 100%), url("${server.background}")`,
              backgroundSize: 'cover',
              backgroundPosition: 'center',
          }
        : undefined;

    return (
        <Link
            to={`/server/${server.id}`}
            className={classNames(
                'group relative block overflow-hidden border border-white/[0.07] bg-[#08110c]/90 text-neutral-200 no-underline transition-all duration-150 hover:border-venom-500/30 hover:bg-[#0b1710]',
                className
            )}
            style={{
                clipPath: 'polygon(0 0, calc(100% - 16px) 0, 100% 16px, 100% 100%, 0 100%)',
                ...(backgroundStyle || {}),
            }}
        >
            {server.background && <div className={'absolute inset-0 bg-black/10'} />}
            <span className={classNames('absolute inset-y-0 left-0 z-10 w-[2px] transition-all', railTone(state))} />
            <div
                className={classNames(
                    'relative z-10 flex flex-col gap-4 p-4 pl-5',
                    server.background ? 'min-h-[148px] justify-between' : 'sm:flex-row sm:items-center'
                )}
            >
                <div className={'flex min-w-0 flex-1 items-center gap-3.5'}>
                    {!server.background && (
                        <div
                            className={
                                'relative flex h-12 w-12 flex-shrink-0 items-center justify-center border border-white/[0.08] bg-black/40 text-neutral-500 transition-colors group-hover:text-venom-300'
                            }
                        >
                            <FontAwesomeIcon icon={faServer} className={'text-lg'} />
                            <span
                                className={classNames('absolute right-1 top-1 h-1 w-1 rounded-full', dotTone(state))}
                            />
                        </div>
                    )}
                    <div className={'min-w-0'}>
                        <div className={'flex flex-wrap items-center gap-2'}>
                            <span className={'font-mono text-[9px] text-neutral-700'}>
                                /{String(index + 1).padStart(2, '0')}
                            </span>
                            <h3
                                className={classNames(
                                    'truncate font-header font-semibold text-neutral-50',
                                    server.background ? 'text-lg drop-shadow-[0_2px_8px_rgba(0,0,0,0.9)]' : 'text-base'
                                )}
                            >
                                {server.name}
                            </h3>
                            <span
                                className={classNames(
                                    'flex-shrink-0 border px-1.5 py-0.5 text-[8px] font-bold uppercase tracking-[0.18em]',
                                    statusTone(state)
                                )}
                            >
                                {state}
                            </span>
                        </div>
                        {!server.background && !!server.description && (
                            <p className={'mt-0.5 line-clamp-1 text-[11px] text-neutral-600'}>{server.description}</p>
                        )}
                        {!server.background && (
                            <p
                                className={
                                    'mt-1 flex items-center gap-1.5 truncate font-mono text-[10px] text-neutral-500'
                                }
                            >
                                <FontAwesomeIcon icon={faEthernet} className={'text-[8px] text-neutral-700'} />
                                {address || 'No allocation'}
                            </p>
                        )}
                    </div>
                </div>
                <div
                    className={classNames(
                        'grid flex-shrink-0 grid-cols-3 gap-4',
                        server.background ? 'w-full border-t border-white/10 pt-3 sm:w-[360px]' : 'sm:w-[340px]'
                    )}
                >
                    <Usage
                        icon={faMicrochip}
                        label={'CPU'}
                        value={stats?.cpuUsagePercent || 0}
                        max={server.limits.cpu}
                        display={stats ? `${stats.cpuUsagePercent.toFixed(1)}%` : '—'}
                    />
                    <Usage
                        icon={faMemory}
                        label={'RAM'}
                        value={stats?.memoryUsageInBytes || 0}
                        max={mbToBytes(server.limits.memory)}
                        display={stats ? bytesToString(stats.memoryUsageInBytes) : '—'}
                    />
                    <Usage
                        icon={faHdd}
                        label={'Disk'}
                        value={stats?.diskUsageInBytes || 0}
                        max={mbToBytes(server.limits.disk)}
                        display={stats ? bytesToString(stats.diskUsageInBytes) : '—'}
                    />
                </div>
            </div>
            {!server.background && (
                <div
                    className={
                        'relative z-10 hidden items-center justify-between border-t border-white/[0.05] px-5 py-2 text-[8px] font-semibold uppercase tracking-[0.16em] text-neutral-700 sm:flex'
                    }
                >
                    <span className={'flex items-center gap-3'}>
                        <span>Node / {server.node}</span>
                        <span className={'text-neutral-800'}>|</span>
                        <span>
                            {cpuLimit} CPU · {memoryLimit} RAM · {diskLimit} disk
                        </span>
                    </span>
                    <span className={'flex items-center gap-2 transition-colors group-hover:text-venom-300'}>
                        Enter console
                        <FontAwesomeIcon icon={faArrowRight} className={'text-[8px]'} />
                    </span>
                </div>
            )}
        </Link>
    );
};
