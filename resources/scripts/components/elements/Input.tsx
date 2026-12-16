import styled, { css } from 'styled-components/macro';
import tw from 'twin.macro';

export interface Props {
    isLight?: boolean;
    hasError?: boolean;
}

const light = css<Props>`
    ${tw`bg-neutral-900/60 border-white/10 text-neutral-100`};
    &:focus {
        ${tw`border-primary-400`}
    }

    &:disabled {
        ${tw`bg-neutral-900/40 border-white/5`};
    }
`;

const checkboxStyle = css<Props>`
    ${tw`inline-block flex-shrink-0 align-middle w-4 h-4 p-0 cursor-pointer appearance-none select-none border border-white/20 bg-black/40`};
    color-adjust: exact;
    background-origin: border-box;
    border-radius: 2px;
    transition: all 75ms linear, box-shadow 25ms linear;

    &:checked {
        ${tw`border-transparent bg-no-repeat bg-center`};
        background-image: url("data:image/svg+xml,%3csvg viewBox='0 0 16 16' fill='%23040706' xmlns='http://www.w3.org/2000/svg'%3e%3cpath d='M5.707 7.293a1 1 0 0 0-1.414 1.414l2 2a1 1 0 0 0 1.414 0l4-4a1 1 0 0 0-1.414-1.414L7 8.586 5.707 7.293z'/%3e%3c/svg%3e");
        background-color: #8ce600;
        background-size: 100% 100%;
    }

    &:focus {
        ${tw`outline-none`};
        box-shadow: 0 0 0 1px rgba(140, 230, 0, 0.5);
    }
`;

const inputStyle = css<Props>`
    // Reset to normal styling.
    resize: none;
    ${tw`appearance-none outline-none w-full min-w-0`};
    ${tw`px-3 py-2.5 text-sm transition-all duration-150`};
    background: rgba(4, 8, 6, 0.72);
    border: 1px solid rgba(255, 255, 255, 0.09);
    border-radius: 2px;
    color: #e9f1e7;
    box-shadow: inset 0 1px 0 rgba(0, 0, 0, 0.4);

    &::placeholder {
        color: #4c5a51;
    }

    & + .input-help {
        ${tw`mt-1 text-xs`};
        ${(props) => (props.hasError ? tw`text-red-200` : tw`text-neutral-400`)};
    }

    &:required,
    &:invalid {
        ${tw`shadow-none`};
    }

    &:hover:not(:disabled):not(:read-only) {
        border-color: rgba(255, 255, 255, 0.16);
    }

    &:not(:disabled):not(:read-only):focus {
        border-color: rgba(140, 230, 0, 0.65);
        box-shadow: 0 0 0 1px rgba(140, 230, 0, 0.25), inset 0 1px 0 rgba(0, 0, 0, 0.4);
        ${(props) => props.hasError && tw`border-red-400`};
    }

    &:disabled {
        ${tw`opacity-60`};
    }

    ${(props) => props.isLight && light};
    ${(props) => props.hasError && tw`text-red-100 border-red-500/60 hover:border-red-400`};

    option {
        background: #0d1411;
        color: #e9f1e7;
    }
`;

const Input = styled.input<Props>`
    &:not([type='checkbox']):not([type='radio']) {
        ${inputStyle};
    }

    &[type='checkbox'],
    &[type='radio'] {
        ${checkboxStyle};

        &[type='radio'] {
            ${tw`rounded-full`};
        }
    }
`;
const Textarea = styled.textarea<Props>`
    ${inputStyle}
`;

export { Textarea };
export default Input;
