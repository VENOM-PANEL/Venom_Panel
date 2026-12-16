import React from 'react';

interface ChartBlockProps {
    title: string;
    legend?: React.ReactNode;
    children: React.ReactNode;
}

export default ({ title, legend, children }: ChartBlockProps) => (
    <div className={'venom-panel group relative overflow-hidden'}>
        <div className={'flex items-center justify-between border-b border-white/[0.05] px-4 py-2'}>
            <div className={'flex items-center gap-2'}>
                <span className={'h-1 w-1 bg-venom-500/70'} />
                <h3
                    className={
                        'text-[9px] font-bold uppercase tracking-[0.22em] text-neutral-500 transition-colors duration-100 group-hover:text-neutral-300'
                    }
                >
                    {title}
                </h3>
            </div>
            {legend && <p className={'flex items-center text-xs'}>{legend}</p>}
        </div>
        <div className={'z-10 px-2 pb-2 pt-1'}>{children}</div>
    </div>
);
