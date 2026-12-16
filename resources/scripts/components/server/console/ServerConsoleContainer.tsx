import React, { memo } from 'react';
import { ServerContext } from '@/state/server';
import Can from '@/components/elements/Can';
import ServerContentBlock from '@/components/elements/ServerContentBlock';
import isEqual from 'react-fast-compare';
import Spinner from '@/components/elements/Spinner';
import Features from '@feature/Features';
import Console from '@/components/server/console/Console';
import StatGraphs from '@/components/server/console/StatGraphs';
import PowerButtons from '@/components/server/console/PowerButtons';
import ServerDetailsBlock from '@/components/server/console/ServerDetailsBlock';
import { Alert } from '@/components/elements/alert';
import classNames from 'classnames';

export type PowerAction = 'start' | 'stop' | 'restart' | 'kill';

const ServerConsoleContainer = () => {
    const name = ServerContext.useStoreState((state) => state.server.data!.name);
    const description = ServerContext.useStoreState((state) => state.server.data!.description);
    const status = ServerContext.useStoreState((state) => state.status.value);
    const isInstalling = ServerContext.useStoreState((state) => state.server.isInstalling);
    const isTransferring = ServerContext.useStoreState((state) => state.server.data!.isTransferring);
    const eggFeatures = ServerContext.useStoreState((state) => state.server.data!.eggFeatures, isEqual);
    const isNodeUnderMaintenance = ServerContext.useStoreState((state) => state.server.data!.isNodeUnderMaintenance);

    return (
        <ServerContentBlock title={'Console'} noHeader>
            {(isNodeUnderMaintenance || isInstalling || isTransferring) && (
                <Alert type={'warning'} className={'mb-4'}>
                    {isNodeUnderMaintenance
                        ? 'The node of this server is currently under maintenance and all actions are unavailable.'
                        : isInstalling
                        ? 'This server is currently running its installation process and most actions are unavailable.'
                        : 'This server is currently being transferred to another node and all actions are unavailable.'}
                </Alert>
            )}
            <div className={'venom-panel venom-clip relative mb-5 overflow-hidden px-5 pb-5 pt-4 sm:px-6'}>
                <div
                    className={
                        'pointer-events-none absolute -right-1 -top-6 select-none font-header text-[7rem] font-bold leading-none text-white/[0.018] sm:text-[9rem]'
                    }
                >
                    CONSOLE
                </div>
                <div className={'relative flex flex-wrap items-start justify-between gap-4'}>
                    <div className={'min-w-0'}>
                        <div className={'flex items-center gap-2.5'}>
                            <span
                                className={classNames(
                                    'h-1.5 w-1.5 rounded-full',
                                    status === 'running'
                                        ? 'animate-pulse bg-venom-500 shadow-[0_0_10px_rgba(140,230,0,0.9)]'
                                        : status === 'starting' || status === 'stopping'
                                        ? 'bg-amber-400'
                                        : 'bg-red-500'
                                )}
                            />
                            <span className={'text-[9px] font-bold uppercase tracking-[0.28em] text-neutral-500'}>
                                {status || 'offline'} / control room
                            </span>
                        </div>
                        <h1
                            className={
                                'mt-2 line-clamp-1 font-header text-3xl font-semibold leading-none tracking-tight text-neutral-50 sm:text-4xl'
                            }
                        >
                            {name}
                            <span className={'text-venom-500'}>.</span>
                        </h1>
                        <p className={'mt-2 max-w-2xl text-sm text-neutral-500 line-clamp-2'}>
                            {description || 'No description has been set for this server.'}
                        </p>
                    </div>
                    <Can action={['control.start', 'control.stop', 'control.restart']} matchAny>
                        <PowerButtons className={'flex flex-wrap items-center gap-2'} />
                    </Can>
                </div>
            </div>
            <div className={'grid gap-4 xl:grid-cols-[minmax(0,1fr)_320px] xl:items-start'}>
                <div className={'min-w-0'}>
                    <Spinner.Suspense>
                        <Console />
                    </Spinner.Suspense>
                </div>
                <ServerDetailsBlock />
            </div>
            <div className={'mt-4 grid grid-cols-1 gap-4 md:grid-cols-3'}>
                <Spinner.Suspense>
                    <StatGraphs />
                </Spinner.Suspense>
            </div>
            <Features enabled={eggFeatures} />
        </ServerContentBlock>
    );
};

export default memo(ServerConsoleContainer, isEqual);
