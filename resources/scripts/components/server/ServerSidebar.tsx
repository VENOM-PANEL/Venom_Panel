import React from 'react';
import { NavLink, Route, useRouteMatch } from 'react-router-dom';
import type { RouteComponentProps } from 'react-router-dom';
import classNames from 'classnames';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import { IconDefinition } from '@fortawesome/fontawesome-svg-core';
import {
    faArchive,
    faBroadcastTower,
    faClock,
    faCog,
    faCube,
    faDatabase,
    faExternalLinkAlt,
    faFolderOpen,
    faHistory,
    faNetworkWired,
    faRobot,
    faRocket,
    faTerminal,
    faUsers,
} from '@fortawesome/free-solid-svg-icons';
import { useStoreState } from 'easy-peasy';
import { ApplicationStore } from '@/state';
import { ServerContext } from '@/state/server';
import Can from '@/components/elements/Can';
import CopyOnClick from '@/components/elements/CopyOnClick';
import routes from '@/routers/routes';
import { ip } from '@/lib/formatters';

const icons: Record<string, IconDefinition> = {
    Console: faTerminal,
    'AI Assistant': faRobot,
    Minecraft: faCube,
    Routing: faBroadcastTower,
    Files: faFolderOpen,
    Databases: faDatabase,
    Schedules: faClock,
    Users: faUsers,
    Backups: faArchive,
    Network: faNetworkWired,
    Startup: faRocket,
    Settings: faCog,
    Activity: faHistory,
};

const groups: { label: string; names: string[] }[] = [
    { label: 'Operate', names: ['Console', 'AI Assistant', 'Minecraft'] },
    { label: 'Assets', names: ['Files', 'Databases', 'Schedules', 'Backups'] },
    { label: 'Access', names: ['Users', 'Network', 'Routing'] },
    { label: 'System', names: ['Startup', 'Settings', 'Activity'] },
];

const useServerLinks = () => {
    const match = useRouteMatch<{ id: string }>();

    return routes.server
        .filter((route) => !!route.name)
        .map((route) => ({
            ...route,
            to: route.path === '/' ? match.url : `${match.url}/${route.path.replace(/^\/+/, '')}`,
        }));
};

const useStatusTone = (status: string | null | undefined) => {
    if (status === 'running')
        return {
            dot: 'bg-venom-500 shadow-[0_0_10px_rgba(140,230,0,0.9)] animate-pulse',
            text: 'text-venom-300',
        };
    if (status === 'starting' || status === 'stopping') return { dot: 'bg-amber-400', text: 'text-amber-300' };
    return { dot: 'bg-red-500', text: 'text-red-300' };
};

const ServerLinks = ({ mobile = false }: { mobile?: boolean }) => {
    const links = useServerLinks();

    const renderLink = (route: typeof links[number], index: number) => {
        const link = (
            <Route key={route.path} path={route.to} exact={route.exact}>
                {({ match }: RouteComponentProps) =>
                    mobile ? (
                        <NavLink
                            to={route.to}
                            exact={route.exact}
                            className={classNames(
                                'flex flex-shrink-0 items-center gap-2 whitespace-nowrap border px-3 py-2 text-[10px] font-semibold uppercase tracking-[0.14em] no-underline transition-colors',
                                match
                                    ? 'border-venom-500/40 bg-venom-500/10 text-venom-300'
                                    : 'border-white/[0.06] text-neutral-500 hover:border-white/20 hover:text-neutral-200'
                            )}
                        >
                            <FontAwesomeIcon icon={icons[route.name!] ?? faTerminal} className={'text-[11px]'} />
                            {route.name}
                        </NavLink>
                    ) : (
                        <NavLink
                            to={route.to}
                            exact={route.exact}
                            className={classNames(
                                'group relative flex items-center gap-2.5 px-2.5 py-2 text-[12px] font-medium no-underline transition-colors duration-150',
                                match
                                    ? 'text-venom-200'
                                    : 'text-neutral-500 hover:bg-white/[0.03] hover:text-neutral-100'
                            )}
                        >
                            {match && (
                                <span className={'absolute left-0 top-1/2 h-4 w-0.5 -translate-y-1/2 bg-venom-500'} />
                            )}
                            <span
                                className={classNames(
                                    'w-4 text-center text-[10px]',
                                    match ? 'text-venom-400' : 'text-neutral-700 group-hover:text-neutral-500'
                                )}
                            >
                                {String(index + 1).padStart(2, '0')}
                            </span>
                            <FontAwesomeIcon
                                icon={icons[route.name!] ?? faTerminal}
                                className={classNames('w-3.5 text-center text-[11px]', match && 'text-venom-400')}
                            />
                            <span className={'flex-1'}>{route.name}</span>
                        </NavLink>
                    )
                }
            </Route>
        );

        return route.permission ? (
            <Can key={route.path} action={route.permission} matchAny>
                {link}
            </Can>
        ) : (
            link
        );
    };

    if (mobile) {
        return <>{links.map(renderLink)}</>;
    }

    return (
        <>
            {groups.map((group, groupIndex) => {
                const items = links.filter((route) => group.names.includes(route.name!));
                if (!items.length) return null;

                return (
                    <div key={group.label} className={classNames(groupIndex > 0 && 'mt-3')}>
                        <p
                            className={
                                'mb-1 flex items-center gap-2 px-2.5 text-[8px] font-bold uppercase tracking-[0.28em] text-neutral-700'
                            }
                        >
                            <span className={'text-venom-600'}>/</span>
                            {group.label}
                        </p>
                        <div className={'flex flex-col'}>
                            {items.map((route) =>
                                renderLink(
                                    route,
                                    links.findIndex((item) => item.path === route.path)
                                )
                            )}
                        </div>
                    </div>
                );
            })}
        </>
    );
};

export const ServerMobileNav = () => (
    <div className={'-mx-4 mb-5 overflow-x-auto px-4 lg:hidden'}>
        <div className={'flex min-w-max items-center gap-1.5'}>
            <ServerLinks mobile />
        </div>
    </div>
);

export default () => {
    const server = ServerContext.useStoreState((state) => state.server.data!);
    const status = ServerContext.useStoreState((state) => state.status.value);
    const rootAdmin = useStoreState((state: ApplicationStore) => state.user.data!.rootAdmin);

    const allocation = server.allocations.find((item) => item.isDefault);
    const address = !allocation ? 'n/a' : `${allocation.alias || ip(allocation.ip)}:${allocation.port}`;
    const tone = useStatusTone(status);

    return (
        <aside className={'sticky top-6 flex flex-col gap-3'}>
            <div
                className={'relative overflow-hidden border border-white/[0.07] bg-[#08110c]'}
                style={{ clipPath: 'polygon(0 0, calc(100% - 18px) 0, 100% 18px, 100% 100%, 0 100%)' }}
            >
                <span
                    className={
                        'absolute inset-x-0 top-0 h-px bg-gradient-to-r from-venom-500 via-venom-500/40 to-transparent'
                    }
                />
                <div className={'flex items-center justify-between px-4 pt-4'}>
                    <span className={'text-[8px] font-bold uppercase tracking-[0.28em] text-neutral-600'}>
                        Server module
                    </span>
                    <span className={'font-mono text-[9px] text-neutral-700'}>
                        #{String(server.internalId).padStart(3, '0')}
                    </span>
                </div>
                <div className={'px-4 pt-2'}>
                    <h2 className={'truncate font-header text-xl font-semibold leading-tight text-neutral-50'}>
                        {server.name}
                    </h2>
                    <div className={'mt-2 flex items-center gap-2'}>
                        <span className={classNames('h-1.5 w-1.5 rounded-full', tone.dot)} />
                        <span className={classNames('text-[9px] font-bold uppercase tracking-[0.22em]', tone.text)}>
                            {status || 'offline'}
                        </span>
                        <span className={'ml-auto font-mono text-[9px] text-neutral-700'}>{server.node}</span>
                    </div>
                </div>
                <div className={'mt-4 border-t border-white/[0.06] px-4 py-3'}>
                    <p className={'text-[8px] font-bold uppercase tracking-[0.24em] text-neutral-700'}>Endpoint</p>
                    <CopyOnClick text={address}>
                        <p
                            className={
                                'mt-0.5 cursor-pointer truncate font-mono text-[11px] text-neutral-400 transition-colors hover:text-venom-300'
                            }
                            title={'Copy address'}
                        >
                            {address}
                        </p>
                    </CopyOnClick>
                    <div className={'mt-3 grid grid-cols-2 gap-2'}>
                        <div>
                            <p className={'text-[8px] font-bold uppercase tracking-[0.2em] text-neutral-700'}>CPU</p>
                            <p className={'font-mono text-[11px] text-neutral-300'}>
                                {server.limits.cpu ? `${server.limits.cpu}%` : '∞'}
                            </p>
                        </div>
                        <div>
                            <p className={'text-[8px] font-bold uppercase tracking-[0.2em] text-neutral-700'}>Memory</p>
                            <p className={'font-mono text-[11px] text-neutral-300'}>
                                {server.limits.memory ? `${server.limits.memory} MiB` : '∞'}
                            </p>
                        </div>
                    </div>
                </div>
                <div className={'absolute right-0 top-0 h-[18px] w-[18px] border-b border-l border-venom-500/40'} />
            </div>

            <nav className={'border border-white/[0.06] bg-black/30 p-1.5'}>
                <ServerLinks />
            </nav>

            {rootAdmin && (
                <a
                    href={`/admin/servers/view/${server.internalId}`}
                    target={'_blank'}
                    rel={'noreferrer noopener'}
                    className={
                        'group flex items-center justify-between border border-white/[0.06] bg-transparent px-3 py-2.5 text-[9px] font-bold uppercase tracking-[0.2em] text-neutral-600 no-underline transition-colors hover:border-venom-500/30 hover:text-venom-300'
                    }
                >
                    Admin override
                    <FontAwesomeIcon icon={faExternalLinkAlt} className={'text-[9px]'} />
                </a>
            )}
        </aside>
    );
};
