import type { ReactNode } from 'react';

interface Props {
  title: string;
  subtitle?: string;
  wide?: boolean;
  children: ReactNode;
  footer?: ReactNode;
}

/** Shared frame for the Login and Setup pages. */
export function AuthLayout({ title, subtitle, wide, children, footer }: Props) {
  return (
    <div className={`auth${wide ? ' auth--wide' : ''}`}>
      <header className="auth__brand">
        <span className="auth__logo" aria-hidden="true">X</span>
        <span className="auth__brand-name">XPOS</span>
      </header>

      <main className="auth__main">
        <div className="auth__header">
          <h1 className="auth__title">{title}</h1>
          {subtitle && <p className="auth__subtitle">{subtitle}</p>}
        </div>
        {children}
        {footer && <div className="auth__footer">{footer}</div>}
      </main>
    </div>
  );
}
