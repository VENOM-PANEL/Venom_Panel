import styled, { css } from 'styled-components/macro';
import tw from 'twin.macro';

interface Props {
    hideDropdownArrow?: boolean;
}

const Select = styled.select<Props>`
    ${tw`block w-full appearance-none py-2.5 pl-3 pr-8 text-sm transition-colors duration-150 ease-linear`};
    background: rgba(4, 8, 6, 0.72);
    border: 1px solid rgba(255, 255, 255, 0.09);
    border-radius: 2px;
    color: #e9f1e7;

    &,
    &:hover:not(:disabled),
    &:focus {
        ${tw`outline-none`};
    }

    -webkit-appearance: none;
    -moz-appearance: none;
    background-size: 1rem;
    background-repeat: no-repeat;
    background-position-x: calc(100% - 0.75rem);
    background-position-y: center;

    &::-ms-expand {
        display: none;
    }

    &:hover:not(:disabled) {
        border-color: rgba(255, 255, 255, 0.16);
    }

    &:focus {
        border-color: rgba(140, 230, 0, 0.65);
        box-shadow: 0 0 0 1px rgba(140, 230, 0, 0.25);
    }

    &:disabled {
        ${tw`opacity-60`};
    }

    option {
        background: #0d1411;
        color: #e9f1e7;
    }

    ${(props) =>
        !props.hideDropdownArrow &&
        css`
            background-image: url("data:image/svg+xml;charset=UTF-8,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20'%3e%3cpath fill='%238CE600' d='M9.293 12.95l.707.707L15.657 8l-1.414-1.414L10 10.828 5.757 6.586 4.343 8z'/%3e%3c/svg%3e ");
        `};
`;

export default Select;
