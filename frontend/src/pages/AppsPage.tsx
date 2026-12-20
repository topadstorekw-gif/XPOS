import { Link } from 'react-router-dom';
import { can } from '../auth/RequireAuth';
import { getSession } from '../auth/session';
import { AppHeader } from '../components/layout/AppHeader';
import { APPS } from '../lib/appModules';
import { useBalancedColumns } from '../lib/balancedGrid';
import { tt } from '../i18n';



export function AppsPage() {
  const session = getSession();
  const apps = APPS.filter((a) => a.permission.split('|').some((p) => can(p)));
  // Columns chosen so the last row has the fewest gaps; a short last row is centred.
  const { ref, cols } = useBalancedColumns<HTMLElement>(apps.length);

  return (
    <div className="app">
      <AppHeader />
      <main className="launcher">
        <h1 className="launcher__hello">{tt("مرحباً،")} {session?.user.name}</h1>
        {apps.length ? (
          <nav ref={ref} className="launcher__grid" style={{ ['--cols' as string]: cols }} aria-label={tt("التطبيقات")}>
            {apps.map((a) => (
              <Link key={a.to} to={a.to} className="tile">
                <span className="tile__icon" style={{ background: a.color }}>{a.icon}</span>
                <span className="tile__label">{a.label}</span>
              </Link>
            ))}
          </nav>
        ) : (
          <p className="launcher__empty">{tt("لا توجد تطبيقات متاحة لصلاحياتك. تواصل مع مدير النظام.")}</p>
        )}
      </main>
    </div>
  );
}
