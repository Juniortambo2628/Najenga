/**
 * Najenga's theme for the OKJT kit (@okjt/ui): the colours and fonts of the
 * public pages, and the dashboard's own dark colours (theme.dashboard). src/okjt-theme.css is generated
 * from it before every `npm run dev` and `npm run build` (or: npm run theme).
 * The values are the ones Najenga's public pages already used.
 */
export default {
  theme: {
    // The public pages are light, with Najenga's own dark mode (theme.dark,
    // below): it shows on devices set to dark, and visitors can switch with
    // the toggle in the top bar. Either way each mode declares `only`, so
    // browsers that darken pages themselves (Safari's Adaptive Dark Mode,
    // Chrome's Auto Dark Mode) show Najenga's colours, not their own. The
    // dashboard keeps its own dark colours (theme.dashboard) in both modes.
    colorScheme: 'light',
    colors: {
      ink: '#1A1514',
      inkDeep: '#140F0E',
      body: '#3A2F2C',
      soft: '#5E5450',
      muted: '#8A7B72',
      faint: '#A8998F',
      accent: '#B3122E',
      accentStrong: '#8B0000',
      accentDark: '#6E0A1E',
      accentSoft: '#D4A7A0',
      line: '#E2D9D2',
      lineStrong: '#D8CEC7',
      tint: '#F4F1EE',
      paper: '#FBF9F7',
      paperWarm: '#F4EEEA',
      positive: '#5B8A5B',
      positiveDark: '#3F6B3F',
      tone: 'stone',
    },
    // The public pages in dark mode: the dashboard's near-black and greys,
    // with opaque cards, and the brand red lightened so it reads as text on
    // the dark page (#F4566E: 6.0:1 on the page, 5.4:1 on cards). Buttons
    // turn light with dark words, as the white ones do on photos.
    dark: {
      colors: {
        ink: '#ffffff',
        inkDeep: '#000000',
        body: '#e5e7eb',
        soft: '#b4b8bf',
        muted: '#9ca3af',
        faint: '#8a8f98',
        accent: '#F4566E',
        accentStrong: '#fb7185',
        accentDark: '#fda4af',
        accentSoft: '#E8A9B2',
        line: '#26282b',
        lineStrong: '#34373b',
        tint: '#141516',
        paper: '#0b0c0d',
        paperWarm: '#101112',
        surface: '#17181a',
        contrast: '#ffffff',
        positive: '#34d399',
        positiveDark: '#6ee7b7',
        fill: '#F4F1EE',
        fillHover: '#ffffff',
        onInk: '#1A1514',
        panel: '#050506',
        // Tailwind's stone, dark to light.
        tone: {
          50: 'oklch(14.7% 0.004 49.25)',
          100: 'oklch(21.6% 0.006 56.043)',
          200: 'oklch(26.8% 0.007 34.298)',
          300: 'oklch(37.4% 0.01 67.558)',
          400: 'oklch(44.4% 0.011 73.639)',
          500: 'oklch(55.3% 0.013 58.071)',
          600: 'oklch(70.9% 0.01 56.259)',
          700: 'oklch(86.9% 0.005 56.366)',
          800: 'oklch(92.3% 0.003 48.717)',
          900: 'oklch(97% 0.001 106.424)',
          950: 'oklch(98.5% 0.001 106.423)',
        },
      },
    },
    // The dashboard is dark: the values its Tailwind 3 pages wrote by hand
    // (#0b0c0d page, #141516 panels, white text at falling strengths, the
    // brand reds), as the kit's tokens.
    dashboard: {
      colorScheme: 'dark',
      colors: {
        ink: '#ffffff',
        inkDeep: '#000000',
        body: '#e5e7eb',
        soft: '#9ca3af',
        muted: '#8a8b8c',
        faint: '#6b7280',
        accent: '#DC143C',
        accentStrong: '#fb7185',
        accentDark: '#fda4af',
        accentSoft: '#fecdd3',
        line: 'rgb(255 255 255 / 0.08)',
        lineStrong: 'rgb(255 255 255 / 0.12)',
        tint: 'rgb(255 255 255 / 0.05)',
        paper: '#0b0c0d',
        paperWarm: '#101112',
        // Najenga's panels: #141516 at 90% (the .panel class).
        surface: 'rgb(20 21 22 / 0.9)',
        contrast: '#ffffff',
        // Solid buttons: Najenga's deep red.
        action: '#8B0000',
        positive: '#34d399',
        positiveDark: '#6ee7b7',
        // What these resolved to before the public pages had a dark mode, so
        // the dark mode's values don't reach the dashboard.
        fill: 'var(--color-ink)',
        fillHover: 'var(--color-body)',
        onInk: '#ffffff',
        panel: 'var(--color-ink)',
        // White at rising strengths, as Najenga's pages write it: hovers
        // white/4, borders white/8 and /12, text white/40 to white.
        tone: {
          50: 'rgb(255 255 255 / 0.04)',
          100: 'rgb(255 255 255 / 0.08)',
          200: 'rgb(255 255 255 / 0.12)',
          300: 'rgb(255 255 255 / 0.2)',
          400: 'rgb(255 255 255 / 0.4)',
          500: 'rgb(255 255 255 / 0.5)',
          600: 'rgb(255 255 255 / 0.6)',
          700: 'rgb(255 255 255 / 0.75)',
          800: 'rgb(255 255 255 / 0.85)',
          900: 'rgb(255 255 255 / 0.95)',
          950: '#ffffff',
        },
      },
    },
    fonts: {
      sans: "'Figtree', ui-sans-serif, system-ui, sans-serif",
      display: "'Manrope', 'Figtree', ui-sans-serif, system-ui, sans-serif",
    },
  },
};
