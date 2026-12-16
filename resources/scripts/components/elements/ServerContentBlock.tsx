import React, { useEffect } from 'react';
import FlashMessageRender from '@/components/FlashMessageRender';
import { ServerContext } from '@/state/server';

interface Props {
    title: string;
    description?: string;
    showFlashKey?: string;
    className?: string;
    /** Hide the generated page header (console renders its own server header). */
    noHeader?: boolean;
    headerActions?: React.ReactNode;
    children: React.ReactNode;
}

const ServerContentBlock = ({
    title,
    description,
    showFlashKey,
    className,
    noHeader,
    headerActions,
    children,
}: Props) => {
    const name = ServerContext.useStoreState((state) => state.server.data?.name);

    useEffect(() => {
        const site = (window as any).SiteConfiguration;
        const brand = (site && site.name) || 'Venom';
        document.title = name ? `${title} · ${name} · ${brand}` : `${title} · ${brand}`;
    }, [title, name]);

    return (
        <div className={className}>
            {!noHeader && (
                <div className={'mb-6'}>
                    <div className={'mb-2 flex items-center gap-3'}>
                        <p className={'text-[8px] font-bold uppercase tracking-[0.3em] text-neutral-600'}>
                            {name || 'Server'}
                        </p>
                        <span className={'venom-rule flex-1'} />
                        <span className={'font-mono text-[8px] uppercase tracking-widest text-neutral-700'}>
                            {title}
                        </span>
                    </div>
                    <div className={'flex flex-wrap items-end justify-between gap-4'}>
                        <div className={'min-w-0'}>
                            <h1
                                className={
                                    'font-header text-3xl font-semibold leading-none tracking-tight text-neutral-50 sm:text-4xl'
                                }
                            >
                                {title}
                                <span className={'text-venom-500'}>.</span>
                            </h1>
                            {description && <p className={'mt-2 max-w-2xl text-sm text-neutral-500'}>{description}</p>}
                        </div>
                        {headerActions && <div className={'flex flex-wrap items-center gap-2'}>{headerActions}</div>}
                    </div>
                </div>
            )}
            {showFlashKey && <FlashMessageRender byKey={showFlashKey} className={'mb-4'} />}
            {children}
            <footer
                className={
                    'mt-10 flex flex-col items-center justify-between gap-2 border-t border-white/[0.06] pt-5 text-[8px] font-bold uppercase tracking-[0.22em] text-neutral-700 sm:flex-row'
                }
            >
                <span className={'flex items-center gap-2'}>
                    <span className={'h-1 w-1 rounded-full bg-venom-500 shadow-[0_0_8px_rgba(140,230,0,0.8)]'} />
                    Venom control deck
                </span>
                <span>&copy; {new Date().getFullYear()} &mdash; server link stable</span>
            </footer>
        </div>
    );
};

export default ServerContentBlock;
