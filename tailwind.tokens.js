// Shared design tokens (shadcn/ui shape) for the admin shell and the landing page.
module.exports = {
  fontFamily: { sans: ['"Plus Jakarta Sans"', 'ui-sans-serif', 'system-ui', 'sans-serif'] },
  colors: {
    background: '#FAFAFA',
    foreground: '#09090B',
    card: '#FFFFFF',
    border: '#E4E4E7',
    input: '#E4E4E7',
    ring: '#18181B',
    primary: { DEFAULT: '#18181B', foreground: '#FAFAFA', deep: '#27272A', soft: '#F4F4F5' },
    muted: { DEFAULT: '#F4F4F5', foreground: '#71717A' },
    accent: { DEFAULT: '#D97706', foreground: '#FFFFFF', soft: '#FFFBEB', ink: '#92400E' },
    signal: { DEFAULT: '#15803D', soft: '#F0FDF4' },
    danger: { DEFAULT: '#DC2626', soft: '#FEF2F2' },
    wa: { DEFAULT: '#16A34A', hover: '#15803D' },
  },
  borderRadius: { lg: '0.75rem', md: '0.5rem', sm: '0.375rem' },
  boxShadow: {
    card: '0 1px 2px 0 rgba(9,9,11,.04)',
    lift: '0 10px 26px -12px rgba(9,9,11,.16)',
  },
};
