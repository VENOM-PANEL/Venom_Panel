import React from 'react';

const rows = [
    ['*/5 * * * *', 'every 5 minutes'],
    ['0 */1 * * *', 'every hour'],
    ['0 8-12 * * *', 'hour range'],
    ['0 0 * * *', 'once a day'],
    ['0 0 * * MON', 'every Monday'],
];

const special = [
    ['*', 'any value'],
    [',', 'value list separator'],
    ['-', 'range values'],
    ['/', 'step values'],
];

const Table = ({ title, data, index }: { title: string; data: string[][]; index: string }) => (
    <div className={'h-full border border-white/[0.06] bg-black/30 md:w-1/2'}>
        <div className={'flex items-center gap-2 border-b border-white/[0.06] px-4 py-2.5'}>
            <span className={'font-mono text-[8px] text-neutral-700'}>{index}</span>
            <h2 className={'text-[9px] font-bold uppercase tracking-[0.22em] text-neutral-400'}>{title}</h2>
        </div>
        <div className={'flex flex-col'}>
            {data.map(([code, meaning], i) => (
                <div
                    key={code}
                    className={'flex px-4 py-2 font-mono text-[10px] ' + (i % 2 === 0 ? 'bg-white/[0.015]' : '')}
                >
                    <div className={'w-1/2 text-venom-300'}>{code}</div>
                    <div className={'w-1/2 text-neutral-500'}>{meaning}</div>
                </div>
            ))}
        </div>
    </div>
);

export default () => (
    <>
        <Table title={'Examples'} data={rows} index={'CRON/EX'} />
        <Table title={'Special Characters'} data={special} index={'CRON/CH'} />
    </>
);
