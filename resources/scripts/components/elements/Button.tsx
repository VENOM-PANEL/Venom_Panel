import React from 'react';
import styled, { css } from 'styled-components/macro';
import tw from 'twin.macro';
import Spinner from '@/components/elements/Spinner';

interface Props {
    isLoading?: boolean;
    size?: 'xsmall' | 'small' | 'large' | 'xlarge';
    color?: 'green' | 'red' | 'primary' | 'grey';
    isSecondary?: boolean;
}

const ButtonStyle = styled.button<Omit<Props, 'isLoading'>>`
    ${tw`relative inline-block border p-2 text-[11px] font-bold uppercase tracking-[0.1em] transition-all duration-150`};
    border-radius: 2px;
    clip-path: polygon(0 0, calc(100% - 7px) 0, 100% 7px, 100% 100%, 0 100%);

    &:focus-visible {
        box-shadow: inset 0 0 0 2px rgba(4, 7, 6, 0.8), 0 0 0 2px rgba(140, 230, 0, 0.4);
    }

    ${(props) =>
        ((!props.isSecondary && !props.color) || props.color === 'primary') &&
        css<Props>`
            ${(props) => !props.isSecondary && tw`bg-primary-500 border-primary-600 text-neutral-950 font-bold`};

            &:hover:not(:disabled) {
                ${tw`bg-primary-400 border-primary-500`};
                box-shadow: 0 0 26px -8px rgba(140, 230, 0, 0.85);
            }

            &:disabled {
                ${tw`opacity-60`};
            }
        `};

    ${(props) =>
        props.color === 'grey' &&
        css`
            ${tw`border-white/10 bg-white/[0.05] text-neutral-200`};

            &:hover:not(:disabled) {
                ${tw`border-white/20 bg-white/[0.09]`};
            }
        `};

    ${(props) =>
        props.color === 'green' &&
        css<Props>`
            ${tw`border-green-600 bg-green-500 text-green-50`};

            &:hover:not(:disabled) {
                ${tw`bg-green-600 border-green-700`};
            }
        `};

    ${(props) =>
        props.color === 'red' &&
        css<Props>`
            ${tw`border-red-600 bg-red-600 text-red-50`};

            &:hover:not(:disabled) {
                ${tw`bg-red-500 border-red-500`};
            }
        `};

    ${(props) => props.size === 'xsmall' && tw`px-2 py-1 text-[9px]`};
    ${(props) => (!props.size || props.size === 'small') && tw`px-3 py-1.5`};
    ${(props) => props.size === 'large' && tw`p-4 text-xs`};
    ${(props) => props.size === 'xlarge' && tw`w-full p-4 text-xs`};

    ${(props) =>
        props.isSecondary &&
        css<Props>`
            ${tw`border-white/20 bg-transparent text-neutral-300`};

            &:hover:not(:disabled) {
                ${tw`border-white/25 text-neutral-100`};
                ${(props) => props.color === 'red' && tw`bg-red-500/10 border-red-500/40 text-red-300`};
                ${(props) => props.color === 'primary' && tw`bg-primary-500/10 border-primary-500/40 text-primary-300`};
                ${(props) => props.color === 'green' && tw`bg-green-500/10 border-green-500/40 text-green-300`};
            }
        `};

    &:disabled {
        opacity: 0.55;
        cursor: default;
    }
`;

type ComponentProps = Omit<JSX.IntrinsicElements['button'], 'ref' | keyof Props> & Props;

const Button: React.FC<ComponentProps> = ({ children, isLoading, ...props }) => (
    <ButtonStyle {...props}>
        {isLoading && (
            <div css={tw`flex absolute justify-center items-center w-full h-full left-0 top-0`}>
                <Spinner size={'small'} />
            </div>
        )}
        <span css={isLoading ? tw`text-transparent` : undefined}>{children}</span>
    </ButtonStyle>
);

type LinkProps = Omit<JSX.IntrinsicElements['a'], 'ref' | keyof Props> & Props;

const LinkButton: React.FC<LinkProps> = (props) => <ButtonStyle as={'a'} {...props} />;

export { LinkButton, ButtonStyle };
export default Button;
