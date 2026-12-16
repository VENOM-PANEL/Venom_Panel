import * as React from 'react';
import tw from 'twin.macro';
import styled from 'styled-components/macro';

export type FlashMessageType = 'success' | 'info' | 'warning' | 'error';

interface Props {
    title?: string;
    children: string;
    type?: FlashMessageType;
}

const getBackground = (type?: FlashMessageType): string => {
    switch (type) {
        case 'error':
            return 'bg-red-500 text-neutral-950';
        case 'info':
            return 'bg-venom-500 text-neutral-950';
        case 'success':
            return 'bg-green-500 text-neutral-950';
        case 'warning':
            return 'bg-yellow-500 text-neutral-950';
        default:
            return 'bg-white/10 text-white';
    }
};

const getBorder = (type?: FlashMessageType): string => {
    switch (type) {
        case 'error':
            return 'border-red-500/40 bg-red-500/[0.07] text-red-100';
        case 'info':
            return 'border-venom-500/40 bg-venom-500/[0.07] text-venom-100';
        case 'success':
            return 'border-green-500/40 bg-green-500/[0.07] text-green-100';
        case 'warning':
            return 'border-yellow-500/40 bg-yellow-500/[0.07] text-yellow-100';
        default:
            return 'border-white/10 bg-white/[0.04] text-white';
    }
};

const Container = styled.div<{ $type?: FlashMessageType }>`
    ${tw`relative flex w-full items-center gap-3 border px-4 py-3 text-sm leading-normal`};
    ${tw`lg:inline-flex`};
`;

const MessageBox = ({ title, children, type }: Props) => (
    <Container className={getBorder(type)} $type={type} role={'alert'}>
        <span
            className={`absolute inset-y-0 left-0 w-0.5 ${
                type === 'error'
                    ? 'bg-red-500'
                    : type === 'warning'
                    ? 'bg-yellow-500'
                    : type === 'success'
                    ? 'bg-green-500'
                    : 'bg-venom-500'
            }`}
        />
        {title && (
            <span
                className={`title flex flex-shrink-0 items-center px-2 py-1 text-[9px] font-bold uppercase tracking-[0.18em] leading-none ${getBackground(
                    type
                )}`}
            >
                {title}
            </span>
        )}
        <span css={tw`mr-2 flex-auto text-left`}>{children}</span>
    </Container>
);
MessageBox.displayName = 'MessageBox';

export default MessageBox;
