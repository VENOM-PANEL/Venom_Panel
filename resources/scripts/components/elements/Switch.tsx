import React, { useMemo } from 'react';
import styled from 'styled-components/macro';
import { v4 } from 'uuid';
import tw from 'twin.macro';
import Label from '@/components/elements/Label';
import Input from '@/components/elements/Input';

const ToggleContainer = styled.div`
    ${tw`relative select-none w-12 leading-normal`};

    & > input[type='checkbox'] {
        ${tw`hidden`};

        &:checked + label {
            ${tw`border-venom-500/60 bg-venom-500/25`};
            box-shadow: inset 0 0 12px rgba(140, 230, 0, 0.18);
        }

        &:checked + label:before {
            right: 0.25rem;
            ${tw`bg-venom-400 border-venom-400`};
            box-shadow: 0 0 8px rgba(140, 230, 0, 0.6);
        }
    }

    & > label {
        ${tw`relative mb-0 block overflow-hidden cursor-pointer bg-black/50 border border-white/20 h-6`};
        transition: all 75ms linear;

        &::before {
            ${tw`absolute block bg-neutral-500 border border-white/10 h-4 w-4`};
            top: 0.21875rem;
            right: calc(50% + 0.125rem);
            //width: 1.25rem;
            //height: 1.25rem;
            content: '';
            transition: all 75ms ease-in;
        }
    }
`;

export interface SwitchProps {
    name: string;
    label?: string;
    description?: string;
    defaultChecked?: boolean;
    readOnly?: boolean;
    onChange?: (e: React.ChangeEvent<HTMLInputElement>) => void;
    children?: React.ReactNode;
}

const Switch = ({ name, label, description, defaultChecked, readOnly, onChange, children }: SwitchProps) => {
    const uuid = useMemo(() => v4(), []);

    return (
        <div css={tw`flex items-center`}>
            <ToggleContainer css={tw`flex-none`}>
                {children || (
                    <Input
                        id={uuid}
                        name={name}
                        type={'checkbox'}
                        onChange={(e) => onChange && onChange(e)}
                        defaultChecked={defaultChecked}
                        disabled={readOnly}
                    />
                )}
                <Label htmlFor={uuid} />
            </ToggleContainer>
            {(label || description) && (
                <div css={tw`ml-4 w-full`}>
                    {label && (
                        <Label css={[tw`cursor-pointer`, !!description && tw`mb-0`]} htmlFor={uuid}>
                            {label}
                        </Label>
                    )}
                    {description && <p className={'mt-1.5 text-xs text-neutral-500'}>{description}</p>}
                </div>
            )}
        </div>
    );
};

export default Switch;
