import { useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import type { ApiError } from '../api/client';
import { customersApi } from '../api/customers';
import { useMoney } from '../auth/company';
import { can } from '../auth/RequireAuth';
import { CustomerFormDialog } from '../components/customers/CustomerFormDialog';
import { AppHeader, BackLink } from '../components/layout/AppHeader';
import { Alert } from '../components/ui/Alert';
import type { CustomerRow, CustomerSummary, CustomerTab } from '../types/customers';
import type { Page } from '../types/sales';
import { tt } from '../i18n';
import { Icon } from '../components/ui/Icon';

const TABS: { key: CustomerTab; label: string; count: keyof CustomerSummary }[] = [
  { key: 'all', label: tt("الكل"), count: 'total' },
  { key: 'with_debt', label: tt("عليهم مستحقات"), count: 'with_debt' },
  { key: 'settled', label: tt("مسددين"), count: 'settled' },
  { key: 'with_imei', label: tt("لديهم أجهزة IMEI"), count: 'with_imei' },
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
      <AppHeader title={tt("العملاء")} back={<BackLink to="/apps" label={tt("رجوع للتطبيقات")} />} />
      <main className="sales">
        <div className="cust__top">
          <label className="cust__search">
            <span className="visually-hidden">{tt("بحث في العملاء")}</span>
            <input className="input" type="search" value={input} onChange={(e) => setInput(e.target.value)}
              placeholder={tt("ابحث بالاسم، الجوال، الهاتف أو البريد الإلكتروني")} autoComplete="off" />
          </label>
          {canManage && <button type="button" className="btn btn--primary cust__add" onClick={() => setAdding(true)}><Icon name="plus" size={18} />{tt("عميل جديد")}</button>}
        </div>

        <section className="kpis" aria-label={tt("ملخص العملاء")}>
          <div className="kpi"><span>{tt("إجمالي العملاء")}</span><b>{summary?.total ?? '—'}</b></div>
          <div className="kpi kpi--due"><span>{tt("إجمالي المستحقات")}</span><b>{summary ? money.format(summary.total_due) : '—'}</b></div>
          <button type="button" className={`kpi kpi--late${tab === 'overdue' ? ' is-on' : ''}`} onClick={() => setTab(tab === 'overdue' ? 'all' : 'overdue')}
            aria-pressed={tab === 'overdue'} title={summary ? tt("مستحقات أقدم من {0} يوماً", summary.overdue_days) : undefined}>
            <span>{tt("عملاء متأخرون")}{summary ? tt(" (+{0} يوم)", summary.overdue_days) : ''}</span><b>{summary?.overdue ?? '—'}</b>
          </button>
        </section>

        <div className="stabs" role="tablist" aria-label={tt("فلترة العملاء")}>
          {TABS.map((t) => (
            <button key={t.key} type="button" role="tab" aria-selected={tab === t.key} className={`stab ctab--${t.key}`} onClick={() => setTab(t.key)}>
              <span className="stab__label">{t.label}</span>
              <span className="stab__count">{summary ? (summary[t.count] as number) : '—'}</span>
            </button>
          ))}
        </div>

        {tab === 'overdue' && <Alert tone="warning">{tt("يتم عرض العملاء المتأخرين فقط.")} <button type="button" className="link-btn" onClick={() => setTab('all')}>{tt("عرض الكل")}</button></Alert>}
        {error && <Alert tone="error">{error}</Alert>}

        <div className={`slist${loading ? ' slist--loading' : ''}`} aria-busy={loading}>
          {!loading && !rows.length && !error && <p className="slist__empty">{tt("لا يوجد عملاء مطابقون.")}</p>}
          {rows.length > 0 && (
            <>
              <table className="stable">
                <thead>
                  <tr><th>{tt("العميل")}</th><th>{tt("الجوال")}</th><th>{tt("الفرع")}</th><th className="num">{tt("الرصيد المستحق")}</th><th>{tt("آخر شراء")}</th><th>{tt("الفواتير")}</th><th></th></tr>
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
                      <td><Link className="btn btn--secondary btn--sm" to={`/customers/${c.id}`} onClick={(e) => e.stopPropagation()}>{tt("فتح الملف")}</Link></td>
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
                        {c.balance > 0 ? <span className="badge badge--unpaid">{tt("مستحق")}</span> : <span className="badge badge--paid">{tt("مسدد")}</span>}
                      </div>
                      <div className="scard__meta">
                        <span dir="ltr" className="mono">{c.phone ?? '—'}</span>
                        <span>{tt("آخر شراء:")} <span dir="ltr">{fmtDay(c.last_purchase_at)}</span> · {c.invoices_count} {tt("فاتورة")}</span>
                      </div>
                      <div className="ccard__bal">
                        <span>{tt("الرصيد المستحق")}</span>
                        <b className={c.balance > 0 ? 'due' : ''}>{money.format(c.balance)}</b>
                      </div>
                      <span className="ccard__open">{tt("فتح الملف")}<Icon name="left" flip size={16} /></span>
                    </Link>
                  </li>
                ))}
              </ul>
            </>
          )}
        </div>

        {meta && meta.last_page > 1 && (
          <nav className="spager" aria-label={tt("الصفحات")}>
            <button type="button" className="btn btn--secondary btn--sm" disabled={page <= 1 || loading} onClick={() => setPage((p) => p - 1)}>{tt("السابق")}</button>
            <span>{tt("صفحة")} {meta.current_page} {tt("من")} {meta.last_page} · {meta.total} {tt("عميل")}</span>
            <button type="button" className="btn btn--secondary btn--sm" disabled={page >= meta.last_page || loading} onClick={() => setPage((p) => p + 1)}>{tt("التالي")}</button>
          </nav>
        )}
      </main>

      {adding && <CustomerFormDialog onClose={() => setAdding(false)} onSaved={(c) => navigate(`/customers/${c.id}`)} />}
    </div>
  );
}
