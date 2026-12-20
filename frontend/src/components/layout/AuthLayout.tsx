import type { ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { tt } from '../../i18n';
import { LangSwitch } from './LangSwitch';

interface Switch {
  prompt: string;
  to: string;
  label: string;
}

interface Props {
  title: string;
  subtitle?: string;
  wide?: boolean;
  children: ReactNode;
  /** "New here? → create account" style switch shown under the card. */
  switchTo?: Switch;
}

/** Shared frame for the Login and Setup pages: logo, one bordered card, divider + secondary action. */
export function AuthLayout({ title, subtitle, wide, children, switchTo }: Props) {
  return (
    <div className={`auth${wide ? ' auth--wide' : ''}`}>
      <header className="auth__brand">
        <span className="auth__logo" aria-hidden="true">X</span>
        <span className="auth__brand-name">XPOS</span>
        <LangSwitch tone="light" className="auth__lang" />
      </header>

      <main className="auth__main">
        <div className="card">
          <div className="auth__header">
            <h1 className="auth__title">{title}</h1>
            {subtitle && <p className="auth__subtitle">{subtitle}</p>}
          </div>
          {children}
        </div>

        {switchTo && (
          <div className="auth__switch">
            <div className="divider"><span>{switchTo.prompt}</span></div>
            <Link className="btn btn--secondary btn--block" to={switchTo.to}>{switchTo.label}</Link>
          </div>
        )}
      </main>

      <footer className="auth__legal">© {new Date().getFullYear()} {tt("XPOS — نظام نقاط البيع")}</footer>
    </div>
  );
}
