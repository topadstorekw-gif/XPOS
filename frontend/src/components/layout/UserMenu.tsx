import { useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { authApi } from '../../api/auth';
import { clearSession, getSession } from '../../auth/session';
import { Icon } from '../ui/Icon';
import { LangSwitch } from './LangSwitch';
import { ThemeSwitch } from './ThemeSwitch';
import { tt } from '../../i18n';

/** Who is signed in + appearance, language and sign out. */
export function UserMenu() {
  const navigate = useNavigate();
  const session = getSession();
  const [open, setOpen] = useState(false);
  const box = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!open) return;
    const onDown = (e: MouseEvent) => { if (!box.current?.contains(e.target as Node)) setOpen(false); };
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && setOpen(false);
    document.addEventListener('mousedown', onDown);
    window.addEventListener('keydown', onKey);
    return () => { document.removeEventListener('mousedown', onDown); window.removeEventListener('keydown', onKey); };
  }, [open]);

  async function logout() {
    try { await authApi.logout(); } catch { /* token may already be invalid */ }
    clearSession();
    navigate('/login', { replace: true });
  }

  const name = session?.user.name ?? '';
  const branch = session?.branch?.name ?? (session?.all_branches ? tt("كل الأفرع") : '');
  return (
    <div className="usermenu" ref={box}>
      <button type="button" className="usermenu__btn" aria-expanded={open} aria-label={tt("حسابي: {0}", name)} onClick={() => setOpen(!open)}>
        <span className="usermenu__av" aria-hidden="true">{name.trim().charAt(0) || '؟'}</span>
        <span className="usermenu__who"><b>{name}</b><small>{session?.role.name}</small></span>
      </button>
      {open && (
        <div className="usermenu__panel" role="dialog" aria-label={tt("حسابي")}>
          <div className="usermenu__head">
            <b>{name}</b>
            <span>{[session?.role.name, branch].filter(Boolean).join(' · ')}</span>
          </div>
          <div className="usermenu__block"><span className="usermenu__label">{tt("المظهر")}</span><ThemeSwitch /></div>
          <div className="usermenu__block usermenu__block--row"><span className="usermenu__label">{tt("اللغة")}</span><LangSwitch tone="light" /></div>
          <button type="button" className="btn btn--secondary btn--block" onClick={logout}><Icon name="out" size={18} />{tt("تسجيل الخروج")}</button>
        </div>
      )}
    </div>
  );
}
