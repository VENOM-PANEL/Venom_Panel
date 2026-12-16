import React from 'react';
import { Schedule } from '@/api/server/schedules/getServerSchedules';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import { faCalendarAlt } from '@fortawesome/free-solid-svg-icons';
import { format } from 'date-fns';
import tw from 'twin.macro';
import ScheduleCronRow from '@/components/server/schedules/ScheduleCronRow';

export default ({ schedule }: { schedule: Schedule }) => (
    <>
        <div
            className={
                'mr-4 hidden h-10 w-10 flex-shrink-0 items-center justify-center border border-white/[0.06] bg-black/30 text-venom-400 md:flex'
            }
        >
            <FontAwesomeIcon icon={faCalendarAlt} fixedWidth />
        </div>
        <div css={tw`flex-1 min-w-0 md:ml-0`}>
            <p className={'truncate font-header text-base font-semibold text-neutral-100'}>{schedule.name}</p>
            <p css={tw`mt-0.5 font-mono text-[10px] text-neutral-500`}>
                Last run: {schedule.lastRunAt ? format(schedule.lastRunAt, "MMM do 'at' h:mma") : 'never'}
            </p>
        </div>
        <div className={'mt-3 sm:mt-0'}>
            <p
                className={
                    'inline-flex items-center gap-1.5 border px-2 py-0.5 font-mono text-[8px] font-bold uppercase tracking-[0.16em] sm:hidden ' +
                    (schedule.isActive
                        ? 'border-venom-500/30 bg-venom-500/[0.08] text-venom-300'
                        : 'border-white/10 bg-white/[0.03] text-neutral-500')
                }
            >
                {schedule.isActive ? 'Active' : 'Inactive'}
            </p>
        </div>
        <ScheduleCronRow
            cron={schedule.cron}
            css={tw`mx-auto sm:mx-8 w-full sm:w-auto mt-3 sm:mt-0 font-mono text-[10px] text-neutral-400`}
        />
        <div className={'hidden sm:block'}>
            <p
                className={
                    'inline-flex items-center gap-1.5 border px-2 py-0.5 font-mono text-[8px] font-bold uppercase tracking-[0.16em] ' +
                    (schedule.isProcessing
                        ? 'border-amber-500/30 bg-amber-500/[0.08] text-amber-300'
                        : schedule.isActive
                        ? 'border-venom-500/30 bg-venom-500/[0.08] text-venom-300'
                        : 'border-white/10 bg-white/[0.03] text-neutral-500')
                }
            >
                {schedule.isProcessing ? 'Processing' : schedule.isActive ? 'Active' : 'Inactive'}
            </p>
        </div>
    </>
);
