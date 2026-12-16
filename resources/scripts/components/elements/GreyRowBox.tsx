import styled from 'styled-components/macro';
import tw from 'twin.macro';

export default styled.div<{ $hoverable?: boolean }>`
    ${tw`relative flex overflow-hidden border border-white/[0.06] bg-[#08110c] p-4 text-neutral-200 no-underline transition-all duration-150`};
    clip-path: polygon(0 0, calc(100% - 10px) 0, 100% 10px, 100% 100%, 0 100%);

    &::before {
        content: '';
        position: absolute;
        left: 0;
        top: 0;
        bottom: 0;
        width: 2px;
        background: rgba(140, 230, 0, 0.35);
    }

    ${(props) => props.$hoverable !== false && tw`hover:border-venom-500/30 hover:bg-venom-500/[0.035]`};

    & .icon {
        ${tw`flex h-12 w-12 flex-shrink-0 items-center justify-center border border-white/[0.06] bg-black/30 text-venom-300`};
    }
`;
