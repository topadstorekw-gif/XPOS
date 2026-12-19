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

const SalesIcon = (
  <svg viewBox="0 0 48 48" width="44" height="44" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="3" strokeLinejoin="round" strokeLinecap="round">
    <path d="M12 6h24v36l-4-3-4 3-4-3-4 3-4-3-4 3z" />
    <path d="M18 15h12M18 22h12M18 29h7" />
  </svg>
);

const CustomersIcon = (
  <svg viewBox="0 0 48 48" width="44" height="44" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="3" strokeLinejoin="round" strokeLinecap="round">
    <circle cx="19" cy="16" r="7" />
    <path d="M6 40c0-7.5 5.8-12 13-12s13 4.5 13 12" />
    <path d="M31 10.5a7 7 0 0 1 0 11M35 28.5c4.3 1.6 7 5.3 7 11.5" />
  </svg>
);

const ProductsIcon = (
  <svg viewBox="0 0 48 48" width="44" height="44" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="3" strokeLinejoin="round" strokeLinecap="round">
    <path d="M24 5 41 14v20L24 43 7 34V14z" />
    <path d="M7 14l17 9 17-9M24 23v20" />
  </svg>
);

const SuppliersIcon = (
  <svg viewBox="0 0 48 48" width="44" height="44" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="3" strokeLinejoin="round" strokeLinecap="round">
    <path d="M4 12h24v20H4zM28 19h8l7 7v6H28z" />
    <circle cx="12" cy="36" r="4" /><circle cx="35" cy="36" r="4" />
  </svg>
);

const PurchasesIcon = (
  <svg viewBox="0 0 48 48" width="44" height="44" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="3" strokeLinejoin="round" strokeLinecap="round">
    <path d="M5 8h6l5 22h22l4-15H14" />
    <circle cx="19" cy="38" r="3" /><circle cx="35" cy="38" r="3" />
    <path d="M27 14v10M22 19l5 5 5-5" />
  </svg>
);

const svg = (d: React.ReactNode) => (
  <svg viewBox="0 0 48 48" width="44" height="44" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="3" strokeLinejoin="round" strokeLinecap="round">{d}</svg>
);
const BranchesIcon = svg(<><path d="M6 20 24 8l18 12" /><path d="M10 18v22h28V18" /><path d="M20 40V28h8v12" /></>);
const UsersIcon = svg(<><circle cx="18" cy="16" r="6" /><path d="M6 38c0-6.6 5.4-11 12-11 3 0 5.8.9 7.9 2.5" /><path d="M36 26l7 3v6c0 4-3 6.5-7 8-4-1.5-7-4-7-8v-6z" /></>);
const ReportsIcon = svg(<><path d="M8 40V8" /><path d="M8 40h32" /><rect x="14" y="24" width="6" height="12" /><rect x="24" y="16" width="6" height="20" /><rect x="34" y="10" width="6" height="26" /></>);
const LicenseIcon = svg(<><circle cx="16" cy="24" r="8" /><path d="M24 24h18v6M36 24v5" /><path d="M14 22h4" /></>);

/** Apps are added step by step; each tile shows only with its permission. */
const APPS: AppTile[] = [
  { to: '/pos', label: 'نقطة البيع', permission: 'sales.create', color: '#e47911', icon: PosIcon },
  { to: '/sales', label: 'المبيعات', permission: 'sales.view', color: '#007185', icon: SalesIcon },
  { to: '/products', label: 'المنتجات', permission: 'products.view', color: '#067d62', icon: ProductsIcon },
  { to: '/customers', label: 'العملاء', permission: 'customers.view', color: '#5a3e9b', icon: CustomersIcon },
  { to: '/suppliers', label: 'الموردين', permission: 'suppliers.view', color: '#8c4b00', icon: SuppliersIcon },
  { to: '/purchases', label: 'المشتريات', permission: 'purchases.view', color: '#b12704', icon: PurchasesIcon },
  { to: '/branches', label: 'الفروع', permission: 'branches.view', color: '#146eb4', icon: BranchesIcon },
  { to: '/users', label: 'المستخدمون والصلاحيات', permission: 'users.view', color: '#37475a', icon: UsersIcon },
  { to: '/reports', label: 'التقارير المالية', permission: 'reports.profit|reports.capital', color: '#1b7f3b', icon: ReportsIcon },
  { to: '/license-admin', label: 'التراخيص', permission: 'licenses.manage', color: '#232f3e', icon: LicenseIcon },
];

export function AppsPage() {
  const session = getSession();
  const apps = APPS.filter((a) => a.permission.split('|').some((p) => can(p)));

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
