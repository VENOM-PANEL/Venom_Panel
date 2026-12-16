import tw from 'twin.macro';
import { createGlobalStyle } from 'styled-components/macro';
// @ts-expect-error untyped font file
import inter from '@fontsource-variable/inter/files/inter-latin-wght-normal.woff2';
// @ts-expect-error untyped font file
import grotesk from '@fontsource-variable/space-grotesk/files/space-grotesk-latin-wght-normal.woff2';

export default createGlobalStyle`
    @font-face {
        font-family: 'Inter Variable';
        font-style: normal;
        font-display: swap;
        font-weight: 100 900;
        src: url(${inter}) format('woff2-variations');
        unicode-range: U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD;
    }

    @font-face {
        font-family: 'Space Grotesk Variable';
        font-style: normal;
        font-display: swap;
        font-weight: 300 700;
        src: url(${grotesk}) format('woff2-variations');
        unicode-range: U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD;
    }

    html {
        -webkit-font-smoothing: antialiased;
        -moz-osx-font-smoothing: grayscale;
        text-rendering: optimizeLegibility;
    }

    body {
        ${tw`font-sans text-neutral-200`};
        letter-spacing: 0.005em;
        min-height: 100vh;
        background-color: #080d0b;
        background-image:
            linear-gradient(rgba(140, 230, 0, 0.022) 1px, transparent 1px),
            linear-gradient(90deg, rgba(140, 230, 0, 0.022) 1px, transparent 1px),
            radial-gradient(1100px 620px at 8% -12%, rgba(140, 230, 0, 0.13), transparent 60%),
            radial-gradient(900px 520px at 102% -6%, rgba(140, 230, 0, 0.07), transparent 58%),
            radial-gradient(1200px 800px at 50% 120%, rgba(140, 230, 0, 0.05), transparent 70%);
        background-size: 48px 48px, 48px 48px, auto, auto, auto;
        background-attachment: fixed;
    }

    /* Venom technical surface primitives ---------------------------------- */
    .venom-clip {
        clip-path: polygon(0 0, calc(100% - 18px) 0, 100% 18px, 100% 100%, 0 100%);
    }

    .venom-clip-sm {
        clip-path: polygon(0 0, calc(100% - 8px) 0, 100% 8px, 100% 100%, 0 100%);
    }

    .venom-panel {
        position: relative;
        border: 1px solid rgba(255, 255, 255, 0.06);
        background:
            linear-gradient(180deg, rgba(17, 24, 21, 0.9) 0%, rgba(8, 13, 11, 0.92) 100%);
        box-shadow: 0 1px 0 rgba(255, 255, 255, 0.03) inset, 0 24px 48px -34px rgba(0, 0, 0, 0.95);
    }

    .venom-panel::after {
        content: '';
        position: absolute;
        top: -1px;
        right: -1px;
        width: 14px;
        height: 14px;
        border-top: 1px solid rgba(140, 230, 0, 0.55);
        border-right: 1px solid rgba(140, 230, 0, 0.55);
        pointer-events: none;
    }

    .venom-label {
        font-size: 9px;
        font-weight: 700;
        letter-spacing: 0.28em;
        text-transform: uppercase;
        color: #5b6b60;
    }

    .venom-rule {
        height: 1px;
        background: linear-gradient(90deg, rgba(140, 230, 0, 0.45), rgba(255, 255, 255, 0.06) 30%, transparent);
    }

    .venom-number {
        font-family: 'JetBrains Mono', ui-monospace, SFMono-Regular, Menlo, monospace;
        font-variant-numeric: tabular-nums;
    }

    .mobile-rail-link {
        display: flex;
        align-items: center;
        justify-content: center;
        width: 2.25rem;
        height: 2.25rem;
        color: #7c8d81;
        text-decoration: none;
        border: 1px solid transparent;
        transition: color 150ms ease, background-color 150ms ease, border-color 150ms ease;
    }

    .mobile-rail-link:hover,
    .mobile-rail-link.active {
        color: #bdff54;
        background: rgba(140, 230, 0, 0.08);
        border-color: rgba(140, 230, 0, 0.25);
    }

    h1, h2, h3, h4, h5, h6 {
        ${tw`font-medium tracking-tight font-header`};
    }

    p {
        ${tw`text-neutral-300 leading-snug font-sans`};
    }

    form {
        ${tw`m-0`};
    }

    textarea, select, input, button, button:focus, button:focus-visible {
        ${tw`outline-none`};
    }

    ::selection {
        background: #8ce600;
        color: #040706;
    }

    a:focus-visible,
    button:focus-visible {
        outline: 2px solid rgba(140, 230, 0, 0.55);
        outline-offset: 2px;
        border-radius: 4px;
    }

    input[type=number]::-webkit-outer-spin-button,
    input[type=number]::-webkit-inner-spin-button {
        -webkit-appearance: none !important;
        margin: 0;
    }

    input[type=number] {
        -moz-appearance: textfield !important;
    }

    code, pre, kbd, samp {
        ${tw`font-mono`};
    }

    /* Scroll Bar Style */
    ::-webkit-scrollbar {
        background: transparent;
        width: 14px;
        height: 14px;
    }

    ::-webkit-scrollbar-thumb {
        background: #1c2a22;
        border: 3px solid #080d0b;
        border-radius: 999px;
        background-clip: padding-box;
        transition: background-color 150ms linear;
    }

    ::-webkit-scrollbar-thumb:hover {
        background: #8ce600;
        border: 3px solid #080d0b;
        background-clip: padding-box;
    }

    ::-webkit-scrollbar-track-piece {
        margin: 4px 0;
    }

    ::-webkit-scrollbar-corner {
        background: transparent;
    }
`;
