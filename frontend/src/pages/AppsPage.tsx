import { Link } from 'react-router-dom';
import { can } from '../auth/RequireAuth';
import { getSession } from '../auth/session';
import { AppHeader } from '../components/layout/AppHeader';

interface AppTile {
  to: string;
  label: string;
  permission: string;
  color: string;
  icon: React.ReactNode;
}

const PosIcon = (
  <svg viewBox="0 0 48 48" width="44" height="44" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="3" strokeLinejoin="round" strokeLinecap="round">
    <rect x="8" y="22" width="32" height="18" rx="3" />
    <path d="M14 22V10h20v12" />
    <path d="M19 15h10M15 29h4M22 29h4M29 29h4M15 34h18" />
  </svg>
);

/** Only the POS app for now. More tiles are added step by step. */
const APPS: AppTile[] = [{ to: '/pos', label: 'نقطة البيع', permission: 'sales.create', color: '#e47911', icon: PosIcon }];

export function AppsPage() {
  const session = getSession();
  const apps = APPS.filter((a) => can(a.permission));

  return (
    <div className="app">
      <AppHeader />
      <main className="launcher">
        <h1 className="launcher__hello">مرحباً، {session?.user.name}</h1>
        {apps.length ? (
          <nav className="launcher__grid" aria-label="التطبيقات">
            {apps.map((a) => (
              <Link key={a.to} to={a.to} className="tile">
                <span className="tile__icon" style={{ background: a.color }}>{a.icon}</span>
                <span className="tile__label">{a.label}</span>
              </Link>
            ))}
          </nav>
        ) : (
          <p className="launcher__empty">لا توجد تطبيقات متاحة لصلاحياتك. تواصل مع مدير النظام.</p>
        )}
      </main>
    </div>
  );
}
