import { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import type { ApiError } from '../api/client';
import { purchasesApi } from '../api/suppliers';
import { useMoney } from '../auth/company';
import { can } from '../auth/RequireAuth';
import { AppHeader, BackLink } from '../components/layout/AppHeader';
import { PurchaseBadge } from '../components/suppliers/PurchaseBadge';
import { PurchaseDetailDialog } from '../components/suppliers/PurchaseDetailDialog';
import { Alert } from '../components/ui/Alert';
import type { Page } from '../types/sales';
import type { PurchaseRow } from '../types/suppliers';
import { tt } from '../i18n';
import { Icon } from '../components/ui/Icon';

const TABS: [string, string][] = [['', tt("الكل")], ['paid', tt("مدفوعة")], ['partial', tt("جزئي")], ['credit', tt("آجلة")], ['cancelled', tt("ملغاة")]];

export function PurchasesPage() {
  const money = useMoney();
  const [params] = useSearchParams();
  const created = params.get('created');
  const [tab, setTab] = useState('');
  const [input, setInput] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [data, setData] = useState<Page<PurchaseRow> | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [open, setOpen] = useState<number | null>(null);
  const [tick, setTick] = useState(0);

  useEffect(() => { const t = setTimeout(() => setSearch(input.trim()), 300); return () => clearTimeout(t); }, [input]);
  useEffect(() => setPage(1), [search, tab]);
  useEffect(() => {
    const ac = new AbortController();
    setLoading(true);
    purchasesApi.list({ search, payment_status: tab === 'cancelled' ? '' : tab, status: tab === 'cancelled' ? 'cancelled' : tab ? 'posted' : '' }, page, ac.signal)
      .then(setData).catch((e) => { if ((e as Error).name !== 'AbortError') setError((e as ApiError).message); })
      .finally(() => { if (!ac.signal.aborted) setLoading(false); });
    return () => ac.abort();
  }, [search, tab, page, tick]);

  const rows = data?.data ?? [];
  return (
    <div className="app">
      <AppHeader title={tt("المشتريات")} back={<BackLink to="/apps" label={tt("رجوع للتطبيقات")} />} />
      <main className="sales">
        <div className="cust__top">
          <label className="cust__search">
            <span className="visually-hidden">{tt("بحث في المشتريات")}</span>
            <input className="input" type="search" value={input} onChange={(e) => setInput(e.target.value)} placeholder={tt("ابحث برقم الفاتورة، رقم فاتورة المورد أو IMEI")} autoComplete="off" />
          </label>
          {can('suppliers.view') && <Link className="btn btn--secondary cust__add" to="/suppliers">{tt("الموردين")}</Link>}
          {can('purchases.create') && <Link className="btn btn--primary cust__add" to="/purchases/new"><Icon name="plus" size={18} />{tt("فاتورة مشتريات")}</Link>}
        </div>
        {created && <Alert tone="success">{tt("تم حفظ واعتماد الفاتورة")} {created}{tt(": أُضيف المخزون وحُدّث متوسط التكلفة ورصيد المورد.")}</Alert>}
        {error && <Alert tone="error">{error}</Alert>}

        <div className="stabs" role="tablist" aria-label={tt("فلترة المشتريات")}>
          {TABS.map(([k, l]) => (
            <button key={k} type="button" role="tab" aria-selected={tab === k} className="stab" onClick={() => setTab(k)}><span className="stab__label">{l}</span></button>
          ))}
        </div>

        <div className={`slist${loading ? ' slist--loading' : ''}`} aria-busy={loading}>
          {!loading && !rows.length && <p className="slist__empty">{tt("لا توجد فواتير مشتريات مطابقة.")}</p>}
          {rows.length > 0 && (
            <>
              <table className="stable">
                <thead><tr><th>{tt("رقم الفاتورة")}</th><th>{tt("المورد")}</th><th>{tt("التاريخ")}</th><th>{tt("الاستحقاق")}</th><th>{tt("الفرع")}</th><th className="num">{tt("الإجمالي")}</th><th className="num">{tt("المتبقي")}</th><th>{tt("الحالة")}</th></tr></thead>
                <tbody>
                  {rows.map((p) => (
                    <tr key={p.id} className={`is-click${p.status === 'cancelled' ? ' is-voided' : ''}`} onClick={() => setOpen(p.id)}>
                      <td className="mono" dir="ltr">{p.number}{p.has_attachment && <small><Icon name="attach" size={15} /></small>}</td>
                      <td>{p.supplier ? <Link to={`/suppliers/${p.supplier.id}`} onClick={(e) => e.stopPropagation()}>{p.supplier.name}</Link> : '—'}</td>
                      <td className="mono" dir="ltr">{p.invoice_date}</td>
                      <td className="mono" dir="ltr">{p.due_date ?? '—'}</td>
                      <td>{p.branch?.name ?? '—'}</td>
                      <td className="num">{money.format(p.total)}</td>
                      <td className={`num${p.due_amount > 0 ? ' due' : ''}`}>{money.format(p.due_amount)}</td>
                      <td><PurchaseBadge p={p} /></td>
                    </tr>
                  ))}
                </tbody>
              </table>
              <ul className="scards">
                {rows.map((p) => (
                  <li key={p.id}>
                    <button type="button" className={`scard scard--btn${p.status === 'cancelled' ? ' is-voided' : ''}`} onClick={() => setOpen(p.id)}>
                      <div className="scard__top"><span className="mono" dir="ltr">{p.number}</span><PurchaseBadge p={p} /></div>
                      <div className="scard__meta"><span>{p.supplier?.name}</span><span dir="ltr">{p.invoice_date}</span></div>
                      <dl className="scard__money">
                        <div><dt>{tt("الإجمالي")}</dt><dd>{money.format(p.total)}</dd></div>
                        <div><dt>{tt("المدفوع")}</dt><dd>{money.format(p.paid_amount)}</dd></div>
                        <div><dt>{tt("المتبقي")}</dt><dd className={p.due_amount > 0 ? 'due' : ''}>{money.format(p.due_amount)}</dd></div>
                      </dl>
                    </button>
                  </li>
                ))}
              </ul>
            </>
          )}
        </div>
        {data && data.meta.last_page > 1 && (
          <nav className="spager" aria-label={tt("الصفحات")}>
            <button type="button" className="btn btn--secondary btn--sm" disabled={page <= 1 || loading} onClick={() => setPage((p) => p - 1)}>{tt("السابق")}</button>
            <span>{tt("صفحة")} {data.meta.current_page} {tt("من")} {data.meta.last_page} · {data.meta.total} {tt("فاتورة")}</span>
            <button type="button" className="btn btn--secondary btn--sm" disabled={page >= data.meta.last_page || loading} onClick={() => setPage((p) => p + 1)}>{tt("التالي")}</button>
          </nav>
        )}
      </main>
      {open && <PurchaseDetailDialog id={open} money={money} onClose={() => setOpen(null)} onChanged={() => setTick((t) => t + 1)} />}
    </div>
  );
}
