import React, { useEffect } from 'react';
import ContentContainer from '@/components/elements/ContentContainer';
import { CSSTransition } from 'react-transition-group';
import tw from 'twin.macro';
import FlashMessageRender from '@/components/FlashMessageRender';

export interface PageContentBlockProps {
    title?: string;
    className?: string;
    showFlashKey?: string;
}

const PageContentBlock: React.FC<PageContentBlockProps> = ({ title, showFlashKey, className, children }) => {
    useEffect(() => {
        const site = (window as any).SiteConfiguration;
        const brand = (site && site.name) || 'Venom';
        document.title = title ? `${title} · ${brand}` : brand;
    }, [title]);

    return (
        <CSSTransition timeout={150} classNames={'fade'} appear in>
            <div className={'lg:pl-[84px]'}>
                <ContentContainer css={tw`my-5 sm:my-8`} className={className}>
                    {showFlashKey && <FlashMessageRender byKey={showFlashKey} css={tw`mb-4`} />}
                    {children}
                </ContentContainer>
                <ContentContainer css={tw`mb-6 mt-10`}>
                    <div
                        className={
                            'flex flex-col items-center justify-between gap-2 border-t border-white/[0.06] pt-5 text-[9px] font-semibold uppercase tracking-[0.22em] text-neutral-700 sm:flex-row'
                        }
                    >
                        <span className={'flex items-center gap-2'}>
                            <span
                                className={'h-1 w-1 rounded-full bg-venom-500 shadow-[0_0_8px_rgba(140,230,0,0.8)]'}
                            />
                            Venom control deck
                        </span>
                        <span>&copy; {new Date().getFullYear()} &mdash; all systems nominal</span>
                    </div>
                </ContentContainer>
            </div>
        </CSSTransition>
    );
};

export default PageContentBlock;
