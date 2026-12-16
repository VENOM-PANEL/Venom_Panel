import React from 'react';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import { IconDefinition } from '@fortawesome/fontawesome-svg-core';

interface Props {
    icon: IconDefinition;
    title: string;
    description?: string;
    children?: React.ReactNode;
}

export default ({ icon, title, description, children }: Props) => (
    <div
        className={
            'relative flex flex-col items-center justify-center border border-dashed border-white/10 bg-black/20 px-6 py-14 text-center'
        }
    >
        <span className={'absolute left-0 top-0 h-3 w-3 border-l border-t border-venom-500/40'} />
        <span className={'absolute bottom-0 right-0 h-3 w-3 border-b border-r border-venom-500/40'} />
        <div
            className={
                'mb-4 flex h-14 w-14 items-center justify-center border border-venom-500/25 bg-venom-500/[0.06] text-venom-300'
            }
            style={{ clipPath: 'polygon(0 0, calc(100% - 10px) 0, 100% 10px, 100% 100%, 0 100%)' }}
        >
            <FontAwesomeIcon icon={icon} className={'h-5 w-5'} />
        </div>
        <h3 className={'font-header text-lg font-semibold text-neutral-100'}>{title}</h3>
        {description && <p className={'mt-1.5 max-w-md text-sm text-neutral-500'}>{description}</p>}
        {children && <div className={'mt-5'}>{children}</div>}
    </div>
);
