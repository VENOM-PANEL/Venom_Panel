import * as React from 'react';
import { useState } from 'react';
import { Link, NavLink, Route } from 'react-router-dom';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import { faCogs, faLayerGroup, faPowerOff, faServer, faSignal, faUserAstronaut } from '@fortawesome/free-solid-svg-icons';
import { IconDefinition } from '@fortawesome/fontawesome-svg-core';
import { useStoreState } from 'easy-peasy';
import { ApplicationStore } from '@/state';
import SearchContainer from '@/components/dashboard/search/SearchContainer';
import http from '@/api/http';
import SpinnerOverlay from '@/components/elements/SpinnerOverlay';
import Avatar from '@/components/Avatar';
import VenomLogo from '@/components/elements/VenomLogo';
import classNames from 'classnames';

const RailItem = ({
    to,
    href,
    icon,
    label,
    exact,
    onClick,
}: {
    to?: string;
    href?: string;
    icon: IconDefinition;
    label: string;
    exact?: boolean;
    onClick?: () => void;
}) => {
    const inner = (active: boolean) => (
        <>
            <span
                className={classNames(
                    'flex h-9 w-9 items-center justify-center text-[15px] transition-all duration-150',
                    active
                        ? 'bg-venom-500/20 text-venom-300 shadow-[inset_0_0_0_1px_rgba(140,230,0,0.35)]'
                        : 'text-neutral-500 group-hover:text-neutral-100'
                )}
                style={{ clipPath: 'polygon(0 0, 100% 0, 100% 70%, 70% 100%, 0 100%)' }}
            >
                <FontAwesomeIcon icon={icon} />
            </span>
            <span
                className={classNames(
                    'mt-1 text-[8px] font-semibold uppercase tracking-[0.18em]',
                    active ? 'text-venom-300' : 'text-neutral-600 group-hover:text-neutral-400'
                )}
            >
                {label}
            </span>
            {active && (
                <span
                    className={
                        'absolute left-0 top-1/2 h-6 w-0.5 -translate-y-1/2 bg-venom-500 shadow-[0_0_12px_rgba(140,230,0,0.8)]'
                    }
                />
            )}
        </>
    );

    const className =
        'group relative flex w-full flex-col items-center justify-center py-2.5 no-underline transition-colors duration-150';

    if (href) {
        return (
            <a href={href} className={className} rel={'noreferrer'}>
                {inner(false)}
            </a>
        );
    }

    if (onClick) {
        return (
            <button type={'button'} onClick={onClick} className={className}>
                {inner(false)}
            </button>
        );
    }

    return (
        <Route path={to!} exact={exact}>
            {({ match }: { match: unknown }) => (
                <NavLink to={to!} exact={exact} className={className}>
                    {inner(!!match)}
                </NavLink>
            )}
        </Route>
    );
};

export default () => {
    const name = useStoreState((state: ApplicationStore) => state.settings.data!.name);
    const rootAdmin = useStoreState((state: ApplicationStore) => state.user.data!.rootAdmin);
    const [isLoggingOut, setIsLoggingOut] = useState(false);

    const onTriggerLogout = () => {
        setIsLoggingOut(true);
        http.post('/auth/logout').finally(() => {
            // @ts-expect-error this is valid
            window.location = '/';
        });
    };

    return (
        <>
            <SpinnerOverlay visible={isLoggingOut} />

            {/* Desktop command rail — a deliberate departure from a top navbar. */}
            <aside
                className={
                    'fixed inset-y-0 left-0 z-50 hidden w-[84px] flex-col items-center border-r border-white/[0.06] lg:flex'
                }
                style={{
                    background: 'linear-gradient(180deg, rgba(6,10,8,0.98) 0%, rgba(4,7,6,0.96) 100%)',
                    backdropFilter: 'blur(16px) saturate(130%)',
                }}
            >
                <div
                    className={
                        'absolute inset-y-0 left-0 w-px bg-gradient-to-b from-venom-500/40 via-transparent to-venom-500/20'
                    }
                />
                <Link to={'/'} title={name} className={'relative mt-5 flex flex-col items-center gap-2 no-underline'}>
                    <VenomLogo className={'h-10 w-10 transition-transform duration-200 hover:scale-105'} />
                    <span
                        className={'text-[8px] font-bold uppercase text-neutral-500'}
                        style={{ letterSpacing: '0.28em' }}
                    >
                        Venom
                    </span>
                </Link>

                <div className={'mt-7 flex w-full flex-col items-center gap-0.5'}>
                    <RailItem to={'/'} exact icon={faLayerGroup} label={'Fleet'} />
                    <RailItem to={'/vps'} icon={faServer} label={'VPS'} />
                    <RailItem href={'/status'} icon={faSignal} label={'Status'} />
                    {rootAdmin && <RailItem href={'/admin'} icon={faCogs} label={'Admin'} />}
                </div>

                <div
                    className={
                        'mt-auto flex w-full flex-col items-center gap-0.5 border-t border-white/[0.06] pt-2 pb-4'
                    }
                >
                    <SearchContainer rail />
                    <RailItem to={'/account'} icon={faUserAstronaut} label={'Account'} />
                    <RailItem icon={faPowerOff} label={'Exit'} onClick={onTriggerLogout} />
                    <div className={'mt-3 flex flex-col items-center gap-1'}>
                        <span className={'h-1 w-1 rounded-full bg-venom-500 shadow-[0_0_8px_rgba(140,230,0,0.9)]'} />
                        <span className={'text-[7px] font-semibold uppercase tracking-[0.2em] text-neutral-700'}>
                            online
                        </span>
                    </div>
                </div>
            </aside>

            {/* Mobile / tablet top bar */}
            <div
                className={
                    'sticky top-0 z-50 flex h-14 w-full items-center justify-between border-b border-white/[0.06] px-3 lg:hidden'
                }
                style={{ background: 'rgba(4, 7, 6, 0.94)', backdropFilter: 'blur(16px) saturate(130%)' }}
            >
                <Link to={'/'} className={'flex items-center gap-2.5 px-1 no-underline'}>
                    <VenomLogo className={'h-8 w-8'} />
                    <span
                        className={'font-header text-sm font-bold uppercase text-neutral-100'}
                        style={{ letterSpacing: '0.22em' }}
                    >
                        {name}
                    </span>
                </Link>
                <div className={'flex items-center gap-1'}>
                    <SearchContainer compact />
                    <NavLink to={'/vps'} className={'mobile-rail-link'} title={'VPS Deploy'}>
                        <FontAwesomeIcon icon={faServer} />
                    </NavLink>
                    <a href={'/status'} className={'mobile-rail-link'} title={'Status'}>
                        <FontAwesomeIcon icon={faSignal} />
                    </a>
                    {rootAdmin && (
                        <a href={'/admin'} className={'mobile-rail-link'} title={'Admin'}>
                            <FontAwesomeIcon icon={faCogs} />
                        </a>
                    )}
                    <NavLink to={'/account'} className={'mobile-rail-link'} title={'Account'}>
                        <span className={'flex h-5 w-5 items-center justify-center'}>
                            <Avatar.User />
                        </span>
                    </NavLink>
                    <button onClick={onTriggerLogout} className={'mobile-rail-link'} title={'Sign out'}>
                        <FontAwesomeIcon icon={faPowerOff} />
                    </button>
                </div>
            </div>
        </>
    );
};
