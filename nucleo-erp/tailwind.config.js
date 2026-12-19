/** @type {import('tailwindcss').Config} */
module.exports = {
  content: ['./app/views/**/*.php', './app/src/**/*.php', './public/assets/js/**/*.js'],
  theme: {
    extend: {
      colors: {
        // Cor da marca configurável em Administração › Configurações (variáveis CSS geradas no layout).
        brand: {
          50: 'rgb(var(--brand-50) / <alpha-value>)',
          100: 'rgb(var(--brand-100) / <alpha-value>)',
          200: 'rgb(var(--brand-200) / <alpha-value>)',
          500: 'rgb(var(--brand-500) / <alpha-value>)',
          600: 'rgb(var(--brand-600) / <alpha-value>)',
          700: 'rgb(var(--brand-700) / <alpha-value>)',
          800: 'rgb(var(--brand-800) / <alpha-value>)',
          DEFAULT: 'rgb(var(--brand-600) / <alpha-value>)',
        },
        // Tokens semânticos de superfície e texto.
        canvas: 'rgb(var(--canvas) / <alpha-value>)',
        surface: 'rgb(var(--surface) / <alpha-value>)',
        line: 'rgb(var(--line) / <alpha-value>)',
        ink: {
          DEFAULT: 'rgb(var(--ink) / <alpha-value>)',
          soft: 'rgb(var(--ink-soft) / <alpha-value>)',
          muted: 'rgb(var(--ink-muted) / <alpha-value>)',
          faint: 'rgb(var(--ink-faint) / <alpha-value>)',
        },
        side: {
          DEFAULT: 'rgb(var(--side) / <alpha-value>)',
          hover: 'rgb(var(--side-hover) / <alpha-value>)',
          line: 'rgb(var(--side-line) / <alpha-value>)',
          ink: 'rgb(var(--side-ink) / <alpha-value>)',
          muted: 'rgb(var(--side-muted) / <alpha-value>)',
        },
        good: { DEFAULT: '#0e8a4f', soft: '#e7f6ee' },
        warn: { DEFAULT: '#b45309', soft: '#fdf3e1' },
        bad: { DEFAULT: '#c2273a', soft: '#fdecee' },
        chart: { 1: '#257de0' },
      },
      fontFamily: {
        sans: ['"Inter Variable"', 'Inter', 'ui-sans-serif', 'system-ui', '-apple-system', 'Segoe UI', 'Roboto', 'Arial', 'sans-serif'],
        mono: ['ui-monospace', 'SFMono-Regular', 'Menlo', 'Consolas', 'monospace'],
      },
      fontSize: {
        '2xs': ['0.6875rem', { lineHeight: '1rem' }],
      },
      boxShadow: {
        card: '0 1px 2px rgb(16 24 40 / 0.04), 0 1px 3px rgb(16 24 40 / 0.06)',
        pop: '0 12px 32px -8px rgb(16 24 40 / 0.22), 0 4px 8px -4px rgb(16 24 40 / 0.08)',
        focus: '0 0 0 3px rgb(var(--brand-500) / 0.25)',
      },
      borderRadius: { xl: '0.75rem', '2xl': '1rem' },
      keyframes: {
        'fade-in': { from: { opacity: '0' }, to: { opacity: '1' } },
        'rise': { from: { opacity: '0', transform: 'translateY(6px) scale(.98)' }, to: { opacity: '1', transform: 'none' } },
        'slide-in': { from: { transform: 'translateX(110%)' }, to: { transform: 'translateX(0)' } },
        'shimmer': { '100%': { transform: 'translateX(100%)' } },
      },
      animation: {
        'fade-in': 'fade-in .18s ease-out',
        'rise': 'rise .2s cubic-bezier(.2,.8,.2,1)',
        'slide-in': 'slide-in .28s cubic-bezier(.2,.8,.2,1)',
        'shimmer': 'shimmer 1.4s infinite',
      },
    },
  },
  plugins: [require('@tailwindcss/forms')],
};
