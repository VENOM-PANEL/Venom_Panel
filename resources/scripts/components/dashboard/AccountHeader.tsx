import React from 'react';
import { useStoreState } from 'easy-peasy';
import { ApplicationStore } from '@/state';

interface Props {
    title: string;
    description?: string;
    code?: string;
    children?: React.ReactNode;
}

/**
 * Shared header for the account area so it reads like the same control deck as
 * the server and admin surfaces instead of a legacy settings page.
 */
export default ({ title, description, code = 'ACCOUNT', children }: Props) => {
    const username = useStoreState((state: ApplicationStore) => state.user.data?.username);
    const email = useStoreState((state: ApplicationStore) => state.user.data?.email);
    const avatar = useStoreState((state: ApplicationStore) => state.user.data?.avatar);

    return (
        <section className={'venom-panel venom-clip relative mb-6 overflow-hidden px-6 pb-6 pt-5 sm:px-8 sm:pb-7'}>
            <div
                className={
                    'pointer-events-none absolute -right-1 -top-7 select-none font-header text-[7rem] font-bold leading-none text-white/[0.018] sm:text-[9rem]'
                }
            >
                {code}
            </div>
            <div className={'relative flex flex-wrap items-end justify-between gap-5'}>
                <div className={'flex min-w-0 items-center gap-4'}>
                    <div
                        className={
                            'flex h-16 w-16 shrink-0 items-center justify-center overflow-hidden border border-venom-500/30 bg-black/40 text-xl font-bold uppercase text-venom-300'
                        }
                    >
                        {avatar ? (
                            <img src={avatar} alt={username || 'avatar'} className={'h-full w-full object-cover'} />
                        ) : (
                            (username || 'V').slice(0, 1)
                        )}
                    </div>
                    <div className={'min-w-0'}>
                        <div className={'flex items-center gap-2.5'}>
                            <span className={'h-1.5 w-1.5 bg-venom-500 shadow-[0_0_10px_rgba(140,230,0,0.9)]'} />
                            <p className={'text-[9px] font-bold uppercase tracking-[0.32em] text-neutral-500'}>
                                Venom / account deck
                            </p>
                        </div>
                        <h1
                            className={
                                'mt-3 font-header text-3xl font-semibold leading-[0.95] tracking-tight text-neutral-50 sm:text-4xl'
                            }
                        >
                            {title}
                            <span className={'text-venom-500'}>.</span>
                        </h1>
                        {description && <p className={'mt-2.5 max-w-xl text-sm text-neutral-400'}>{description}</p>}
                    </div>
                </div>
                <div className={'flex flex-wrap items-stretch gap-2'}>
                    <div className={'border border-white/[0.07] bg-black/30 px-4 py-2.5'}>
                        <p className={'text-[8px] font-bold uppercase tracking-[0.22em] text-neutral-600'}>Operator</p>
                        <p className={'mt-1 max-w-[11rem] truncate font-mono text-[13px] leading-none text-venom-300'}>
                            {username || 'unknown'}
                        </p>
                    </div>
                    <div className={'hidden border border-white/[0.07] bg-black/30 px-4 py-2.5 sm:block'}>
                        <p className={'text-[8px] font-bold uppercase tracking-[0.22em] text-neutral-600'}>Contact</p>
                        <p
                            className={
                                'mt-1 max-w-[13rem] truncate font-mono text-[11px] leading-none text-neutral-300'
                            }
                        >
                            {email || 'not set'}
                        </p>
                    </div>
                </div>
            </div>
            {children && <div className={'relative mt-5 border-t border-white/[0.06] pt-4'}>{children}</div>}
        </section>
    );
};
