import type { ReactNode } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { authApi } from '../../api/auth';
import { clearSession, getSession } from '../../auth/session';
import { NotificationBell } from './NotificationBell';
import { LangSwitch } from './LangSwitch';
import { tt } from '../../i18n';

/** Dark top bar (Amazon-style nav) for signed-in screens. */
export function AppHeader({ title, back }: { title?: string; back?: ReactNode }) {
  const navigate = useNavigate();
  const session = getSession();

  async function logout() {
    try { await authApi.logout(); } catch { /* token may already be invalid */ }
    clearSession();
    navigate('/login', { replace: true });
  }

  return (
    <header className="appbar">
      <div className="appbar__start">
        {back}
        <Link to="/apps" className="appbar__brand" aria-label={tt("XPOS — الرئيسية")}>
          <span className="appbar__logo" aria-hidden="true">X</span>
          <span className="appbar__name">XPOS</span>
        </Link>
        {title && <span className="appbar__title">{title}</span>}
      </div>
      <div className="appbar__end">
        <LangSwitch />
        <NotificationBell />
        <div className="appbar__user">
          <span className="appbar__user-name">{session?.user.name}</span>
          <span className="appbar__user-meta">{session?.branch?.name ?? (session?.all_branches ? tt("كل الأفرع") : '')} · {session?.role.name}</span>
        </div>
        <button type="button" className="appbar__btn" onClick={logout}>{tt("خروج")}</button>
      </div>
    </header>
  );
}
