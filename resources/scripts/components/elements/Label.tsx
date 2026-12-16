import styled from 'styled-components/macro';
import tw from 'twin.macro';

const Label = styled.label<{ isLight?: boolean }>`
    ${tw`mb-1.5 block text-[9px] font-bold uppercase tracking-[0.22em] text-neutral-500 sm:mb-2`};
    ${(props) => props.isLight && tw`text-neutral-300`};
`;

export default Label;
