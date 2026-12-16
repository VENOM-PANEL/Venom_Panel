import React from 'react';
import Icon from '@/components/elements/Icon';
import { IconDefinition } from '@fortawesome/free-solid-svg-icons';
import classNames from 'classnames';
import styles from './style.module.css';
import useFitText from 'use-fit-text';
import CopyOnClick from '@/components/elements/CopyOnClick';

interface StatBlockProps {
    title: string;
    copyOnClick?: string;
    color?: string | undefined;
    icon: IconDefinition;
    children: React.ReactNode;
    className?: string;
}

export default ({ title, copyOnClick, icon, color, className, children }: StatBlockProps) => {
    const { fontSize, ref } = useFitText({ minFontSize: 8, maxFontSize: 500 });

    return (
        <CopyOnClick text={copyOnClick}>
            <div className={classNames(styles.stat_block, 'bg-[#08110c]', className)}>
                <div className={classNames(styles.status_bar, color || 'bg-venom-500')} />
                <div className={classNames(styles.icon, color || 'bg-venom-500')}>
                    <Icon
                        icon={icon}
                        className={classNames({
                            'text-venom-300': !color || color === 'bg-venom-500',
                            'text-neutral-50': color && color !== 'bg-venom-500',
                        })}
                    />
                </div>
                <div className={'flex flex-col justify-center overflow-hidden w-full'}>
                    <p
                        className={
                            'font-mono text-[9px] font-medium uppercase leading-tight tracking-[0.18em] text-neutral-500'
                        }
                    >
                        {title}
                    </p>
                    <div
                        ref={ref}
                        className={'h-[1.75rem] w-full truncate font-mono font-semibold text-neutral-50'}
                        style={{ fontSize }}
                    >
                        {children}
                    </div>
                </div>
            </div>
        </CopyOnClick>
    );
};
