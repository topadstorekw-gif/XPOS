import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import type { ApiError } from '../api/client';
import { productsApi } from '../api/products';
import { useMoney } from '../auth/company';
import { can } from '../auth/RequireAuth';
import { AppHeader } from '../components/layout/AppHeader';
import { ImeiSourceCard, ImeiTimeline } from '../components/products/ImeiTrace';
import { PriceHistoryDialog } from '../components/products/PriceHistoryDialog';
import { ProductFormDialog } from '../components/products/ProductFormDialog';
import { Alert } from '../components/ui/Alert';
import { Dialog } from '../components/ui/Dialog';
import type { CatalogProduct, ImeiTrace, ProductFilters, ProductSummary, Ref } from '../types/products';
import { GRADE } from '../components/repairs/labels';
import type { Page } from '../types/sales';
import { tt } from '../i18n';

const EMPTY: ProductFilters = { search: '', category_id: '', brand_id: '', stock: '', status: '', spare_part: '' };
const STATUS: { key: ProductFilters['status']; label: string; count: keyof ProductSummary }[] = [
  { key: '', label: tt("الكل"), count: 'all' }, { key: 'active', label: tt("شغال"), count: 'active' }, { key: 'inactive', label: tt("موقوف"), count: 'inactive' },
];
const W_TYPE: Record<string, string> = { agent: tt("وكيل"), local: tt("محلي"), store: tt("متجر") };
/** IMEI / serial-looking search: long code without spaces. */
const looksLikeImei = (s: string) => /^[A-Za-z0-9-]{8,}$/.test(s) && /\d{5,}/.test(s);
const num = new Intl.NumberFormat('en-US', { maximumFractionDigits: 3 });

export function ProductsPage() {
  const money = useMoney();
  const canCost = can('products.view_cost');
  const canToggle = can('products.status');
  const canCreate = can('products.create');
  const canEdit = can('products.update');
  const canImei = can('imei.view');

  const [filters, setFilters] = useState<ProductFilters>(EMPTY);
  const [input, setInput] = useState('');
  const [page, setPage] = useState(1);
  const [result, setResult] = useState<Page<CatalogProduct> | null>(null);
  const [summary, setSummary] = useState<ProductSummary | null>(null);
  const [trace, setTrace] = useState<ImeiTrace | null>(null);
  const [categories, setCategories] = useState<Ref[]>([]);
  const [brands, setBrands] = useState<Ref[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [toggling, setToggling] = useState<number | null>(null);
  const [modal, setModal] = useState<{ kind: 'form'; product?: CatalogProduct } | { kind: 'trace' } | { kind: 'prices'; id: number } | null>(() => {
    const id = Number(new URLSearchParams(location.search).get('price_history'));
    return id > 0 && can('products.view_cost') ? { kind: 'prices', id } : null; // opened from a cost-change alert
  });
  const [reload, setReload] = useState(0);

  useEffect(() => {
    productsApi.categories().then(setCategories).catch(() => {});
    productsApi.brands().then(setBrands).catch(() => {});
  }, [reload]);

  useEffect(() => {
    const t = setTimeout(() => setFilters((f) => (f.search === input.trim() ? f : { ...f, search: input.trim() })), 300);
    return () => clearTimeout(t);
  }, [input]);
  useEffect(() => setPage(1), [filters]);

  useEffect(() => {
    const ac = new AbortController();
    setLoading(true);
    setError(null);
    Promise.all([productsApi.list(filters, page, ac.signal), productsApi.summary(filters, ac.signal)])
      .then(([r, s]) => { setResult(r); setSummary(s); })
      .catch((e) => { if ((e as Error).name !== 'AbortError') setError((e as ApiError).message); })
      .finally(() => { if (!ac.signal.aborted) setLoading(false); });
    return () => ac.abort();
  }, [filters, page, reload]);

  // IMEI search → where did we buy it from
  useEffect(() => {
    setTrace(null);
    if (!canImei || !looksLikeImei(filters.search)) return;
    let alive = true;
    productsApi.trace(filters.search).then((t) => alive && setTrace(t)).catch(() => {});
    return () => { alive = false; };
  }, [filters.search, canImei]);

  const set = useCallback((patch: Partial<ProductFilters>) => setFilters((f) => ({ ...f, ...patch })), []);
  const dirty = JSON.stringify(filters) !== JSON.stringify(EMPTY);

  async function toggle(p: CatalogProduct) {
    setToggling(p.id);
    setNotice(null);
    try {
      const r = await productsApi.setStatus(p.id, !p.is_active);
      setResult((res) => res && { ...res, data: res.data.map((x) => (x.id === p.id ? { ...x, is_active: r.is_active } : x)) });
      setSummary((s) => s && { ...s, active: s.active + (r.is_active ? 1 : -1), inactive: s.inactive + (r.is_active ? -1 : 1) });
      setNotice(r.is_active ? tt("«{0}» شغال الآن ويظهر في نقطة البيع.", p.name) : tt("تم إيقاف «{0}» — لن يظهر في نقطة البيع ولا يمكن بيعه.", p.name));
    } catch (e) {
      setError((e as ApiError).message);
    } finally {
      setToggling(null);
    }
  }

  const rows = result?.data ?? [];
  const meta = result?.meta;

  const statusCtl = (p: CatalogProduct) => canToggle ? (
    <button type="button" role="switch" aria-checked={p.is_active} disabled={toggling === p.id}
      className={`pswitch${p.is_active ? ' is-on' : ''}`} onClick={() => toggle(p)}
      aria-label={`${p.name}: ${p.is_active ? tt("شغال — اضغط للإيقاف") : tt("موقوف — اضغط للتشغيل")}`}>
      <span className="pswitch__track" aria-hidden="true"><span className="pswitch__dot" /></span>
      <span className="pswitch__txt">{p.is_active ? tt("شغال") : tt("موقوف")}</span>
    </button>
  ) : <span className={`badge ${p.is_active ? 'badge--paid' : 'badge--voided'}`}>{p.is_active ? tt("شغال") : tt("موقوف")}</span>;

  const badges = (p: CatalogProduct) => (
    <span className="ptags">
      {p.tracks_imei && <span className="ptag ptag--imei">IMEI</span>}
      {p.condition === 'used' && <span className="badge badge--used">{tt("مستعمل")}</span>}
      {p.is_spare_part && <span className="badge badge--work">{tt("قطعة غيار")}{p.part_grade ? ` · ${GRADE[p.part_grade]}` : ''}</span>}
      {!!p.reserved && <span className="ptag">{tt("محجوز للصيانة {0}", num.format(p.reserved))}</span>}
      {p.warranty_period && <span className="ptag ptag--war">{tt("كفالة")} {W_TYPE[p.warranty_type ?? ''] ?? ''} {p.warranty_period}{p.warranty_unit === 'months' ? tt("ش") : tt("ي")}</span>}
    </span>
  );
  /** amount without the currency glued to it: the number stays on one line, the currency small after it */
  const amt = (v: number) => (
    <span className="amt" dir="ltr"><b>{money.format(v).replace(/[\u2066\u2069]/g, '').replace(` ${money.currency}`, '')}</b><small>{money.currency}</small></span>
  );
  const qtyCls = (p: CatalogProduct) => (p.quantity <= 0 ? 'qty qty--out' : p.quantity <= p.alert_quantity ? 'qty qty--low' : 'qty');
  const thumb = (p: CatalogProduct) => p.image_url ? <img className="pthumb" src={p.image_url} alt="" loading="lazy" /> : <span className="pthumb pthumb--none" aria-hidden="true">{p.name.slice(0, 1)}</span>;
  const costTotal = (p: CatalogProduct) => (
    <span className="ctot"><span className="ctot__f" dir="ltr">{num.format(p.quantity)} × {num.format(p.cost_price ?? 0)} =</span> <b>{money.format(p.cost_total ?? 0)}</b></span>
  );

  return (
    <div className="app">
      <AppHeader title={tt("المنتجات")} back={<Link to="/apps" className="appbar__back" aria-label={tt("رجوع للتطبيقات")}>→</Link>} />
      <main className="sales">
        <div className="cust__top">
          <label className="cust__search">
            <span className="visually-hidden">{tt("بحث في المنتجات")}</span>
            <input className="input" type="search" value={input} onChange={(e) => setInput(e.target.value)} placeholder={tt("ابحث باسم المنتج، الباركود أو رقم IMEI")} autoComplete="off" />
          </label>
          {can('stocktake.view') && <Link to="/stocktakes" className="btn btn--secondary cust__add">{tt("الجرد")}</Link>}
          {canCreate && <button type="button" className="btn btn--primary cust__add" onClick={() => setModal({ kind: 'form' })}>{tt("+ إضافة منتج")}</button>}
        </div>

        <section className="pfilters" aria-label={tt("فلاتر")}>
          <label className="field">
            <span className="field__label">{tt("الماركة")}</span>
            <select className="select" value={filters.brand_id} onChange={(e) => set({ brand_id: e.target.value })}>
              <option value="">{tt("كل الماركات")}</option>
              {brands.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
          </label>
          <label className="field">
            <span className="field__label">{tt("القسم")}</span>
            <select className="select" value={filters.category_id} onChange={(e) => set({ category_id: e.target.value })}>
              <option value="">{tt("كل الأقسام")}</option>
              {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </select>
          </label>
          <label className="field">
            <span className="field__label">{tt("النوع")}</span>
            <select className="select" value={filters.spare_part ?? ''} onChange={(e) => set({ spare_part: e.target.value as ProductFilters['spare_part'] })}>
              <option value="">{tt("كل المنتجات")}</option>
              <option value="1">{tt("قطع الغيار")}</option>
              <option value="0">{tt("بدون قطع الغيار")}</option>
            </select>
          </label>
          <div className="field">
            <span className="field__label">{tt("حالة التشغيل")}</span>
            <div className="seg" role="radiogroup" aria-label={tt("حالة التشغيل")}>
              {STATUS.map((s) => (
                <button key={s.key || 'all'} type="button" role="radio" aria-checked={filters.status === s.key} className="seg__btn" onClick={() => set({ status: s.key })}>
                  {s.label} <span className="seg__n">{summary ? (summary[s.count] as number) : ''}</span>
                </button>
              ))}
            </div>
          </div>
          {dirty && <button type="button" className="link-btn pfilters__clear" onClick={() => { setInput(''); setFilters(EMPTY); }}>{tt("مسح الفلاتر")}</button>}
        </section>

        <section className="kpis" aria-label={tt("ملخص النتائج")}>
          <div className="kpi"><span>{tt("المنتجات المعروضة")}</span><b>{summary?.shown ?? '—'}</b></div>
          <div className="kpi"><span>{tt("إجمالي الكميات")}</span><b>{summary ? num.format(summary.total_quantity) : '—'}</b></div>
          {canCost && <div className="kpi kpi--cost"><span>{tt("إجمالي قيمة الشراء")}</span><b>{summary?.total_cost != null ? money.format(summary.total_cost) : '—'}</b></div>}
        </section>

        {trace && <ImeiSourceCard trace={trace} onDetails={() => setModal({ kind: 'trace' })} />}
        {notice && <Alert tone="success">{notice}</Alert>}
        {error && <Alert tone="error">{error}</Alert>}

        <div className={`slist${loading ? ' slist--loading' : ''}`} aria-busy={loading}>
          {!loading && !rows.length && !error && <p className="slist__empty">{tt("لا توجد منتجات مطابقة.")}</p>}
          {rows.length > 0 && (
            <>
              <table className="stable ptbl">
                <thead>
                  <tr>
                    <th>{tt("المنتج")}</th><th>{tt("القسم / الماركة")}</th>
                    {canCost && <th className="num">{tt("سعر الشراء")}</th>}
                    <th className="num">{tt("سعر البيع")}</th><th className="num">{tt("الكمية المتوفرة")}</th>
                    {canCost && <th className="num">{tt("مجموع الشراء (الكمية × السعر)")}</th>}
                    <th>{tt("الحالة")}</th>{canEdit && <th></th>}
                  </tr>
                </thead>
                <tbody>
                  {rows.map((p) => (
                    <tr key={p.id} className={p.is_active ? undefined : 'is-off'}>
                      <td>
                        <div className="pcell">{thumb(p)}<div><b>{p.name}</b><small dir="ltr" className="mono">{p.barcode ?? '—'}</small>{badges(p)}</div></div>
                      </td>
                      <td>{p.category?.name ?? '—'}<small>{p.brand?.name ?? ''}</small></td>
                      {canCost && <td className="num">{money.format(p.cost_price ?? 0)}</td>}
                      <td className="num">{money.format(p.price)}</td>
                      <td className="num"><span className={qtyCls(p)}>{num.format(p.quantity)}</span></td>
                      {canCost && <td className="num">{costTotal(p)}</td>}
                      <td>{statusCtl(p)}</td>
                      {canEdit && <td><button type="button" className="btn btn--secondary btn--sm" onClick={() => setModal({ kind: 'form', product: p })}>{tt("تعديل")}</button>
                        {canCost && <button type="button" className="link-btn" onClick={() => setModal({ kind: 'prices', id: p.id })}>{tt("سجل الأسعار")}</button>}</td>}
                    </tr>
                  ))}
                </tbody>
              </table>

              <ul className="plcards">
                {rows.map((p) => (
                  <li key={p.id} className={`plcard${p.is_active ? '' : ' is-off'}`}>
                    <div className="plcard__head">
                      {thumb(p)}
                      <div className="plcard__id">
                        <b className="plcard__name"><bdi>{p.name}</bdi></b>
                        {p.barcode && <span className="plcard__code mono"><bdi dir="ltr">{p.barcode}</bdi></span>}
                        <span className="plcard__cat">{[p.category?.name, p.brand?.name].filter((x, i, a) => x && a.indexOf(x) === i).join(' · ') || '—'}</span>
                      </div>
                    </div>
                    {badges(p)}
                    <dl className="plcard__nums">
                      <div><dt>{tt("سعر البيع")}</dt><dd>{amt(p.price)}</dd></div>
                      {canCost && <div><dt>{tt("سعر الشراء")}</dt><dd>{amt(p.cost_price ?? 0)}</dd></div>}
                      <div><dt>{tt("الكمية")}</dt><dd><span className={qtyCls(p)}>{num.format(p.quantity)}</span></dd></div>
                    </dl>
                    {canCost && (
                      <div className="plcard__total">
                        <span>{tt("مجموع الشراء")} <small dir="ltr">{num.format(p.quantity)} × {num.format(p.cost_price ?? 0)}</small></span>
                        {amt(p.cost_total ?? 0)}
                      </div>
                    )}
                    <div className="plcard__foot">
                      {statusCtl(p)}
                      {canEdit && <button type="button" className="btn btn--secondary btn--sm" onClick={() => setModal({ kind: 'form', product: p })}>{tt("تعديل")}</button>}
                      {canCost && <button type="button" className="btn btn--secondary btn--sm" onClick={() => setModal({ kind: 'prices', id: p.id })}>{tt("سجل الأسعار")}</button>}
                    </div>
                  </li>
                ))}
              </ul>
            </>
          )}
        </div>

        {meta && meta.last_page > 1 && (
          <nav className="spager" aria-label={tt("الصفحات")}>
            <button type="button" className="btn btn--secondary btn--sm" disabled={page <= 1 || loading} onClick={() => setPage((p) => p - 1)}>{tt("السابق")}</button>
            <span>{tt("صفحة")} {meta.current_page} {tt("من")} {meta.last_page} · {meta.total} {tt("منتج")}</span>
            <button type="button" className="btn btn--secondary btn--sm" disabled={page >= meta.last_page || loading} onClick={() => setPage((p) => p + 1)}>{tt("التالي")}</button>
          </nav>
        )}
      </main>

      {modal?.kind === 'form' && (
        <ProductFormDialog product={modal.product} onClose={() => setModal(null)}
          onSaved={(m) => { setModal(null); setNotice(m); setReload((n) => n + 1); }} />
      )}
      {modal?.kind === 'prices' && <PriceHistoryDialog productId={modal.id} money={money} onClose={() => setModal(null)} />}
      {modal?.kind === 'trace' && trace && (
        <Dialog title={tt("حركة IMEI {0}", trace.imei.imei)} onClose={() => setModal(null)} wide>
          <ImeiSourceCard trace={trace} />
          <ImeiTimeline trace={trace} />
        </Dialog>
      )}
    </div>
  );
}
