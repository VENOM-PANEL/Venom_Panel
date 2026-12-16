import React, { forwardRef } from 'react';
import { Form } from 'formik';
import tw from 'twin.macro';
import FlashMessageRender from '@/components/FlashMessageRender';
import VenomLogo from '@/components/elements/VenomLogo';

type Props = React.DetailedHTMLProps<React.FormHTMLAttributes<HTMLFormElement>, HTMLFormElement> & {
    title?: string;
};

const features = [
    'Real-time console, resource graphs & power controls',
    'Built-in file manager, schedules and database access',
    'Subusers, API keys, backups and sFTP in one place',
];

export default forwardRef<HTMLFormElement, Props>(({ title, children, ...props }, ref) => {
    // Strip the styled-components `css` prop so the form layout stays vertical.
    const { css: _css, ...formProps } = props as Props & { css?: unknown };

    return (
        <div className={'w-full max-w-[1000px] mx-auto px-4'}>
            <div
                className={'venom-panel grid overflow-hidden md:grid-cols-2'}
                style={{
                    clipPath: 'polygon(0 0, calc(100% - 22px) 0, 100% 22px, 100% 100%, 0 100%)',
                }}
            >
                <div
                    className={'relative hidden md:flex flex-col justify-between border-r border-white/[0.06] p-10'}
                    style={{
                        backgroundImage:
                            'radial-gradient(620px 320px at 15% 0%, rgba(140, 230, 0, 0.16), transparent 65%), linear-gradient(160deg, rgba(140, 230, 0, 0.05), transparent 65%)',
                    }}
                >
                    <div>
                        <div className={'flex items-center gap-3'}>
                            <VenomLogo className={'w-12 h-12'} />
                            <span
                                className={'font-header text-2xl font-semibold uppercase text-neutral-100'}
                                style={{ letterSpacing: '0.24em' }}
                            >
                                Venom
                            </span>
                        </div>
                        <p className={'mt-2 font-mono text-[9px] uppercase tracking-[0.28em] text-venom-500/80'}>
                            access terminal / v1
                        </p>
                        <p className={'mt-6 text-sm leading-relaxed text-neutral-400'}>
                            The next-generation game server control panel. Fast, secure and built for people who
                            actually run servers.
                        </p>
                    </div>
                    <ul className={'mt-10 space-y-3'}>
                        {features.map((feature) => (
                            <li key={feature} className={'flex items-start gap-3 text-sm text-neutral-300'}>
                                <span
                                    className={'mt-1.5 inline-block h-1.5 w-1.5 flex-shrink-0'}
                                    style={{ background: '#8ce600', boxShadow: '0 0 10px rgba(140, 230, 0, 0.9)' }}
                                />
                                {feature}
                            </li>
                        ))}
                    </ul>
                    <p className={'mt-10 text-[9px] font-bold uppercase tracking-[0.24em] text-neutral-600'}>
                        Venom control deck
                    </p>
                </div>
                <div className={'p-7 sm:p-10'}>
                    <div className={'mb-5 flex items-center gap-2.5 md:hidden'}>
                        <VenomLogo className={'w-9 h-9'} />
                        <span
                            className={'font-header text-xl font-semibold uppercase text-neutral-100'}
                            style={{ letterSpacing: '0.24em' }}
                        >
                            Venom
                        </span>
                    </div>
                    <div className={'mb-5 flex items-center gap-2'}>
                        <span className={'h-1.5 w-1.5 bg-venom-500 shadow-[0_0_8px_rgba(140,230,0,0.9)]'} />
                        <span className={'text-[9px] font-bold uppercase tracking-[0.24em] text-neutral-500'}>
                            operator sign-in
                        </span>
                    </div>
                    {title && <h2 className={'mb-6 font-header text-2xl text-neutral-100'}>{title}</h2>}
                    <FlashMessageRender css={tw`mb-4`} />
                    <Form {...formProps} ref={ref}>
                        {children}
                    </Form>
                </div>
            </div>
            <p css={tw`text-center text-neutral-500 text-xs mt-5`}>
                &copy; {new Date().getFullYear()}&nbsp;
                <a
                    rel={'noopener nofollow noreferrer'}
                    href={'/'}
                    css={tw`no-underline text-neutral-500 hover:text-primary-300 transition-colors duration-150`}
                >
                    Venom Panel
                </a>
                &nbsp;&mdash; secure server management
            </p>
        </div>
    );
});
