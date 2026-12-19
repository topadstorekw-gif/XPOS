import { useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import type { ApiError } from '../api/client';
import { customersApi } from '../api/customers';
import { useMoney } from '../auth/company';
import { can } from '../auth/RequireAuth';
import { CustomerFormDialog } from '../components/customers/CustomerFormDialog';
import { AppHeader } from '../components/layout/AppHeader';
import { Alert } from '../components/ui/Alert';
import type { CustomerRow, CustomerSummary, CustomerTab } from '../types/customers';
import type { Page } from '../types/sales';

const TABS: { key: CustomerTab; label: string; count: keyof CustomerSummary }[] = [
  { key: 'all', label: 'الكل', count: 'total' },
  { key: 'with_debt', label: 'عليهم مستحقات', count: 'with_debt' },
  { key: 'settled', label: 'مسددين', count: 'settled' },
  { key: 'with_imei', label: 'لديهم أجهزة IMEI', count: 'with_imei' },
];

export const fmtDay = (s: string | null) => (s ? new Date(s).toLocaleDateString('en-GB') : '—');

export function CustomersPage() {
  const money = useMoney();
  const navigate = useNavigate();
  const canManage = can('customers.manage');
  const [tab, setTab] = useState<CustomerTab>('all');
  const [input, setInput] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [result, setResult] = useState<Page<CustomerRow> | null>(null);
  const [summary, setSummary] = useState<CustomerSummary | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [adding, setAdding] = useState(false);

  useEffect(() => {
    const t = setTimeout(() => setSearch(input.trim()), 300);
    return () => clearTimeout(t);
  }, [input]);
  useEffect(() => setPage(1), [search, tab]);

  useEffect(() => {
    const ac = new AbortController();
    setLoading(true);
    setError(null);
    Promise.all([customersApi.list(search, tab, page, ac.signal), customersApi.summary(search, ac.signal)])
      .then(([r, s]) => { setResult(r); setSummary(s); })
      .catch((e) => { if ((e as Error).name !== 'AbortError') setError((e as ApiError).message); })
      .finally(() => { if (!ac.signal.aborted) setLoading(false); });
    return () => ac.abort();
  }, [search, tab, page]);

  const rows = result?.data ?? [];
  const meta = result?.meta;
  const open = (id: number) => navigate(`/customers/${id}`);

  return (
    <div className="app">
      <AppHeader title="العملاء" back={<Link to="/apps" className="appbar__back" aria-label="رجوع للتطبيقات">→</Link>} />
      <main className="sales">
        <div className="cust__top">
          <label className="cust__search">
            <span className="visually-hidden">بحث في العملاء</span>
            <input className="input" type="search" value={input} onChange={(e) => setInput(e.target.value)}
              placeholder="ابحث بالاسم، الجوال، الهاتف أو البريد الإلكتروني" autoComplete="off" />
          </label>
          {canManage && <button type="button" className="btn btn--primary cust__add" onClick={() => setAdding(true)}>+ عميل جديد</button>}
        </div>

        <section className="kpis" aria-label="ملخص العملاء">
          <div className="kpi"><span>إجمالي العملاء</span><b>{summary?.total ?? '—'}</b></div>
          <div className="kpi kpi--due"><span>إجمالي المستحقات</span><b>{summary ? money.format(summary.total_due) : '—'}</b></div>
          <button type="button" className={`kpi kpi--late${tab === 'overdue' ? ' is-on' : ''}`} onClick={() => setTab(tab === 'overdue' ? 'all' : 'overdue')}
            aria-pressed={tab === 'overdue'} title={summary ? `مستحقات أقدم من ${summary.overdue_days} يوماً` : undefined}>
            <span>عملاء متأخرون{summary ? ` (+${summary.overdue_days} يوم)` : ''}</span><b>{summary?.overdue ?? '—'}</b>
          </button>
        </section>

        <div className="stabs" role="tablist" aria-label="فلترة العملاء">
          {TABS.map((t) => (
            <button key={t.key} type="button" role="tab" aria-selected={tab === t.key} className={`stab ctab--${t.key}`} onClick={() => setTab(t.key)}>
              <span className="stab__label">{t.label}</span>
              <span className="stab__count">{summary ? (summary[t.count] as number) : '—'}</span>
            </button>
          ))}
        </div>

        {tab === 'overdue' && <Alert tone="warning">يتم عرض العملاء المتأخرين فقط. <button type="button" className="link-btn" onClick={() => setTab('all')}>عرض الكل</button></Alert>}
        {error && <Alert tone="error">{error}</Alert>}

        <div className={`slist${loading ? ' slist--loading' : ''}`} aria-busy={loading}>
          {!loading && !rows.length && !error && <p className="slist__empty">لا يوجد عملاء مطابقون.</p>}
          {rows.length > 0 && (
            <>
              <table className="stable">
                <thead>
                  <tr><th>العميل</th><th>الجوال</th><th>الفرع</th><th className="num">الرصيد المستحق</th><th>آخر شراء</th><th>الفواتير</th><th></th></tr>
                </thead>
                <tbody>
                  {rows.map((c) => (
                    <tr key={c.id} className="is-click" onClick={() => open(c.id)}>
                      <td><b>{c.name}</b>{c.email && <small dir="ltr">{c.email}</small>}</td>
                      <td className="mono" dir="ltr">{c.phone ?? '—'}{c.phone_alt && <small>{c.phone_alt}</small>}</td>
                      <td>{c.branch?.name ?? '—'}</td>
                      <td className={`num${c.balance > 0 ? ' due' : ''}`}>{money.format(c.balance)}</td>
                      <td className="mono" dir="ltr">{fmtDay(c.last_purchase_at)}</td>
                      <td>{c.invoices_count}</td>
                      <td><Link className="btn btn--secondary btn--sm" to={`/customers/${c.id}`} onClick={(e) => e.stopPropagation()}>فتح الملف</Link></td>
                    </tr>
                  ))}
                </tbody>
              </table>

              <ul className="scards">
                {rows.map((c) => (
                  <li key={c.id}>
                    <Link to={`/customers/${c.id}`} className="scard ccard">
                      <div className="scard__top">
                        <span>{c.name}</span>
                        {c.balance > 0 ? <span className="badge badge--unpaid">مستحق</span> : <span className="badge badge--paid">مسدد</span>}
                      </div>
                      <div className="scard__meta">
                        <span dir="ltr" className="mono">{c.phone ?? '—'}</span>
                        <span>آخر شراء: <span dir="ltr">{fmtDay(c.last_purchase_at)}</span> · {c.invoices_count} فاتورة</span>
                      </div>
                      <div className="ccard__bal">
                        <span>الرصيد المستحق</span>
                        <b className={c.balance > 0 ? 'due' : ''}>{money.format(c.balance)}</b>
                      </div>
                      <span className="ccard__open">فتح الملف ←</span>
                    </Link>
                  </li>
                ))}
              </ul>
            </>
          )}
        </div>

        {meta && meta.last_page > 1 && (
          <nav className="spager" aria-label="الصفحات">
            <button type="button" className="btn btn--secondary btn--sm" disabled={page <= 1 || loading} onClick={() => setPage((p) => p - 1)}>السابق</button>
            <span>صفحة {meta.current_page} من {meta.last_page} · {meta.total} عميل</span>
            <button type="button" className="btn btn--secondary btn--sm" disabled={page >= meta.last_page || loading} onClick={() => setPage((p) => p + 1)}>التالي</button>
          </nav>
        )}
      </main>

      {adding && <CustomerFormDialog onClose={() => setAdding(false)} onSaved={(c) => navigate(`/customers/${c.id}`)} />}
    </div>
  );
}
