import React, { useState } from 'react';
import { Schedule, Task } from '@/api/server/schedules/getServerSchedules';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import {
    faArrowCircleDown,
    faClock,
    faCode,
    faFileArchive,
    faPencilAlt,
    faToggleOn,
    faTrashAlt,
} from '@fortawesome/free-solid-svg-icons';
import { IconDefinition } from '@fortawesome/fontawesome-svg-core';
import deleteScheduleTask from '@/api/server/schedules/deleteScheduleTask';
import { httpErrorToHuman } from '@/api/http';
import SpinnerOverlay from '@/components/elements/SpinnerOverlay';
import TaskDetailsModal from '@/components/server/schedules/TaskDetailsModal';
import Can from '@/components/elements/Can';
import useFlash from '@/plugins/useFlash';
import { ServerContext } from '@/state/server';
import ConfirmationModal from '@/components/elements/ConfirmationModal';

interface Props {
    schedule: Schedule;
    task: Task;
}

const getActionDetails = (action: string): [string, IconDefinition] => {
    switch (action) {
        case 'command':
            return ['Send Command', faCode];
        case 'power':
            return ['Send Power Action', faToggleOn];
        case 'backup':
            return ['Create Backup', faFileArchive];
        default:
            return ['Unknown Action', faCode];
    }
};

export default ({ schedule, task }: Props) => {
    const uuid = ServerContext.useStoreState((state) => state.server.data!.uuid);
    const { clearFlashes, addError } = useFlash();
    const [visible, setVisible] = useState(false);
    const [isLoading, setIsLoading] = useState(false);
    const [isEditing, setIsEditing] = useState(false);
    const appendSchedule = ServerContext.useStoreActions((actions) => actions.schedules.appendSchedule);

    const onConfirmDeletion = () => {
        setIsLoading(true);
        clearFlashes('schedules');
        deleteScheduleTask(uuid, schedule.id, task.id)
            .then(() =>
                appendSchedule({
                    ...schedule,
                    tasks: schedule.tasks.filter((t) => t.id !== task.id),
                })
            )
            .catch((error) => {
                console.error(error);
                setIsLoading(false);
                addError({ message: httpErrorToHuman(error), key: 'schedules' });
            });
    };

    const [title, icon] = getActionDetails(task.action);

    return (
        <div
            className={
                'flex flex-col gap-3 border-b border-white/[0.06] p-4 last:border-0 sm:flex-row sm:items-center sm:px-5'
            }
        >
            <SpinnerOverlay visible={isLoading} fixed size={'large'} />
            <TaskDetailsModal
                schedule={schedule}
                task={task}
                visible={isEditing}
                onModalDismissed={() => setIsEditing(false)}
            />
            <ConfirmationModal
                title={'Confirm task deletion'}
                buttonText={'Delete Task'}
                onConfirmed={onConfirmDeletion}
                visible={visible}
                onModalDismissed={() => setVisible(false)}
            >
                Are you sure you want to delete this task? This action cannot be undone.
            </ConfirmationModal>
            <div
                className={
                    'hidden h-9 w-9 flex-shrink-0 items-center justify-center border border-white/[0.07] bg-black/30 text-venom-400 sm:flex'
                }
            >
                <FontAwesomeIcon icon={icon} />
            </div>
            <div className={'min-w-0 flex-1'}>
                <div className={'flex flex-wrap items-center gap-2'}>
                    <span className={'font-mono text-[9px] text-neutral-700'}>
                        {String(task.sequenceId).padStart(2, '0')}
                    </span>
                    <p className={'text-[11px] font-semibold uppercase tracking-[0.16em] text-neutral-200'}>{title}</p>
                    {task.continueOnFailure && (
                        <span
                            className={
                                'inline-flex items-center gap-1.5 border border-amber-500/25 bg-amber-500/[0.07] px-2 py-0.5 font-mono text-[8px] uppercase tracking-wider text-amber-300'
                            }
                        >
                            <FontAwesomeIcon icon={faArrowCircleDown} />
                            continues on failure
                        </span>
                    )}
                    {task.sequenceId > 1 && task.timeOffset > 0 && (
                        <span
                            className={
                                'inline-flex items-center gap-1.5 border border-white/10 bg-white/[0.03] px-2 py-0.5 font-mono text-[8px] uppercase tracking-wider text-neutral-400'
                            }
                        >
                            <FontAwesomeIcon icon={faClock} />
                            {task.timeOffset}s later
                        </span>
                    )}
                </div>
                {task.payload && (
                    <div className={'mt-2'}>
                        {task.action === 'backup' && (
                            <p className={'mb-1 font-mono text-[8px] uppercase tracking-[0.18em] text-neutral-600'}>
                                Ignoring files &amp; folders
                            </p>
                        )}
                        <div
                            className={
                                'inline-block max-w-full whitespace-pre-wrap break-all border border-white/[0.07] bg-black/40 px-2.5 py-1.5 font-mono text-[11px] text-neutral-300'
                            }
                        >
                            {task.payload}
                        </div>
                    </div>
                )}
            </div>
            <div className={'flex items-center gap-1 self-end sm:self-auto'}>
                <Can action={'schedule.update'}>
                    <button
                        type={'button'}
                        aria-label={'Edit scheduled task'}
                        className={
                            'flex h-8 w-8 items-center justify-center border border-transparent text-[13px] text-neutral-500 transition-colors hover:border-venom-500/30 hover:bg-venom-500/[0.07] hover:text-venom-300'
                        }
                        onClick={() => setIsEditing(true)}
                    >
                        <FontAwesomeIcon icon={faPencilAlt} />
                    </button>
                </Can>
                <Can action={'schedule.update'}>
                    <button
                        type={'button'}
                        aria-label={'Delete scheduled task'}
                        className={
                            'flex h-8 w-8 items-center justify-center border border-transparent text-[13px] text-neutral-500 transition-colors hover:border-red-500/25 hover:bg-red-500/[0.07] hover:text-red-400'
                        }
                        onClick={() => setVisible(true)}
                    >
                        <FontAwesomeIcon icon={faTrashAlt} />
                    </button>
                </Can>
            </div>
        </div>
    );
};
