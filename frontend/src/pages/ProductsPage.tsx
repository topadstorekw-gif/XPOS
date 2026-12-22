import { useCallback, useEffect, useState } from 'react';
import { Link, useLocation } from 'react-router-dom';
import type { ApiError } from '../api/client';
import { productsApi } from '../api/products';
import { useMoney } from '../auth/company';
import { can } from '../auth/RequireAuth';
import { AppHeader, BackLink } from '../components/layout/AppHeader';
import { ImeiSourceCard, ImeiTimeline } from '../components/products/ImeiTrace';
import { DeviceLabelsDialog } from '../components/products/DeviceLabelsDialog';
import { PriceHistoryDialog } from '../components/products/PriceHistoryDialog';
import { ProductFormDialog } from '../components/products/ProductFormDialog';
import { ProductPanel } from '../components/products/ProductPanel';
import { Alert } from '../components/ui/Alert';
import { Dialog } from '../components/ui/Dialog';
import { Icon } from '../components/ui/Icon';
import { useMedia } from '../hooks/useMedia';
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

  // opened from the search box or a notification: /products?search=…&stock=low
  const [filters, setFilters] = useState<ProductFilters>(() => {
    const q = new URLSearchParams(location.search);
    const stock = q.get('stock') ?? '';
    return { ...EMPTY, search: q.get('search')?.trim() ?? '', stock: (['in', 'low', 'out'].includes(stock) ? stock : '') as ProductFilters['stock'] };
  });
  const [input, setInput] = useState(filters.search);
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
  const [modal, setModal] = useState<{ kind: 'form'; product?: CatalogProduct } | { kind: 'trace' } | { kind: 'prices'; id: number } | { kind: 'devices'; product?: CatalogProduct } | null>(() => {
    const id = Number(new URLSearchParams(location.search).get('price_history'));
    return id > 0 && can('products.view_cost') ? { kind: 'prices', id } : null; // opened from a cost-change alert
  });
  const [reload, setReload] = useState(0);
  // details: beside the table on wide screens (the first product opens by itself), a dialog on the rest
  const wide = useMedia('(min-width: 1240px)');
  const [selected, setSelected] = useState<number | null>(null);
  const [panelOff, setPanelOff] = useState(false);
  const urlSearch = new URLSearchParams(useLocation().search).get('search')?.trim();
  useEffect(() => { if (urlSearch) { setInput(urlSearch); setFilters((f) => ({ ...f, search: urlSearch })); } }, [urlSearch]);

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
  const qtyCls = (p: CatalogProduct) => (p.quantity <= 0 ? 'qty qty--out' : p.quantity <= p.alert_quantity ? 'qty qty--low' : 'qty');
  const qtyText = (p: CatalogProduct) => (p.quantity <= 0 ? tt("نفد") : num.format(p.quantity));
  const thumb = (p: CatalogProduct) => p.image_url ? <img className="pthumb" src={p.image_url} alt="" loading="lazy" /> : <span className="pthumb pthumb--none" aria-hidden="true">{p.name.slice(0, 1)}</span>;

  const shown = rows.find((p) => p.id === selected) ?? null;
  const side = wide && !panelOff ? shown ?? rows[0] ?? null : null;
  const open = (p: CatalogProduct) => { setSelected(p.id); setPanelOff(false); };
  const panel = (p: CatalogProduct, inDialog: boolean) => (
    <ProductPanel key={p.id} product={p} money={money} version={reload} badges={badges(p)} status={statusCtl(p)} onError={setError}
      onClose={inDialog ? undefined : () => { setSelected(null); setPanelOff(true); }}
      onDevices={() => setModal({ kind: 'devices', product: p })}
      onEdit={canEdit ? () => setModal({ kind: 'form', product: p }) : undefined}
      onPrices={canCost ? () => setModal({ kind: 'prices', id: p.id }) : undefined} />
  );
  const HEALTH: { key: 'in' | 'low' | 'out'; label: string }[] = [
    { key: 'in', label: tt("متوفر") }, { key: 'low', label: tt("كمية قليلة") }, { key: 'out', label: tt("نفد") },
  ];

  return (
    <div className="app">
      <AppHeader title={tt("المنتجات")} back={<BackLink to="/apps" label={tt("رجوع للتطبيقات")} />} />
      <div className={`prods${side ? ' prods--panel' : ''}`}>
      <main className="prods__main">
        <div className="ptop">
          <label className="ptop__search">
            <Icon name="scan" size={22} />
            <span className="visually-hidden">{tt("بحث في المنتجات")}</span>
            <input type="search" value={input} onChange={(e) => setInput(e.target.value)} placeholder={tt("ابحث بالاسم أو الباركود أو IMEI")} autoComplete="off" />
          </label>
          {can('stocktake.view') && <Link to="/stocktakes" className="btn btn--secondary"><Icon name="clip" size={20} /><span>{tt("الجرد")}</span></Link>}
          {canImei && <button type="button" className="btn btn--secondary" onClick={() => setModal({ kind: 'devices' })}><Icon name="print" size={20} /><span>{tt("طباعة ملصقات")}</span></button>}
          {canCreate && <button type="button" className="btn btn--primary" onClick={() => setModal({ kind: 'form' })}><Icon name="plus" size={20} /><span>{tt("إضافة منتج")}</span></button>}
        </div>

        <section className="phealth" aria-label={tt("ملخص المخزون")}>
          {canCost && <div><small>{tt("قيمة المخزون بسعر الشراء")}</small><b className="phealth__v">{summary?.total_cost != null ? <><small>{money.currency}</small> {money.amount(summary.total_cost)}</> : '—'}</b></div>}
          <div><small>{tt("القطع")}</small><b className="phealth__v">{summary ? num.format(summary.total_quantity) : '—'}</b></div>
          <div className="phealth__levels">
            <span className="phealth__bar" aria-hidden="true">{summary && HEALTH.map((h) => summary[h.key] > 0 && <i key={h.key} className={`is-${h.key}`} style={{ flexGrow: summary[h.key] }} />)}</span>
            <span className="phealth__keys">
              {HEALTH.map((h) => (
                <button key={h.key} type="button" aria-pressed={filters.stock === h.key} onClick={() => set({ stock: filters.stock === h.key ? '' : h.key })}>
                  <i className={`is-${h.key}`} />{summary?.[h.key] ?? '—'} {h.label}
                </button>
              ))}
            </span>
          </div>
        </section>

        <section className="pbar" aria-label={tt("فلاتر")}>
          <div className="pbar__chips">
            <button type="button" className="chip" aria-pressed={!filters.category_id && !filters.spare_part} onClick={() => set({ category_id: '', spare_part: '' })}>{tt("الكل")}</button>
            {categories.map((c) => (
              <button key={c.id} type="button" className="chip" aria-pressed={filters.category_id === String(c.id)} onClick={() => set({ category_id: filters.category_id === String(c.id) ? '' : String(c.id), spare_part: '' })}>{c.name}</button>
            ))}
            <button type="button" className="chip" aria-pressed={filters.spare_part === '1'} onClick={() => set({ spare_part: filters.spare_part === '1' ? '' : '1', category_id: '' })}>{tt("قطع الغيار")}</button>
          </div>
          <div className="pbar__selects">
            <select className="select" aria-label={tt("الماركة")} value={filters.brand_id} onChange={(e) => set({ brand_id: e.target.value })}>
              <option value="">{tt("كل الماركات")}</option>
              {brands.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
            <select className="select" aria-label={tt("حالة التشغيل")} value={filters.status} onChange={(e) => set({ status: e.target.value as ProductFilters['status'] })}>
              {STATUS.map((x) => <option key={x.key || 'all'} value={x.key}>{x.key ? `${x.label}${summary ? ` (${summary[x.count] as number})` : ''}` : tt("شغال وموقوف")}</option>)}
            </select>
            {dirty && <button type="button" className="link-btn" onClick={() => { setInput(''); setFilters(EMPTY); }}>{tt("مسح الفلاتر")}</button>}
          </div>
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
                    <th>{tt("المنتج")}</th><th className="ptbl__sec">{tt("القسم")}</th>
                    {canCost && <th className="num">{tt("الشراء")}</th>}
                    <th className="num">{tt("البيع")}</th><th>{tt("الكمية")}</th>
                    {canCost && <th className="num ptbl__total">{tt("قيمة الشراء")}</th>}
                    <th>{canToggle ? tt("شغال") : tt("الحالة")}</th>
                  </tr>
                </thead>
                <tbody>
                  {rows.map((p) => (
                    <tr key={p.id} className={`srow${p.is_active ? '' : ' is-off'}${side?.id === p.id ? ' is-on' : ''}`} onClick={() => open(p)}>
                      <td>
                        <div className="pcell">{thumb(p)}<div>
                          <button type="button" className="pcell__name" onClick={(e) => { e.stopPropagation(); open(p); }}><bdi>{p.name}</bdi></button>
                          <small dir="ltr">{p.barcode ?? p.sku ?? '—'}</small>{p.condition === 'used' && <span className="badge badge--used">{tt("مستعمل")}</span>}
                        </div></div>
                      </td>
                      <td className="ptbl__sec">{p.category?.name ?? '—'}<small>{p.brand?.name ?? ''}</small></td>
                      {canCost && <td className="num ptbl__cost">{money.amount(p.cost_price ?? 0)}</td>}
                      <td className="num"><b>{money.amount(p.price)}</b></td>
                      <td><span className={qtyCls(p)}>{qtyText(p)}</span></td>
                      {canCost && <td className="num ptbl__total">{money.amount(p.cost_total ?? 0)}</td>}
                      <td onClick={(e) => e.stopPropagation()}>{statusCtl(p)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>

              <ul className="plcards">
                {rows.map((p) => (
                  <li key={p.id}>
                    <button type="button" className={`plcard${p.is_active ? '' : ' is-off'}`} onClick={() => open(p)}>
                      {thumb(p)}
                      <span className="plcard__id">
                        <b><bdi>{p.name}</bdi></b>
                        <small>{p.condition === 'used' && <span className="badge badge--used">{tt("مستعمل")}</span>}{!p.is_active && <span className="badge badge--voided">{tt("موقوف")}</span>}{[p.category?.name, p.brand?.name].filter((x, i, a) => x && a.indexOf(x) === i).join(' · ') || p.barcode || '—'}</small>
                        {canCost && <small>{tt("الشراء")} <span dir="ltr">{money.amount(p.cost_price ?? 0)}</span></small>}
                      </span>
                      <span className="plcard__end"><b dir="ltr">{money.amount(p.price)}</b><span className={qtyCls(p)}>{p.quantity <= 0 ? tt("نفد") : tt("متوفر {0}", num.format(p.quantity))}</span></span>
                    </button>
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
      {side && <aside className="prods__side" aria-label={tt("تفاصيل المنتج")}>{panel(side, false)}</aside>}
      </div>

      {!wide && shown && <Dialog title={tt("تفاصيل المنتج")} onClose={() => setSelected(null)}>{panel(shown, true)}</Dialog>}
      {modal?.kind === 'devices' && <DeviceLabelsDialog product={modal.product} onClose={() => setModal(null)} />}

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
