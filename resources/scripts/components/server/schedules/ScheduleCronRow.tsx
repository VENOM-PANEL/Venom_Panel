import React from 'react';
import { Schedule } from '@/api/server/schedules/getServerSchedules';
import classNames from 'classnames';

interface Props {
    cron: Schedule['cron'];
    className?: string;
}

const Cell = ({ value, label }: { value: string; label: string }) => (
    <div className={'min-w-[3.25rem] flex-1 text-center sm:flex-none'}>
        <p className={'font-mono text-[13px] leading-none text-venom-300'}>{value}</p>
        <p className={'mt-1 font-mono text-[8px] uppercase tracking-[0.16em] text-neutral-600'}>{label}</p>
    </div>
);

const ScheduleCronRow = ({ cron, className }: Props) => (
    <div className={classNames('flex items-start gap-3', className)}>
        <Cell value={cron.minute} label={'Minute'} />
        <Cell value={cron.hour} label={'Hour'} />
        <Cell value={cron.dayOfMonth} label={'Day (Month)'} />
        <Cell value={cron.month} label={'Month'} />
        <Cell value={cron.dayOfWeek} label={'Day (Week)'} />
    </div>
);

export default ScheduleCronRow;
