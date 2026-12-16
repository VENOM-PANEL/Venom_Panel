const colors = require('tailwindcss/colors');

// Venom — graphite surfaces with an acid-green signature.
const gray = {
    50: '#f6faf5',
    100: '#e9f1e7',
    200: '#d3ded4',
    300: '#a9b8ad',
    400: '#7c8d81',
    500: '#5b6b60',
    600: '#3c4a40',
    700: '#111815',
    800: '#080d0b',
    900: '#040706',
    950: '#020403',
};

const venom = {
    50: '#f6ffe7',
    100: '#eaffc6',
    200: '#d6ff91',
    300: '#bdff54',
    400: '#a4ff1f',
    500: '#8ce600',
    600: '#6cbd00',
    700: '#529600',
    800: '#43770a',
    900: '#3a630f',
    950: '#1b3200',
};

module.exports = {
    content: [
        './resources/scripts/**/*.{js,ts,tsx}',
    ],
    theme: {
        extend: {
            fontFamily: {
                sans: ['"Inter Variable"', '"Inter"', 'system-ui', 'sans-serif'],
                header: ['"Space Grotesk Variable"', '"Space Grotesk"', '"Inter Variable"', 'system-ui', 'sans-serif'],
                mono: ['"JetBrains Mono"', 'ui-monospace', 'SFMono-Regular', 'Menlo', 'monospace'],
            },
            colors: {
                black: '#040706',
                // "primary" and "neutral" are deprecated, prefer the use of "blue" and "gray"
                // in new code.
                primary: venom,
                venom: venom,
                blue: venom,
                gray: gray,
                neutral: gray,
                cyan: venom,
                green: {
                    50: '#effef0',
                    100: '#d8ffdd',
                    200: '#b3ffbe',
                    300: '#78ff8d',
                    400: '#36f555',
                    500: '#0edc31',
                    600: '#04b424',
                    700: '#078d20',
                    800: '#0c6f1f',
                    900: '#0d5b1e',
                },
            },
            fontSize: {
                '2xs': '0.625rem',
            },
            transitionDuration: {
                250: '250ms',
            },
            borderColor: theme => ({
                default: theme('colors.neutral.600', 'currentColor'),
            }),
            boxShadow: {
                venom: '0 0 0 1px rgba(140, 230, 0, 0.25), 0 10px 40px -12px rgba(140, 230, 0, 0.35)',
                panel: '0 1px 0 rgba(255, 255, 255, 0.04) inset, 0 18px 40px -24px rgba(0, 0, 0, 0.9)',
            },
            borderRadius: {
                xl2: '1.125rem',
            },
        },
    },
    plugins: [
        require('@tailwindcss/line-clamp'),
        require('@tailwindcss/forms')({
            strategy: 'class',
        }),
    ]
};
