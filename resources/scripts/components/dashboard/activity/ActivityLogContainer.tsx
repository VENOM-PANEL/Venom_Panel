import React, { useEffect, useState } from 'react';
import { ActivityLogFilters, useActivityLogs } from '@/api/account/activity';
import { useFlashKey } from '@/plugins/useFlash';
import PageContentBlock from '@/components/elements/PageContentBlock';
import FlashMessageRender from '@/components/FlashMessageRender';
import { Link } from 'react-router-dom';
import PaginationFooter from '@/components/elements/table/PaginationFooter';
import { DesktopComputerIcon, XCircleIcon } from '@heroicons/react/solid';
import Spinner from '@/components/elements/Spinner';
import { styles as btnStyles } from '@/components/elements/button/index';
import classNames from 'classnames';
import ActivityLogEntry from '@/components/elements/activity/ActivityLogEntry';
import Tooltip from '@/components/elements/tooltip/Tooltip';
import useLocationHash from '@/plugins/useLocationHash';
import AccountHeader from '@/components/dashboard/AccountHeader';

export default () => {
    const { hash } = useLocationHash();
    const { clearAndAddHttpError } = useFlashKey('account');
    const [filters, setFilters] = useState<ActivityLogFilters>({ page: 1, sorts: { timestamp: -1 } });
    const { data, isValidating, error } = useActivityLogs(filters, {
        revalidateOnMount: true,
        revalidateOnFocus: false,
    });

    useEffect(() => {
        setFilters((value) => ({ ...value, filters: { ip: hash.ip, event: hash.event } }));
    }, [hash]);

    useEffect(() => {
        clearAndAddHttpError(error);
    }, [error]);

    const filtered = !!(filters.filters?.event || filters.filters?.ip);

    return (
        <PageContentBlock title={'Account Activity Log'}>
            <FlashMessageRender byKey={'account'} />
            <AccountHeader
                title={'Activity Log'}
                description={'Every authenticated action on this account, newest first.'}
                code={'LOG'}
            >
                <div className={'flex flex-wrap items-center justify-between gap-3'}>
                    <p className={'font-mono text-[10px] uppercase tracking-[0.16em] text-neutral-500'}>
                        {filtered ? (
                            <>
                                <span className={'text-venom-400'}>filtered</span> view
                            </>
                        ) : (
                            <>
                                <span className={'text-venom-400'}>{data?.pagination.total ?? '--'}</span> recorded
                                events
                            </>
                        )}
                    </p>
                    {filtered && (
                        <Link
                            to={'#'}
                            className={classNames(btnStyles.button, btnStyles.text, 'w-full sm:w-auto')}
                            onClick={() => setFilters((value) => ({ ...value, filters: {} }))}
                        >
                            Clear Filters <XCircleIcon className={'ml-2 h-4 w-4'} />
                        </Link>
                    )}
                </div>
            </AccountHeader>

            {!data && isValidating ? (
                <Spinner centered />
            ) : !data?.items.length ? (
                <div className={'venom-panel venom-clip border border-white/[0.06] px-4 py-12 text-center'}>
                    <p className={'font-mono text-[11px] text-neutral-500'}>No activity recorded yet.</p>
                </div>
            ) : (
                <div className={'venom-panel venom-clip overflow-hidden'}>
                    <div
                        className={
                            'flex items-center gap-3 border-b border-white/[0.07] bg-black/20 px-4 py-2.5 text-[8px] font-bold uppercase tracking-[0.22em] text-neutral-600'
                        }
                    >
                        <span>Actor / event</span>
                        <span className={'venom-rule flex-1'} />
                        <span className={'hidden font-mono sm:block'}>Timestamp</span>
                    </div>
                    <div className={'bg-[#060b08] px-4'}>
                        {data.items.map((activity) => (
                            <ActivityLogEntry key={activity.id} activity={activity}>
                                {typeof activity.properties.useragent === 'string' && (
                                    <Tooltip content={activity.properties.useragent} placement={'top'}>
                                        <span>
                                            <DesktopComputerIcon />
                                        </span>
                                    </Tooltip>
                                )}
                            </ActivityLogEntry>
                        ))}
                    </div>
                </div>
            )}
            {data && (
                <PaginationFooter
                    pagination={data.pagination}
                    onPageSelect={(page) => setFilters((value) => ({ ...value, page }))}
                />
            )}
        </PageContentBlock>
    );
};
