import styled from 'styled-components/macro';
import tw from 'twin.macro';

const SubNavigation = styled.div`
    ${tw`w-full lg:pl-[84px] pt-4`};

    & > div {
        ${tw`mx-auto flex max-w-[1440px] items-center gap-1 overflow-x-auto px-4 sm:px-6 lg:px-8`};
    }

    & > div > a,
    & > div > div {
        ${tw`relative whitespace-nowrap px-3 py-2 text-[10px] font-semibold uppercase tracking-[0.18em] text-neutral-500 no-underline transition-colors duration-150`};
        border: 1px solid transparent;

        &:hover {
            ${tw`text-neutral-200`};
        }

        &:active,
        &.active {
            ${tw`bg-venom-500/[0.08] text-venom-300`};
            border-color: rgba(140, 230, 0, 0.25);
        }
    }
`;

export default SubNavigation;
