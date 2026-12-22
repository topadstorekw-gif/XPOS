import { useCallback, useEffect, useMemo, useState } from 'react';
import { useLocation } from 'react-router-dom';
import type { ApiError } from '../api/client';
import { salesApi } from '../api/sales';
import { useMoney } from '../auth/company';
import { can } from '../auth/RequireAuth';
import { getSession } from '../auth/session';
import { AppHeader, BackLink } from '../components/layout/AppHeader';
import { EditSaleDialog } from '../components/sales/EditSaleDialog';
import { InvoicePreviewDialog } from '../components/sales/InvoicePreviewDialog';
import { SaleDetailsDialog } from '../components/sales/SaleDetailsDialog';
import { SOURCE_LABELS, StatusBadge } from '../components/sales/StatusBadge';
import { VoidDialog } from '../components/sales/VoidDialog';
import { WhatsappDialog } from '../components/sales/WhatsappDialog';
import { Alert } from '../components/ui/Alert';
import type { InvoiceFormat } from '../types/pos';
import type { Page, SaleCounts, SaleFilters, SaleRow, SaleTab } from '../types/sales';
import { isoDate } from '../utils/print';
import { tt } from '../i18n';
import { Icon } from '../components/ui/Icon';

const EMPTY: SaleFilters = { search: '', user_id: '', source: '', from: '', to: '' };
const TABS: { key: SaleTab; label: string; count: keyof SaleCounts }[] = [
  { key: 'all', label: tt("الكل"), count: 'all' },
  { key: 'paid', label: tt("مدفوعة"), count: 'paid' },
  { key: 'unpaid', label: tt("غير مدفوعة"), count: 'unpaid' },
  { key: 'partial', label: tt("مستحقة / جزئية"), count: 'partial' },
];
type Quick = 'today' | 'week' | 'month' | '';

function quickRange(q: Quick): { from: string; to: string } {
  const now = new Date();
  if (q === 'today') return { from: isoDate(now), to: isoDate(now) };
  if (q === 'week') { const d = new Date(now); d.setDate(d.getDate() - 6); return { from: isoDate(d), to: isoDate(now) }; }
  if (q === 'month') return { from: isoDate(new Date(now.getFullYear(), now.getMonth(), 1)), to: isoDate(now) };
  return { from: '', to: '' };
}

const fmtDate = (s: string) => new Date(s).toLocaleString('en-GB', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false });

type Modal = { kind: 'view'; sale: SaleRow; format: InvoiceFormat } | { kind: 'details' | 'wa' | 'edit' | 'void'; sale: SaleRow } | null;

const Chevron = (
  <svg className="schev" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round"><path d="m15 18-6-6 6-6" /></svg>
);

export function SalesPage() {
  const money = useMoney();
  const isCashier = getSession()?.role.slug === 'cashier';
  const canEdit = can('sales.update');
  const canVoid = can('sales.void');
  const canWa = can('sales.send_whatsapp');
  const canPay = can('receipts.create');

  const [tab, setTab] = useState<SaleTab>('all');
  const urlSearch = new URLSearchParams(useLocation().search).get('search')?.trim() ?? ''; // opened from the header search
  const [filters, setFilters] = useState<SaleFilters>({ ...EMPTY, search: urlSearch });
  const [showFilters, setShowFilters] = useState(false); // phones only: the filters stay folded under the search
  const [searchInput, setSearchInput] = useState(urlSearch);
  useEffect(() => { if (urlSearch) setSearchInput(urlSearch); }, [urlSearch]);
  const [quick, setQuick] = useState<Quick>('');
  const [page, setPage] = useState(1);
  const [result, setResult] = useState<Page<SaleRow> | null>(null);
  const [counts, setCounts] = useState<SaleCounts | null>(null);
  const [sellers, setSellers] = useState<{ id: number; name: string }[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [modal, setModal] = useState<Modal>(null);
  const [reload, setReload] = useState(0);

  useEffect(() => { if (!isCashier) salesApi.sellers().then(setSellers).catch(() => setSellers([])); }, [isCashier]);

  // debounced search
  useEffect(() => {
    const t = setTimeout(() => setFilters((f) => (f.search === searchInput.trim() ? f : { ...f, search: searchInput.trim() })), 350);
    return () => clearTimeout(t);
  }, [searchInput]);

  useEffect(() => setPage(1), [filters, tab]);

  useEffect(() => {
    const ac = new AbortController();
    setLoading(true);
    setError(null);
    Promise.all([salesApi.list(filters, tab, page, ac.signal), salesApi.counts(filters, ac.signal)])
      .then(([r, c]) => { setResult(r); setCounts(c); })
      .catch((e) => { if ((e as Error).name !== 'AbortError') setError((e as ApiError).message); })
      .finally(() => { if (!ac.signal.aborted) setLoading(false); });
    return () => ac.abort();
  }, [filters, tab, page, reload]);

  const set = useCallback((patch: Partial<SaleFilters>) => setFilters((f) => ({ ...f, ...patch })), []);
  const pickQuick = (q: Quick) => { setQuick(q); set(quickRange(q)); };
  const dirty = useMemo(() => JSON.stringify(filters) !== JSON.stringify(EMPTY), [filters]);
  const clear = () => { setSearchInput(''); setQuick(''); setFilters(EMPTY); };
  const done = (msg: string) => { setModal(null); setNotice(msg); setReload((n) => n + 1); };
  const open = (s: SaleRow) => { setNotice(null); setModal({ kind: 'details', sale: s }); };

  function actions(s: SaleRow) {
    const live = s.status !== 'voided';
    return (
      <div className="sact" onClick={(e) => e.stopPropagation()}>
        <button type="button" className="btn btn--secondary btn--sm" onClick={() => setModal({ kind: 'view', sale: s, format: 'a4' })}>{tt("عرض / A4")}</button>
        <button type="button" className="btn btn--secondary btn--sm" onClick={() => setModal({ kind: 'view', sale: s, format: '80mm' })}>80mm</button>
        {canWa && <button type="button" className="btn btn--secondary btn--sm sact__wa" onClick={() => setModal({ kind: 'wa', sale: s })}>{tt("واتساب")}</button>}
        {canEdit && live && <button type="button" className="btn btn--secondary btn--sm" onClick={() => setModal({ kind: 'edit', sale: s })}>{tt("تعديل")}</button>}
        {canVoid && live && <button type="button" className="btn btn--sm btn--danger" onClick={() => setModal({ kind: 'void', sale: s })}>{tt("حذف")}</button>}
      </div>
    );
  }

  const rows = result?.data ?? [];
  const meta = result?.meta;

  return (
    <div className="app">
      <AppHeader title={tt("المبيعات")} back={<BackLink to="/apps" label={tt("رجوع للتطبيقات")} />} />
      <main className="sales">
        <div className="stabs" role="tablist" aria-label={tt("حالة الدفع")}>
          {TABS.map((t) => (
            <button key={t.key} type="button" role="tab" aria-selected={tab === t.key} className={`stab stab--${t.key}`} onClick={() => setTab(t.key)}>
              <span className="stab__label">{t.label}</span>
              <span className="stab__count">{counts ? (counts[t.count] as number) : '—'}</span>
            </button>
          ))}
        </div>

        <section className={`sfilters${showFilters ? ' is-open' : ''}`} aria-label={tt("بحث وفلاتر")}>
          <div className="sfilters__row">
          <label className="sfilters__search">
            <span className="visually-hidden">{tt("بحث")}</span>
            <input className="input" type="search" value={searchInput} onChange={(e) => setSearchInput(e.target.value)}
              placeholder={tt("رقم الفاتورة، العميل أو هاتفه، باركود المنتج، أو آخر أرقام IMEI / السيريال")} autoComplete="off" />
          </label>
          <button type="button" className="btn btn--secondary sfilters__toggle" aria-expanded={showFilters} onClick={() => setShowFilters((v) => !v)}><Icon name="filter" size={20} />{tt("فلترة")}</button>
          </div>
          {!isCashier && (
            <label className="field">
              <span className="field__label">{tt("الكاشير / البائع")}</span>
              <select className="input" value={filters.user_id} onChange={(e) => set({ user_id: e.target.value })}>
                <option value="">{tt("الكل")}</option>
                {sellers.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
              </select>
            </label>
          )}
          <label className="field">
            <span className="field__label">{tt("مصدر البيع")}</span>
            <select className="input" value={filters.source} onChange={(e) => set({ source: e.target.value as SaleFilters['source'] })}>
              <option value="">{tt("الكل")}</option>
              <option value="pos">{tt("نقطة البيع / الكاشير")}</option>
              <option value="app">{tt("التطبيق")}</option>
            </select>
          </label>
          <div className="field">
            <span className="field__label">{tt("الفترة")}</span>
            <div className="seg" role="radiogroup" aria-label={tt("فترة سريعة")}>
              {([['today', tt("اليوم")], ['week', tt("الأسبوع")], ['month', tt("الشهر")], ['', tt("الكل")]] as [Quick, string][]).map(([k, l]) => (
                <button key={k || 'all'} type="button" role="radio" aria-checked={quick === k && (k !== '' || (!filters.from && !filters.to))} className="seg__btn" onClick={() => pickQuick(k)}>{l}</button>
              ))}
            </div>
          </div>
          <label className="field">
            <span className="field__label">{tt("من")}</span>
            <input className="input input--ltr" type="date" value={filters.from} max={filters.to || undefined} onChange={(e) => { setQuick(''); set({ from: e.target.value }); }} />
          </label>
          <label className="field">
            <span className="field__label">{tt("إلى")}</span>
            <input className="input input--ltr" type="date" value={filters.to} min={filters.from || undefined} onChange={(e) => { setQuick(''); set({ to: e.target.value }); }} />
          </label>
          {dirty && <button type="button" className="link-btn sfilters__clear" onClick={clear}>{tt("مسح الفلاتر")}</button>}
        </section>

        {counts && (
          <div className="ssum" aria-live="polite">
            <span>{tt("الإجمالي")} <b>{money.format(counts.totals.total)}</b></span>
            <span>{tt("المدفوع")} <b>{money.format(counts.totals.paid)}</b></span>
            <span>{tt("المستحق")} <b className="ssum__due">{money.format(counts.totals.due)}</b></span>
          </div>
        )}

        {notice && <Alert tone="success">{notice}</Alert>}
        {error && <Alert tone="error">{error}</Alert>}

        <div className={`slist${loading ? ' slist--loading' : ''}`} aria-busy={loading}>
          {!loading && !rows.length && !error && <p className="slist__empty">{tt("لا توجد فواتير مطابقة.")}</p>}
          {rows.length > 0 && (
            <>
              <table className="stable">
                <thead>
                  <tr>
                    <th>{tt("رقم الفاتورة")}</th><th>{tt("التاريخ")}</th><th>{tt("العميل")}</th><th>{tt("الكاشير")}</th><th>{tt("المصدر")}</th>
                    <th className="num">{tt("الإجمالي")}</th><th className="num">{tt("المدفوع")}</th><th className="num">{tt("المتبقي")}</th><th>{tt("الحالة")}</th><th>{tt("إجراءات")}</th><th><span className="visually-hidden">{tt("التفاصيل")}</span></th>
                  </tr>
                </thead>
                <tbody>
                  {rows.map((s) => (
                    <tr key={s.id} className={`srow${s.status === 'voided' ? ' is-voided' : ''}`} onClick={() => open(s)}>
                      <td className="mono" dir="ltr"><button type="button" className="srow__open" onClick={(e) => { e.stopPropagation(); open(s); }} aria-label={tt("تفاصيل الفاتورة {0}", s.number)}>{s.number}</button></td>
                      <td className="mono" dir="ltr">{fmtDate(s.created_at)}</td>
                      <td>{s.customer ? <>{s.customer.name}{s.customer.phone && <small dir="ltr">{s.customer.phone}</small>}</> : <span className="muted">{tt("عميل نقدي")}</span>}</td>
                      <td>{s.user?.name ?? '—'}</td>
                      <td>{SOURCE_LABELS[s.source] ?? s.source}</td>
                      <td className="num">{money.format(s.total)}</td>
                      <td className="num">{money.format(s.paid_amount)}</td>
                      <td className={`num${s.due_amount > 0 ? ' due' : ''}`}>{money.format(s.due_amount)}</td>
                      <td><StatusBadge sale={s} /></td>
                      <td>{actions(s)}</td>
                      <td className="srow__go">{Chevron}</td>
                    </tr>
                  ))}
                </tbody>
              </table>

              <ul className="scards">
                {rows.map((s) => (
                  <li key={s.id} className="scard-wrap">
                    <button type="button" className={`scard${s.status === 'voided' ? ' is-voided' : ''}`} onClick={() => open(s)} aria-label={tt("تفاصيل الفاتورة {0}", s.number)}>
                      <span className="scard__top">
                        <span className="mono" dir="ltr">{s.number}</span>
                        <StatusBadge sale={s} />
                      </span>
                      <span className="scard__meta">
                        <span dir="ltr">{fmtDate(s.created_at)}</span>
                        <span>{s.customer?.name ?? tt("عميل نقدي")}{s.customer?.phone && <> · <bdi dir="ltr">{s.customer.phone}</bdi></>}</span>
                        <span>{s.user?.name ?? '—'} · {SOURCE_LABELS[s.source] ?? s.source}</span>
                      </span>
                      <span className="scard__money">
                        <span><small>{tt("الإجمالي")}</small><b>{money.format(s.total)}</b></span>
                        <span><small>{tt("المدفوع")}</small><b>{money.format(s.paid_amount)}</b></span>
                        <span><small>{tt("المتبقي")}</small><b className={s.due_amount > 0 ? 'due' : ''}>{money.format(s.due_amount)}</b></span>
                      </span>
                      <span className="scard__more">{tt("عرض التفاصيل")} {Chevron}</span>
                    </button>
                    {actions(s)}
                  </li>
                ))}
              </ul>
            </>
          )}
        </div>

        {meta && meta.last_page > 1 && (
          <nav className="spager" aria-label={tt("الصفحات")}>
            <button type="button" className="btn btn--secondary btn--sm" disabled={page <= 1 || loading} onClick={() => setPage((p) => p - 1)}>{tt("السابق")}</button>
            <span>{tt("صفحة")} {meta.current_page} {tt("من")} {meta.last_page} · {meta.total} {tt("فاتورة")}</span>
            <button type="button" className="btn btn--secondary btn--sm" disabled={page >= meta.last_page || loading} onClick={() => setPage((p) => p + 1)}>{tt("التالي")}</button>
          </nav>
        )}
      </main>

      {modal?.kind === 'details' && (
        <SaleDetailsDialog row={modal.sale} money={money} canPay={canPay} canWhatsapp={canWa} canEdit={canEdit} canVoid={canVoid}
          onEdit={(sale) => setModal({ kind: 'edit', sale })} onVoid={(sale) => setModal({ kind: 'void', sale })}
          onChanged={() => setReload((n) => n + 1)} onClose={() => setModal(null)} />
      )}
      {modal?.kind === 'view' && (
        <InvoicePreviewDialog sale={modal.sale} initial={modal.format} canWhatsapp={canWa}
          onWhatsapp={() => setModal({ kind: 'wa', sale: modal.sale })} onClose={() => setModal(null)} />
      )}
      {modal?.kind === 'wa' && <WhatsappDialog sale={modal.sale} onClose={() => setModal(null)} />}
      {modal?.kind === 'edit' && <EditSaleDialog sale={modal.sale} money={money} onClose={() => setModal(null)} onDone={() => done(tt("تم تعديل الفاتورة {0}.", modal.sale.number))} />}
      {modal?.kind === 'void' && <VoidDialog sale={modal.sale} money={money} onClose={() => setModal(null)} onDone={() => done(tt("تم إلغاء الفاتورة {0} وعكس أثرها — السجل محفوظ.", modal.sale.number))} />}
    </div>
  );
}
