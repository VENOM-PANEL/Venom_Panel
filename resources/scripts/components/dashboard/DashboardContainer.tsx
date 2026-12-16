import React, { useEffect, useState } from 'react';
import { Server } from '@/api/server/getServer';
import getServers from '@/api/getServers';
import ServerRow from '@/components/dashboard/ServerRow';
import Spinner from '@/components/elements/Spinner';
import PageContentBlock from '@/components/elements/PageContentBlock';
import EmptyState from '@/components/elements/EmptyState';
import useFlash from '@/plugins/useFlash';
import { useStoreState } from 'easy-peasy';
import { usePersistedState } from '@/plugins/usePersistedState';
import Switch from '@/components/elements/Switch';
import useSWR from 'swr';
import { PaginatedResult } from '@/api/http';
import Pagination from '@/components/elements/Pagination';
import { useLocation } from 'react-router-dom';
import { Link } from 'react-router-dom';
import { faServer } from '@fortawesome/free-solid-svg-icons';
import { getVpsCatalogue, VpsCatalogue } from '@/api/vps';

export default () => {
    const { search } = useLocation();
    const defaultPage = Number(new URLSearchParams(search).get('page') || '1');

    const [page, setPage] = useState(!isNaN(defaultPage) && defaultPage > 0 ? defaultPage : 1);
    const { clearFlashes, clearAndAddHttpError } = useFlash();
    const uuid = useStoreState((state) => state.user.data!.uuid);
    const username = useStoreState((state) => state.user.data!.username);
    const rootAdmin = useStoreState((state) => state.user.data!.rootAdmin);
    const [showOnlyAdmin, setShowOnlyAdmin] = usePersistedState(`${uuid}:show_all_servers`, false);

    const { data: servers, error } = useSWR<PaginatedResult<Server>>(
        ['/api/client/servers', showOnlyAdmin && rootAdmin, page],
        () => getServers({ page, type: showOnlyAdmin && rootAdmin ? 'admin' : undefined })
    );
    const vpsScope = rootAdmin && !showOnlyAdmin ? 'own' : 'all';
    const { data: vpsData } = useSWR<VpsCatalogue>(
        ['/api/client/vps', vpsScope],
        () => getVpsCatalogue(vpsScope === 'own' ? 'own' : undefined),
        {
            refreshInterval: 15000,
        }
    );

    useEffect(() => {
        setPage(1);
    }, [showOnlyAdmin]);

    useEffect(() => {
        if (!servers) return;
        if (servers.pagination.currentPage > 1 && !servers.items.length) {
            setPage(1);
        }
    }, [servers?.pagination.currentPage]);

    useEffect(() => {
        // Don't use react-router to handle changing this part of the URL, otherwise it
        // triggers a needless re-render. We just want to track this in the URL incase the
        // user refreshes the page.
        window.history.replaceState(null, document.title, `/${page <= 1 ? '' : `?page=${page}`}`);
    }, [page]);

    useEffect(() => {
        if (error) clearAndAddHttpError({ key: 'dashboard', error });
        if (!error) clearFlashes('dashboard');
    }, [error]);

    const total = servers?.pagination.total ?? 0;

    return (
        <PageContentBlock title={'Dashboard'} showFlashKey={'dashboard'}>
            <section className={'venom-panel venom-clip relative mb-6 overflow-hidden px-8 pb-7 pt-6 sm:px-9 sm:pb-8'}>
                <div
                    className={
                        'pointer-events-none absolute -right-2 -top-8 select-none font-header text-[9rem] font-bold leading-none text-white/[0.017] sm:text-[13rem]'
                    }
                >
                    FLEET
                </div>
                <div className={'relative flex flex-wrap items-end justify-between gap-6'}>
                    <div className={'min-w-0'}>
                        <div className={'flex items-center gap-2.5'}>
                            <span className={'h-1.5 w-1.5 bg-venom-500 shadow-[0_0_10px_rgba(140,230,0,0.9)]'} />
                            <p className={'text-[9px] font-bold uppercase tracking-[0.32em] text-neutral-500'}>
                                Venom / control deck
                            </p>
                        </div>
                        <h1
                            className={
                                'mt-3 font-header text-4xl font-semibold leading-[0.95] tracking-tight text-neutral-50 sm:text-5xl'
                            }
                        >
                            YOUR <span className={'text-venom-400'}>FLEET</span>
                        </h1>
                        <p className={'mt-3 max-w-xl text-sm text-neutral-400'}>
                            {total
                                ? `${total} server${
                                      total === 1 ? '' : 's'
                                  } under management. Select a unit to enter its control room.`
                                : 'Manage your game servers from one place.'}
                        </p>
                    </div>
                    <div className={'flex flex-col items-end gap-3'}>
                        <div className={'flex items-stretch gap-2'}>
                            <div className={'border border-white/[0.07] bg-black/30 px-4 py-2.5'}>
                                <p className={'text-[8px] font-bold uppercase tracking-[0.22em] text-neutral-600'}>
                                    Units
                                </p>
                                <p className={'venom-number mt-1 text-2xl font-semibold leading-none text-neutral-100'}>
                                    {servers ? String(total).padStart(2, '0') : '--'}
                                </p>
                            </div>
                            <div className={'border border-white/[0.07] bg-black/30 px-4 py-2.5'}>
                                <p className={'text-[8px] font-bold uppercase tracking-[0.22em] text-neutral-600'}>
                                    Operator
                                </p>
                                <p
                                    className={
                                        'mt-1 max-w-[9rem] truncate font-mono text-[13px] leading-none text-venom-300'
                                    }
                                >
                                    {username}
                                </p>
                            </div>
                        </div>
                        {rootAdmin && (
                            <label
                                className={
                                    'flex items-center gap-3 border border-white/[0.07] bg-black/30 px-3 py-2 text-[9px] font-semibold uppercase tracking-[0.14em] text-neutral-500'
                                }
                            >
                                <span>{showOnlyAdmin ? "All operators' units" : 'My units only'}</span>
                                <Switch
                                    name={'show_all_servers'}
                                    defaultChecked={showOnlyAdmin}
                                    onChange={() => setShowOnlyAdmin((s) => !s)}
                                />
                            </label>
                        )}
                    </div>
                </div>
            </section>

            {vpsData && vpsData.instances.length > 0 && (
                <section className={'mb-6'}>
                    <div className={'mb-3 flex items-center gap-3'}>
                        <span className={'text-[9px] font-bold uppercase tracking-[0.3em] text-neutral-500'}>
                            Virtual machines
                        </span>
                        <span className={'venom-rule flex-1'} />
                        <Link
                            to={'/vps'}
                            className={
                                'text-[9px] uppercase tracking-[0.18em] text-neutral-500 transition-colors hover:text-venom-300'
                            }
                        >
                            Manage VPS
                        </Link>
                    </div>
                    <div className={'grid gap-3 sm:grid-cols-2 xl:grid-cols-3'}>
                        {vpsData.instances.slice(0, 6).map((instance) => (
                            <Link
                                key={instance.uuid}
                                to={`/vps/${instance.uuid}`}
                                className={
                                    'venom-panel group flex items-center justify-between gap-3 px-4 py-3 transition-colors hover:border-venom-500/40'
                                }
                            >
                                <div className={'min-w-0'}>
                                    <p className={'truncate text-sm font-medium text-neutral-100'}>{instance.name}</p>
                                    <p
                                        className={
                                            'mt-0.5 truncate text-[9px] uppercase tracking-[0.16em] text-neutral-600'
                                        }
                                    >
                                        {showOnlyAdmin && instance.owner ? `${instance.owner} · ` : ''}
                                        {instance.os} · {instance.memory_mb ?? '—'} MB · {instance.vcpu ?? '—'} vCPU
                                    </p>
                                    {instance.state === 'provisioning' && instance.queue_position ? (
                                        <p className={'mt-1 text-[9px] uppercase tracking-[0.14em] text-venom-300'}>
                                            Queue {instance.queue_position} of{' '}
                                            {instance.queue_total || instance.queue_position}
                                        </p>
                                    ) : null}
                                </div>
                                <span
                                    className={`shrink-0 border px-2 py-0.5 text-[8px] font-semibold uppercase tracking-[0.14em] ${
                                        instance.state === 'running'
                                            ? 'border-venom-500/40 bg-venom-500/10 text-venom-300'
                                            : 'border-white/15 text-neutral-500'
                                    }`}
                                >
                                    {instance.state}
                                </span>
                            </Link>
                        ))}
                    </div>
                </section>
            )}

            <div className={'mb-3 flex items-center gap-3'}>
                <span className={'text-[9px] font-bold uppercase tracking-[0.3em] text-neutral-500'}>Active units</span>
                <span className={'venom-rule flex-1'} />
                <span className={'font-mono text-[9px] text-neutral-700'}>
                    P{servers?.pagination.currentPage ?? 1}/{servers?.pagination.totalPages ?? 1}
                </span>
            </div>

            {!servers ? (
                <Spinner centered size={'large'} />
            ) : (
                <Pagination data={servers} onPageSelect={setPage}>
                    {({ items }) =>
                        items.length > 0 ? (
                            <div className={'flex flex-col gap-2.5'}>
                                {items.map((server, index) => (
                                    <ServerRow key={server.uuid} server={server} index={index} />
                                ))}
                            </div>
                        ) : (
                            <EmptyState
                                icon={faServer}
                                title={showOnlyAdmin ? 'No other servers' : 'No servers yet'}
                                description={
                                    showOnlyAdmin
                                        ? 'There are no other servers for you to display on this panel.'
                                        : 'Servers assigned to your account will appear here. Ask an administrator to create one for you.'
                                }
                            />
                        )
                    }
                </Pagination>
            )}
        </PageContentBlock>
    );
};
