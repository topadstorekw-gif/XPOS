import type { ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { tt } from '../../i18n';
import { Logo } from '../ui/Logo';
import { LangSwitch } from './LangSwitch';
import { ThemeSwitch } from './ThemeSwitch';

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

/** Shared frame for the Login and Setup pages: green band with the logo, the form as a paper receipt over it. */
export function AuthLayout({ title, subtitle, wide, children, switchTo }: Props) {
  return (
    <div className={`auth${wide ? ' auth--wide' : ''}`}>
      <header className="auth__brand">
        <Link to="/" className="auth__logo" aria-label="XPOS"><Logo size={40} /></Link>
        <LangSwitch />
      </header>

      <main className="auth__main">
        <div className="auth__paper">
          <div className="auth__card">
            <div className="auth__header">
              <h1 className="auth__title">{title}</h1>
              {subtitle && <p className="auth__subtitle">{subtitle}</p>}
            </div>
            {children}
          </div>
          <div className="auth__zig" aria-hidden="true" />
        </div>

        {switchTo && (
          <div className="auth__switch">
            <div className="divider"><span>{switchTo.prompt}</span></div>
            <Link className="btn btn--secondary btn--block" to={switchTo.to}>{switchTo.label}</Link>
          </div>
        )}
      </main>

      <footer className="auth__legal"><ThemeSwitch /><span>© {new Date().getFullYear()} {tt("XPOS — نظام نقاط البيع")}</span></footer>
    </div>
  );
}
