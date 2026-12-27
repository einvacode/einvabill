// Shared design tokens (shadcn/ui shape) for the admin shell and the landing page.
module.exports = {
  fontFamily: { sans: ['"Plus Jakarta Sans"', 'ui-sans-serif', 'system-ui', 'sans-serif'] },
  colors: {
    background: '#F8FAFC',
    foreground: '#0F172A',
    card: '#FFFFFF',
    border: '#E2E8F0',
    input: '#E2E8F0',
    ring: '#2563EB',
    primary: { DEFAULT: '#2563EB', foreground: '#FFFFFF', deep: '#1D4ED8', soft: '#EFF6FF' },
    muted: { DEFAULT: '#F1F5F9', foreground: '#64748B' },
    accent: { DEFAULT: '#D97706', foreground: '#FFFFFF', soft: '#FFFBEB', ink: '#B45309' },
    signal: { DEFAULT: '#059669', soft: '#ECFDF5' },
    danger: { DEFAULT: '#DC2626', soft: '#FEF2F2' },
    wa: { DEFAULT: '#16A34A', hover: '#15803D' },
  },
  borderRadius: { lg: '0.75rem', md: '0.5rem', sm: '0.375rem' },
  boxShadow: {
    card: '0 1px 2px 0 rgba(15,23,42,.05)',
    lift: '0 12px 28px -12px rgba(37,99,235,.22)',
  },
};
