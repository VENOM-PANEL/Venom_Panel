import { ExclamationIcon, ShieldExclamationIcon } from '@heroicons/react/outline';
import React from 'react';
import classNames from 'classnames';

interface AlertProps {
    type: 'warning' | 'danger';
    className?: string;
    children: React.ReactNode;
}

export default ({ type, className, children }: AlertProps) => {
    return (
        <div
            className={classNames(
                'relative flex items-center gap-3 border px-4 py-3 text-sm text-gray-50',
                {
                    ['border-red-500/30 bg-red-500/[0.08]']: type === 'danger',
                    ['border-yellow-500/30 bg-yellow-500/[0.07]']: type === 'warning',
                },
                className
            )}
        >
            <span
                className={classNames('absolute inset-y-0 left-0 w-0.5', {
                    ['bg-red-500']: type === 'danger',
                    ['bg-yellow-500']: type === 'warning',
                })}
            />
            {type === 'danger' ? (
                <ShieldExclamationIcon className={'h-5 w-5 flex-shrink-0 text-red-400'} />
            ) : (
                <ExclamationIcon className={'h-5 w-5 flex-shrink-0 text-yellow-500'} />
            )}
            {children}
        </div>
    );
};
