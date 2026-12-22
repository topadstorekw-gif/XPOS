import { useEffect, useState } from 'react';
import { branchesApi } from '../api/admin';
import type { ApiError } from '../api/client';
import { posApi } from '../api/pos';
import { usedApi } from '../api/used';
import { useMoney } from '../auth/company';
import { can } from '../auth/RequireAuth';
import { getSession } from '../auth/session';
import { AppHeader, BackLink } from '../components/layout/AppHeader';
import { ImeiLabelButton } from '../components/products/ImeiLabelButton';
import { Alert } from '../components/ui/Alert';
import { UsedEditDialog } from '../components/used/UsedEditDialog';
import { UsedFormDialog } from '../components/used/UsedFormDialog';
import { deviceCodesText } from '../lib/deviceCodes';
import type { Page } from '../types/sales';
import type { UsedCounts, UsedDevice, UsedState } from '../types/used';
import { tt } from '../i18n';
import { AppIcon } from '../components/ui/AppIcon';
import { Icon } from '../components/ui/Icon';

const STATES: [UsedState | '', string][] = [['', tt("الكل")], ['available', tt("متاح للبيع")], ['sold', tt("مباع")], ['returned', tt("مرتجع")]];
const BADGE: Record<UsedState, [string, string]> = { available: [tt("متاح للبيع"), 'badge--avail'], sold: [tt("مباع"), 'badge--sold'], returned: [tt("مرتجع"), 'badge--ret'] };
const fmtD = (s: string) => new Date(s).toLocaleDateString('en-GB');

/**
 * قسم المستعمل: used devices bought in this branch — filter by state, search by name / IMEI / serial / customer, buy a new one.
 * Owners / company managers open on their own branch (where a used purchase is booked) and can switch branch or see all of them.
 */
export function UsedPage() {
  const money = useMoney();
  const me = getSession();
  const allBranches = !!me?.all_branches;
  const homeId = me?.branch ? String(me.branch.id) : '';
  const [branch, setBranch] = useState(allBranches ? homeId : ''); // '' = all branches (branch users: their own, set by the server)
  const [branches, setBranches] = useState<{ id: number; name: string }[]>([]);
  const branchId = allBranches && branch ? Number(branch) : undefined;
  const showBranch = allBranches && !branch; // all branches: each card says which branch bought it
  const [status, setStatus] = useState<UsedState | ''>('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [data, setData] = useState<Page<UsedDevice> | null>(null);
  const [counts, setCounts] = useState<UsedCounts | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [reload, setReload] = useState(0);
  const [adding, setAdding] = useState(false);
  const [editing, setEditing] = useState<UsedDevice | null>(null);
  const [cashOpen, setCashOpen] = useState<boolean | null>(null);

  useEffect(() => { if (allBranches && can('branches.view')) branchesApi.list().then(setBranches).catch(() => {}); }, [allBranches]);
  useEffect(() => { setPage(1); }, [status, search, branch]);
  useEffect(() => {
    const ac = new AbortController();
    const t = setTimeout(() => {
      setLoading(true);
      const f = { search: search.trim(), branch_id: branchId };
      Promise.all([usedApi.list({ ...f, status }, page, ac.signal), usedApi.counts(f, ac.signal)])
        .then(([d, c]) => { setData(d); setCounts(c); setError(null); })
        .catch((e) => (e as Error).name !== 'AbortError' && setError((e as ApiError).message))
        .finally(() => setLoading(false));
    }, search ? 250 : 0);
    return () => { clearTimeout(t); ac.abort(); };
  }, [status, search, page, reload, branchId]);

  function openAdd() {
    setNotice(null);
    if (can('cash.open_close')) posApi.cashSession().then((s) => setCashOpen(!!s)).catch(() => setCashOpen(null));
    setAdding(true);
  }

  return (
    <div className="app">
      <AppHeader title={tt("قسم المستعمل")} back={<BackLink to="/apps" label={tt("رجوع للتطبيقات")} />} />
      <main className="sales used">
        <div className="used__bar">
          <input className="input" type="search" value={search} onChange={(e) => setSearch(e.target.value)} dir="auto"
            placeholder={tt("ابحث بالاسم أو IMEI / السيريال أو اسم العميل")} aria-label={tt("بحث في الأجهزة المستعملة")} />
          {allBranches && branches.length > 1 && (
            <select className="select used__branch" value={branch} onChange={(e) => setBranch(e.target.value)} aria-label={tt("الفرع")}>
              <option value="">{tt("كل الفروع")}</option>
              {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
          )}
          {can('used.create') && <button type="button" className="btn btn--primary" onClick={openAdd}><Icon name="plus" size={18} />{tt("إضافة شراء مستعمل")}</button>}
        </div>
        <div className="chips" role="tablist" aria-label={tt("الحالة")}>
          {STATES.map(([k, l]) => (
            <button key={k || 'all'} type="button" role="tab" aria-selected={status === k} className={`chip${status === k ? ' is-on' : ''}`} onClick={() => setStatus(k)}>
              {l}{counts ? ` (${k ? counts[k] : counts.all})` : ''}
            </button>
          ))}
        </div>
        {counts?.capital != null && (
          <div className="used__cap"><span>{tt("رأس مال المستعمل المتاح (بسعر الشراء)")}</span><b>{money.format(counts.capital)}</b></div>
        )}
        {notice && <Alert tone="success">{notice}</Alert>}
        {error && <Alert tone="error">{error}</Alert>}
        {loading && !data ? <p className="muted">{tt("جارٍ التحميل…")}</p> : data && data.data.length === 0 ? (
          <p className="muted">{tt("لا توجد أجهزة مستعملة")}{search ? tt(" مطابقة") : tt(" بعد")}.</p>
        ) : data && (
          <ul className="used__list">
            {data.data.map((d) => {
              // written off in a stocktake: not a customer return
              const [label, cls] = d.imei?.status === 'lost' ? [tt("مفقود في الجرد"), 'badge--unpaid'] : BADGE[d.state];
              const codes = deviceCodesText(d.imei);
              return (
                <li key={d.id} className="ucard">
                  <span className="ucard__img">{d.image_url ? <img src={d.image_url} alt={d.name} loading="lazy" /> : <AppIcon id="used" size={56} />}</span>
                  <div className="ucard__body">
                    <div className="ucard__top"><b dir="auto">{d.name}</b><span className={`badge ${cls}`}>{label}</span></div>
                    {showBranch && d.branch && <div className="ucard__meta ucard__branch">{tt("الفرع: {0}", d.branch)}</div>}
                    {codes && <div className="ucard__codes">{codes}</div>}
                    <div className="ucard__meta">
                      {[d.ram && `RAM ${d.ram}`, d.source, tt("من: {0}{1}", d.seller.name, d.seller.phone ? ` (${d.seller.phone})` : '')].filter(Boolean).join(' · ')}
                    </div>
                    <div className="ucard__money">
                      {d.cost != null && <span>{tt("الشراء")} <b>{money.format(d.cost)}</b></span>}
                      <span>{tt("البيع")} <b>{money.format(d.sale?.price ?? d.sale_price)}</b></span>
                      {d.sale?.profit != null && <span>{tt("الربح")} <b>{money.format(d.sale.profit)}</b></span>}
                    </div>
                    {d.sale && (
                      <div className="ucard__meta">
                        {tt("بيع")} <bdi>{d.sale.invoice.number}</bdi> · <bdi>{fmtD(d.sale.date)}</bdi>{d.sale.customer ? ` · ${d.sale.customer.name}` : ''}{d.sale.cashier ? ` · ${d.sale.cashier}` : ''}
                        {d.sale.warranty ? tt(" · ضمان {0} يوم حتى ", d.sale.warranty.period) : tt(" · بدون ضمان")}{d.sale.warranty && <bdi>{d.sale.warranty.until}</bdi>}
                      </div>
                    )}
                    <div className="ucard__meta"><bdi>{d.number}</bdi> · <bdi>{fmtD(d.created_at)}</bdi>{d.user ? ` · ${d.user}` : ''}</div>
                    <div className="ucard__act">
                      {can('used.update') && <button type="button" className="btn btn--secondary btn--sm" onClick={() => setEditing(d)}>{tt("تعديل")}</button>}
                      {d.imei && <ImeiLabelButton by={{ ids: [d.imei.id] }} label={tt("ملصق")} onError={setError} />}
                    </div>
                  </div>
                </li>
              );
            })}
          </ul>
        )}
        {data && data.meta.last_page > 1 && (
          <nav className="spager" aria-label={tt("الصفحات")}>
            <button type="button" className="btn btn--secondary btn--sm" disabled={page <= 1 || loading} onClick={() => setPage((p) => p - 1)}>{tt("السابق")}</button>
            <span>{tt("صفحة")} {data.meta.current_page} {tt("من")} {data.meta.last_page} · {data.meta.total} {tt("جهاز")}</span>
            <button type="button" className="btn btn--secondary btn--sm" disabled={page >= data.meta.last_page || loading} onClick={() => setPage((p) => p + 1)}>{tt("التالي")}</button>
          </nav>
        )}
      </main>
      {adding && (
        <UsedFormDialog money={money} cashOpen={cashOpen} onClose={() => setAdding(false)}
          onSaved={(d) => {
            setAdding(false); setNotice(tt("تم تسجيل {0} — {1}. الجهاز متاح الآن في نقطة البيع تحت «قسم المستعمل».", d.number, d.name));
            if (branch && branch !== homeId) setBranch(homeId); // booked to the user's own branch: show it there
            setReload((n) => n + 1);
          }} />
      )}
      {editing && (
        <UsedEditDialog money={money} device={editing} onClose={() => setEditing(null)}
          onSaved={() => { setEditing(null); setNotice(tt("تم الحفظ.")); setReload((n) => n + 1); }} />
      )}
    </div>
  );
}
