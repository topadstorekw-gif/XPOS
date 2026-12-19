import { useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import type { ApiError } from '../api/client';
import { suppliersApi } from '../api/suppliers';
import { useMoney } from '../auth/company';
import { can } from '../auth/RequireAuth';
import { AppHeader } from '../components/layout/AppHeader';
import { SupplierFormDialog } from '../components/suppliers/SupplierFormDialog';
import { Alert } from '../components/ui/Alert';
import type { Page } from '../types/sales';
import type { BalanceFilter, ImeiMatch, SupplierRow, SupplierStatus, SupplierSummary } from '../types/suppliers';

const STATUS: [SupplierStatus, string, keyof SupplierSummary][] = [['', 'الكل', 'total'], ['active', 'شغال', 'active'], ['inactive', 'موقوف', 'inactive']];
const BALANCE: [BalanceFilter, string, keyof SupplierSummary | null][] = [
  ['', 'كل الأرصدة', null], ['payable', 'نحن مدينون له', 'payable_count'], ['receivable', 'هو مدين لنا', 'receivable_count'], ['balanced', 'متوازن', 'balanced_count'],
];

export function SuppliersPage() {
  const money = useMoney();
  const navigate = useNavigate();
  const canManage = can('suppliers.manage');
  const canDelete = can('suppliers.delete');
  const [input, setInput] = useState('');
  const [search, setSearch] = useState('');
  const [status, setStatus] = useState<SupplierStatus>('');
  const [balance, setBalance] = useState<BalanceFilter>('');
  const [page, setPage] = useState(1);
  const [result, setResult] = useState<(Page<SupplierRow> & { imei_match: ImeiMatch | null }) | null>(null);
  const [summary, setSummary] = useState<SupplierSummary | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [adding, setAdding] = useState(false);
  const [tick, setTick] = useState(0);
  const [confirmDel, setConfirmDel] = useState<SupplierRow | null>(null);

  useEffect(() => { const t = setTimeout(() => setSearch(input.trim()), 300); return () => clearTimeout(t); }, [input]);
  useEffect(() => setPage(1), [search, status, balance]);
  useEffect(() => {
    const ac = new AbortController();
    setLoading(true);
    setError(null);
    Promise.all([suppliersApi.list({ search, status, balance }, page, ac.signal), suppliersApi.summary(ac.signal)])
      .then(([r, s]) => { setResult(r); setSummary(s); })
      .catch((e) => { if ((e as Error).name !== 'AbortError') setError((e as ApiError).message); })
      .finally(() => { if (!ac.signal.aborted) setLoading(false); });
    return () => ac.abort();
  }, [search, status, balance, page, tick]);

  async function toggle(s: SupplierRow) {
    try {
      const r = await suppliersApi.setStatus(s.id, !s.is_active);
      setResult((x) => x && { ...x, data: x.data.map((y) => (y.id === s.id ? { ...y, is_active: r.is_active } : y)) });
      setNotice(r.is_active ? `تم تشغيل المورد ${s.name}` : `تم إيقاف المورد ${s.name} — لا يمكن الشراء منه حتى تشغيله`);
      suppliersApi.summary().then(setSummary).catch(() => {});
    } catch (e) {
      setError((e as ApiError).message);
    }
  }

  async function remove(s: SupplierRow) {
    setConfirmDel(null);
    try {
      await suppliersApi.remove(s.id);
      setNotice(`تم حذف المورد ${s.name}`);
      setTick((t) => t + 1);
    } catch (e) {
      setError((e as ApiError).message);
    }
  }

  const rows = result?.data ?? [];
  const meta = result?.meta;
  const match = result?.imei_match;

  const statusCtl = (s: SupplierRow) => canManage ? (
    <button type="button" role="switch" aria-checked={s.is_active} className={`pswitch${s.is_active ? ' is-on' : ''}`}
      onClick={(e) => { e.stopPropagation(); toggle(s); }} aria-label={`${s.name}: ${s.is_active ? 'شغال — اضغط للإيقاف' : 'موقوف — اضغط للتشغيل'}`}>
      <span className="pswitch__track" aria-hidden="true"><span className="pswitch__dot" /></span>
      <span className="pswitch__txt">{s.is_active ? 'شغال' : 'موقوف'}</span>
    </button>
  ) : <span className={`badge ${s.is_active ? 'badge--paid' : 'badge--voided'}`}>{s.is_active ? 'شغال' : 'موقوف'}</span>;

  const acts = (s: SupplierRow) => (
    <div className="sact" onClick={(e) => e.stopPropagation()}>
      <Link className="btn btn--secondary btn--sm" to={`/suppliers/${s.id}`}>فتح الملف</Link>
      {canDelete && <button type="button" className="btn btn--danger btn--sm" onClick={() => setConfirmDel(s)}>حذف</button>}
    </div>
  );

  return (
    <div className="app">
      <AppHeader title="الموردين" back={<Link to="/apps" className="appbar__back" aria-label="رجوع للتطبيقات">→</Link>} />
      <main className="sales">
        <div className="cust__top">
          <label className="cust__search">
            <span className="visually-hidden">بحث في الموردين</span>
            <input className="input" type="search" value={input} onChange={(e) => setInput(e.target.value)}
              placeholder="ابحث باسم المورد، الجوال/الهاتف أو رقم IMEI / Serial" autoComplete="off" />
          </label>
          {can('purchases.create') && <Link className="btn btn--secondary cust__add" to="/purchases/new">+ فاتورة مشتريات</Link>}
          {canManage && <button type="button" className="btn btn--primary cust__add" onClick={() => setAdding(true)}>+ مورد جديد</button>}
        </div>

        <section className="kpis" aria-label="ملخص الموردين">
          <div className="kpi"><span>عدد الموردين</span><b>{summary?.total ?? '—'}</b></div>
          <div className="kpi kpi--due"><span>مطلوب منا (للموردين)</span><b>{summary ? money.format(summary.total_payable) : '—'}</b></div>
          <div className="kpi kpi--recv"><span>مطلوب منهم (لنا)</span><b>{summary ? money.format(summary.total_receivable) : '—'}</b></div>
        </section>

        <div className="pfilters sfilters">
          <div className="field">
            <span className="field__label">الحالة</span>
            <div className="seg" role="radiogroup" aria-label="حالة المورد">
              {STATUS.map(([k, l, c]) => (
                <button key={k} type="button" role="radio" aria-checked={status === k} className="seg__btn" onClick={() => setStatus(k)}>{l} <small>({summary?.[c] ?? '—'})</small></button>
              ))}
            </div>
          </div>
          <div className="field">
            <span className="field__label">الرصيد</span>
            <div className="seg" role="radiogroup" aria-label="فلترة الرصيد">
              {BALANCE.map(([k, l, c]) => (
                <button key={k} type="button" role="radio" aria-checked={balance === k} className="seg__btn" onClick={() => setBalance(k)}>{l}{c && <small> ({summary?.[c] ?? '—'})</small>}</button>
              ))}
            </div>
          </div>
        </div>

        {notice && <Alert tone="success">{notice}</Alert>}
        {error && <Alert tone="error">{error}</Alert>}
        {confirmDel && (
          <Alert tone="warning">
            حذف المورد «{confirmDel.name}»؟ يُمنع الحذف إذا كان له فواتير أو حركات مالية.{' '}
            <button type="button" className="btn btn--danger btn--sm" onClick={() => remove(confirmDel)}>تأكيد الحذف</button>{' '}
            <button type="button" className="btn btn--secondary btn--sm" onClick={() => setConfirmDel(null)}>إلغاء</button>
          </Alert>
        )}

        {match && (
          <section className="isrc" aria-label="نتيجة بحث IMEI">
            <div className="itl"><b>IMEI</b> <span className="mono" dir="ltr">{match.imei}</span> — {match.product}</div>
            <p>تم شراؤه بالفاتورة <b className="mono" dir="ltr">{match.invoice?.number}</b> بتاريخ <span dir="ltr">{match.invoice?.invoice_date}</span> من المورد الظاهر أدناه.</p>
            {match.supplier_id && <Link className="btn btn--primary btn--sm" to={`/suppliers/${match.supplier_id}`}>فتح ملف المورد</Link>}
          </section>
        )}

        <div className={`slist${loading ? ' slist--loading' : ''}`} aria-busy={loading}>
          {!loading && !rows.length && !error && <p className="slist__empty">لا يوجد موردون مطابقون.</p>}
          {rows.length > 0 && (
            <>
              <table className="stable">
                <thead>
                  <tr><th>المورد</th><th>الهواتف</th><th>الفرع</th><th className="num">مطلوب منا</th><th className="num">مطلوب منه</th><th className="num">إجمالي المشتريات</th><th>الحالة</th><th></th></tr>
                </thead>
                <tbody>
                  {rows.map((s) => (
                    <tr key={s.id} className="is-click" onClick={() => navigate(`/suppliers/${s.id}`)}>
                      <td><b>{s.name}</b>{s.notes && <small>{s.notes}</small>}</td>
                      <td className="mono" dir="ltr">{s.phone ?? '—'}{s.phone_alt && <small>{s.phone_alt}</small>}</td>
                      <td>{s.branch?.name ?? 'كل الفروع'}</td>
                      <td className={`num${s.payable > 0 ? ' due' : ''}`}>{money.format(s.payable)}</td>
                      <td className={`num${s.receivable > 0 ? ' recv' : ''}`}>{money.format(s.receivable)}</td>
                      <td className="num">{money.format(s.total_purchases)}<small>{s.purchase_invoices_count ?? 0} فاتورة</small></td>
                      <td onClick={(e) => e.stopPropagation()}>{statusCtl(s)}</td>
                      <td>{acts(s)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>

              <ul className="scards">
                {rows.map((s) => (
                  <li key={s.id} className="scard">
                    <div className="scard__top"><Link to={`/suppliers/${s.id}`}><b>{s.name}</b></Link>{statusCtl(s)}</div>
                    <div className="scard__meta"><span dir="ltr" className="mono">{[s.phone, s.phone_alt].filter(Boolean).join(' · ') || '—'}</span><span>{s.branch?.name ?? 'كل الفروع'}</span></div>
                    <dl className="scard__money">
                      <div><dt>مطلوب منا</dt><dd className={s.payable > 0 ? 'due' : ''}>{money.format(s.payable)}</dd></div>
                      <div><dt>مطلوب منه</dt><dd className={s.receivable > 0 ? 'recv' : ''}>{money.format(s.receivable)}</dd></div>
                      <div><dt>المشتريات</dt><dd>{money.format(s.total_purchases)}</dd></div>
                    </dl>
                    {acts(s)}
                  </li>
                ))}
              </ul>
            </>
          )}
        </div>

        {meta && meta.last_page > 1 && (
          <nav className="spager" aria-label="الصفحات">
            <button type="button" className="btn btn--secondary btn--sm" disabled={page <= 1 || loading} onClick={() => setPage((p) => p - 1)}>السابق</button>
            <span>صفحة {meta.current_page} من {meta.last_page} · {meta.total} مورد</span>
            <button type="button" className="btn btn--secondary btn--sm" disabled={page >= meta.last_page || loading} onClick={() => setPage((p) => p + 1)}>التالي</button>
          </nav>
        )}
      </main>

      {adding && <SupplierFormDialog onClose={() => setAdding(false)} onSaved={(s) => navigate(`/suppliers/${s.id}`)} />}
    </div>
  );
}
