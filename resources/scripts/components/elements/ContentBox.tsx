import React from 'react';
import FlashMessageRender from '@/components/FlashMessageRender';
import SpinnerOverlay from '@/components/elements/SpinnerOverlay';

type Props = Readonly<
    React.DetailedHTMLProps<React.HTMLAttributes<HTMLDivElement>, HTMLDivElement> & {
        title?: string;
        borderColor?: string;
        showFlashes?: string | boolean;
        showLoadingOverlay?: boolean;
    }
>;

const ContentBox = ({ title, borderColor, showFlashes, showLoadingOverlay, children, ...props }: Props) => (
    <div {...props}>
        {title && (
            <div className={'mb-2 flex items-center gap-2.5'}>
                <span className={'h-1.5 w-1.5 bg-venom-500 shadow-[0_0_8px_rgba(140,230,0,0.8)]'} />
                <h2 className={'text-[9px] font-bold uppercase tracking-[0.26em] text-neutral-400'}>{title}</h2>
                <span className={'venom-rule flex-1'} />
            </div>
        )}
        {showFlashes && (
            <FlashMessageRender byKey={typeof showFlashes === 'string' ? showFlashes : undefined} className={'mb-4'} />
        )}
        <div
            className={'venom-panel venom-clip relative p-4 sm:p-5'}
            style={borderColor ? { borderTopColor: borderColor, borderTopWidth: 2 } : undefined}
        >
            <SpinnerOverlay visible={showLoadingOverlay || false} />
            {children}
        </div>
    </div>
);

export default ContentBox;
