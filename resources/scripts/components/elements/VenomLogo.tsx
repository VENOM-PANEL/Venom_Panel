import React, { useState } from 'react';

interface Props {
    className?: string;
}

// Each rendered instance needs its own gradient IDs. The navigation bar renders both the
// desktop rail and the mobile top bar at the same time; duplicate IDs made the visible
// instance reference a gradient defined inside the hidden one, so the mark disappeared.
let logoCounter = 0;

const VenomLogo: React.FC<Props> = ({ className }) => {
    const [uid] = useState(() => `venom-mark-${++logoCounter}`);
    const gradientId = `${uid}-grad`;
    const glowId = `${uid}-glow`;

    return (
        <svg viewBox={'0 0 256 256'} fill={'none'} className={className} aria-hidden={'true'}>
            <defs>
                <linearGradient
                    id={gradientId}
                    x1={'28'}
                    y1={'24'}
                    x2={'228'}
                    y2={'232'}
                    gradientUnits={'userSpaceOnUse'}
                >
                    <stop offset={'0'} stopColor={'#d9ff8a'} />
                    <stop offset={'0.45'} stopColor={'#a4ff1f'} />
                    <stop offset={'1'} stopColor={'#529600'} />
                </linearGradient>
                <radialGradient id={glowId} cx={'0.5'} cy={'0.42'} r={'0.6'}>
                    <stop offset={'0'} stopColor={'#8ce600'} stopOpacity={'0.4'} />
                    <stop offset={'1'} stopColor={'#8ce600'} stopOpacity={'0'} />
                </radialGradient>
            </defs>
            <rect x={'10'} y={'10'} width={'236'} height={'236'} rx={'62'} fill={'#07100a'} />
            <rect x={'10'} y={'10'} width={'236'} height={'236'} rx={'62'} fill={`url(#${glowId})`} />
            <rect
                x={'11.5'}
                y={'11.5'}
                width={'233'}
                height={'233'}
                rx={'60.5'}
                stroke={'#8ce600'}
                strokeOpacity={'0.35'}
                strokeWidth={'3'}
            />
            <path d={'M52 58h62l14 92 14-92h62l-48 150h-56L52 58Z'} fill={`url(#${gradientId})`} />
            <path d={'M128 150 96 58h18l14 92 14-92h18l-32 92Z'} fill={'#07100a'} fillOpacity={'0.25'} />
            <circle cx={'92'} cy={'196'} r={'6'} fill={'#a4ff1f'} fillOpacity={'0.9'} />
            <circle cx={'164'} cy={'196'} r={'4'} fill={'#a4ff1f'} fillOpacity={'0.5'} />
        </svg>
    );
};

export default VenomLogo;
