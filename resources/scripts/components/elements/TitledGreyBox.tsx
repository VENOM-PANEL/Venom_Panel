import React, { memo } from 'react';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import { IconProp } from '@fortawesome/fontawesome-svg-core';
import isEqual from 'react-fast-compare';

interface Props {
    icon?: IconProp;
    title: string | React.ReactNode;
    className?: string;
    children: React.ReactNode;
}

const TitledGreyBox = ({ icon, title, children, className }: Props) => (
    <div className={`venom-panel venom-clip overflow-hidden ${className || ''}`}>
        <div className={'flex items-center gap-2 border-b border-white/[0.06] bg-black/20 px-4 py-2.5'}>
            {typeof title === 'string' ? (
                <>
                    <span className={'h-1 w-1 bg-venom-500'} />
                    <p
                        className={
                            'flex items-center text-[9px] font-bold uppercase tracking-[0.24em] text-neutral-400'
                        }
                    >
                        {icon && <FontAwesomeIcon icon={icon} className={'mr-2 text-neutral-600'} />}
                        {title}
                    </p>
                    <span className={'venom-rule ml-auto hidden h-px w-10 sm:block'} />
                </>
            ) : (
                title
            )}
        </div>
        <div className={'p-4'}>{children}</div>
    </div>
);

export default memo(TitledGreyBox, isEqual);
