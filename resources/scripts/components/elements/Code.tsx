import React from 'react';
import classNames from 'classnames';

interface CodeProps {
    dark?: boolean | undefined;
    className?: string;
    children: React.ReactChild | React.ReactFragment | React.ReactPortal;
}

export default ({ dark, className, children }: CodeProps) => (
    <code
        className={classNames('inline-block border border-white/[0.07] px-2 py-1 font-mono text-sm', className, {
            'bg-black/30 text-neutral-300': !dark,
            'bg-black/50 text-venom-300': dark,
        })}
    >
        {children}
    </code>
);
