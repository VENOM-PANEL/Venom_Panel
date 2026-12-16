import React, { useCallback, useEffect, useState } from 'react';
import { useHistory, useParams } from 'react-router-dom';
import getServerSchedule from '@/api/server/schedules/getServerSchedule';
import Spinner from '@/components/elements/Spinner';
import FlashMessageRender from '@/components/FlashMessageRender';
import EditScheduleModal from '@/components/server/schedules/EditScheduleModal';
import NewTaskButton from '@/components/server/schedules/NewTaskButton';
import DeleteScheduleButton from '@/components/server/schedules/DeleteScheduleButton';
import Can from '@/components/elements/Can';
import useFlash from '@/plugins/useFlash';
import { ServerContext } from '@/state/server';
import PageContentBlock from '@/components/elements/PageContentBlock';
import tw from 'twin.macro';
import { Button } from '@/components/elements/button/index';
import ScheduleTaskRow from '@/components/server/schedules/ScheduleTaskRow';
import isEqual from 'react-fast-compare';
import { format } from 'date-fns';
import ScheduleCronRow from '@/components/server/schedules/ScheduleCronRow';
import RunScheduleButton from '@/components/server/schedules/RunScheduleButton';

interface Params {
    id: string;
}

const CronBox = ({ title, value, index }: { title: string; value: string; index: string }) => (
    <div className={'relative border border-white/[0.06] bg-black/30 px-3 py-2.5'}>
        <span className={'absolute right-2 top-2 font-mono text-[8px] text-neutral-700'}>{index}</span>
        <p className={'font-mono text-[8px] font-bold uppercase tracking-[0.2em] text-neutral-600'}>{title}</p>
        <p className={'mt-1 font-mono text-xl font-semibold leading-none text-venom-300'}>{value}</p>
    </div>
);

const ActivePill = ({ active }: { active: boolean }) => (
    <span
        className={
            'ml-3 inline-flex items-center gap-1.5 border px-2 py-0.5 font-mono text-[9px] font-bold uppercase tracking-[0.16em] ' +
            (active
                ? 'border-venom-500/30 bg-venom-500/[0.09] text-venom-300'
                : 'border-red-500/25 bg-red-500/[0.07] text-red-300')
        }
    >
        <span className={'h-1 w-1 rounded-full ' + (active ? 'bg-venom-500' : 'bg-red-500')} />
        {active ? 'Active' : 'Inactive'}
    </span>
);

export default () => {
    const history = useHistory();
    const { id: scheduleId } = useParams<Params>();

    const id = ServerContext.useStoreState((state) => state.server.data!.id);
    const uuid = ServerContext.useStoreState((state) => state.server.data!.uuid);

    const { clearFlashes, clearAndAddHttpError } = useFlash();
    const [isLoading, setIsLoading] = useState(true);
    const [showEditModal, setShowEditModal] = useState(false);

    const schedule = ServerContext.useStoreState(
        (st) => st.schedules.data.find((s) => s.id === Number(scheduleId)),
        isEqual
    );
    const appendSchedule = ServerContext.useStoreActions((actions) => actions.schedules.appendSchedule);

    useEffect(() => {
        if (schedule?.id === Number(scheduleId)) {
            setIsLoading(false);
            return;
        }

        clearFlashes('schedules');
        getServerSchedule(uuid, Number(scheduleId))
            .then((schedule) => appendSchedule(schedule))
            .catch((error) => {
                console.error(error);
                clearAndAddHttpError({ error, key: 'schedules' });
            })
            .then(() => setIsLoading(false));
    }, [scheduleId]);

    const toggleEditModal = useCallback(() => {
        setShowEditModal((s) => !s);
    }, []);

    return (
        <PageContentBlock title={'Schedules'}>
            <FlashMessageRender byKey={'schedules'} css={tw`mb-4`} />
            {!schedule || isLoading ? (
                <Spinner size={'large'} centered />
            ) : (
                <>
                    <div className={'mb-4 flex items-center gap-3'}>
                        <span className={'text-[9px] font-bold uppercase tracking-[0.3em] text-neutral-600'}>
                            Automation unit / {String(schedule.id).padStart(2, '0')}
                        </span>
                        <span className={'venom-rule flex-1'} />
                        <span className={'font-mono text-[9px] text-neutral-700'}>
                            {schedule.tasks.length} task{schedule.tasks.length === 1 ? '' : 's'}
                        </span>
                    </div>

                    <ScheduleCronRow
                        cron={schedule.cron}
                        css={tw`sm:hidden border border-white/[0.06] bg-black/30 mb-4 p-3 font-mono text-venom-300`}
                    />

                    <div className={'venom-panel venom-clip overflow-hidden'}>
                        <div
                            className={
                                'relative flex flex-col gap-4 border-b border-white/[0.07] bg-black/20 p-4 sm:flex-row sm:items-center sm:p-5'
                            }
                        >
                            <div className={'min-w-0 flex-1'}>
                                <div className={'flex flex-wrap items-center'}>
                                    <h3 className={'font-header text-2xl font-semibold leading-none text-neutral-50'}>
                                        {schedule.name}
                                    </h3>
                                    {schedule.isProcessing ? (
                                        <span
                                            className={
                                                'ml-3 inline-flex items-center gap-1.5 border border-amber-500/30 bg-amber-500/[0.08] px-2 py-0.5 font-mono text-[9px] font-bold uppercase tracking-[0.16em] text-amber-300'
                                            }
                                        >
                                            <Spinner css={tw`w-2.5! h-2.5!`} />
                                            Processing
                                        </span>
                                    ) : (
                                        <ActivePill active={schedule.isActive} />
                                    )}
                                </div>
                                <div
                                    className={
                                        'mt-3 flex flex-wrap gap-x-6 gap-y-1 font-mono text-[10px] text-neutral-500'
                                    }
                                >
                                    <span>
                                        last{' '}
                                        <span className={'text-neutral-300'}>
                                            {schedule.lastRunAt
                                                ? format(schedule.lastRunAt, "MMM do 'at' h:mma")
                                                : 'never'}
                                        </span>
                                    </span>
                                    <span>
                                        next{' '}
                                        <span className={'text-neutral-300'}>
                                            {schedule.nextRunAt
                                                ? format(schedule.nextRunAt, "MMM do 'at' h:mma")
                                                : 'n/a'}
                                        </span>
                                    </span>
                                </div>
                            </div>
                            <div className={'flex flex-wrap gap-2'}>
                                <Can action={'schedule.update'}>
                                    <Button.Text onClick={toggleEditModal}>Edit</Button.Text>
                                    <NewTaskButton schedule={schedule} />
                                </Can>
                            </div>
                        </div>

                        <div
                            className={'grid grid-cols-2 gap-2 border-b border-white/[0.06] p-4 sm:grid-cols-5 sm:p-5'}
                        >
                            <CronBox index={'01'} title={'Minute'} value={schedule.cron.minute} />
                            <CronBox index={'02'} title={'Hour'} value={schedule.cron.hour} />
                            <CronBox index={'03'} title={'Day (Month)'} value={schedule.cron.dayOfMonth} />
                            <CronBox index={'04'} title={'Month'} value={schedule.cron.month} />
                            <CronBox index={'05'} title={'Day (Week)'} value={schedule.cron.dayOfWeek} />
                        </div>

                        <div className={'bg-[#060b08]'}>
                            {schedule.tasks.length > 0 ? (
                                schedule.tasks
                                    .sort((a, b) =>
                                        a.sequenceId === b.sequenceId ? 0 : a.sequenceId > b.sequenceId ? 1 : -1
                                    )
                                    .map((task) => (
                                        <ScheduleTaskRow
                                            key={`${schedule.id}_${task.id}`}
                                            task={task}
                                            schedule={schedule}
                                        />
                                    ))
                            ) : (
                                <p className={'px-5 py-8 text-center font-mono text-[11px] text-neutral-600'}>
                                    No tasks queued. Add a task to make this schedule do something.
                                </p>
                            )}
                        </div>
                    </div>

                    <EditScheduleModal visible={showEditModal} schedule={schedule} onModalDismissed={toggleEditModal} />

                    <div className={'mt-6 flex flex-col gap-2 sm:flex-row sm:justify-end'}>
                        <Can action={'schedule.delete'}>
                            <DeleteScheduleButton
                                scheduleId={schedule.id}
                                onDeleted={() => history.push(`/server/${id}/schedules`)}
                            />
                        </Can>
                        {schedule.tasks.length > 0 && (
                            <Can action={'schedule.update'}>
                                <RunScheduleButton schedule={schedule} />
                            </Can>
                        )}
                    </div>
                </>
            )}
        </PageContentBlock>
    );
};
