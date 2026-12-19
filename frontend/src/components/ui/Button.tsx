import type { ButtonHTMLAttributes, ReactNode } from 'react';

interface Props extends ButtonHTMLAttributes<HTMLButtonElement> {
  variant?: 'primary' | 'secondary';
  block?: boolean;
  loading?: boolean;
  loadingText?: string;
  children: ReactNode;
}

export function Button({ variant = 'primary', block, loading = false, loadingText, disabled, children, className = '', ...rest }: Props) {
  return (
    <button
      {...rest}
      className={`btn btn--${variant}${block ? ' btn--block' : ''} ${className}`.trim()}
      disabled={disabled || loading}
      aria-busy={loading || undefined}
    >
      {loading && <span className="spinner" aria-hidden="true" />}
      {loading ? (loadingText ?? children) : children}
    </button>
  );
}
