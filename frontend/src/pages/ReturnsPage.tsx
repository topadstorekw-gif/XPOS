import { useEffect, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import type { ApiError } from '../api/client';
import { returnsApi } from '../api/ops';
import { productsApi } from '../api/products';
import { useMoney, type Money } from '../auth/company';
import { can } from '../auth/RequireAuth';
import { AppHeader } from '../components/layout/AppHeader';
import { Alert } from '../components/ui/Alert';
import { Button } from '../components/ui/Button';
import { WarrantyLookup } from '../components/warranty/WarrantyLookup';
import type { CatalogProduct, Ref } from '../types/products';
import type { Condition, PurchaseReturnRow, RefundMethod, ReturnInvoice, ReturnLookupRow, SaleReturnRow, WarrantyCard } from '../types/ops';

type Tab = 'sale' | 'history' | 'purchase' | 'warranty';
export const CONDITION: Record<Condition, string> = { resellable: 'صالح لإعادة البيع', inspection: 'تحت الفحص / صيانة', defective: 'تالف' };
const REFUND: Record<RefundMethod, string> = { cash: 'كاش من الوردية', knet: 'كي نت', credit: 'رصيد للعميل' };
const SERVICE: Record<string, string> = { maintenance: 'في الصيانة / الفحص', defective: 'تالف', replacement: 'أُرجع للمورد للاستبدال' };
const IMEI_STATUS: Record<string, string> = {
  in_stock: 'متوفر بالمخزون', sold: 'مباع', reserved_transfer: 'محجوز للنقل', reserved_app: 'محجوز لطلب تطبيق', returned_inspect: 'مرتجع تحت الفحص',
  defective: 'تالف', returned_supplier: 'مرتجع للمورد',
};
const fmtDate = (s?: string | null) => (s ? new Date(s).toLocaleString('en-GB', { dateStyle: 'short', timeStyle: 'short' }) : '—');

export function ReturnsPage() {
  const money = useMoney();
  const tabs = ([
    ['sale', 'مرتجع مبيعات', 'returns.sales'], ['history', 'سجل المرتجعات', 'returns.view'],
    ['purchase', 'إرجاع للمورد', 'returns.purchases'], ['warranty', 'فحص الكفالة', 'returns.view'],
  ] as [Tab, string, string][]).filter((t) => can(t[2]));
  const [tab, setTab] = useState<Tab>(tabs[0]?.[0] ?? 'warranty');

  return (
    <div className="app">
      <AppHeader title="المرتجعات والكفالة" back={<Link to="/apps" className="appbar__back" aria-label="رجوع للتطبيقات">→</Link>} />
      <main className="sales">
        <nav className="ptabs" role="tablist">
          {tabs.map(([k, l]) => <button key={k} type="button" role="tab" className="ptab" aria-selected={tab === k} onClick={() => setTab(k)}>{l}</button>)}
        </nav>
        {tab === 'sale' && <SaleReturnTab money={money} />}
        {tab === 'history' && <HistoryTab money={money} />}
        {tab === 'purchase' && <PurchaseReturnTab money={money} />}
        {tab === 'warranty' && <WarrantyTab money={money} />}
      </main>
    </div>
  );
}

// ------------------------------------------------------------------ sales return
function SaleReturnTab({ money }: { money: Money }) {
  const [q, setQ] = useState('');
  const [hits, setHits] = useState<ReturnLookupRow[] | null>(null);
  const [data, setData] = useState<ReturnInvoice | null>(null);
  const [pick, setPick] = useState<Record<number, { qty: number; condition: Condition }>>({});
  const [method, setMethod] = useState<RefundMethod>('cash');
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<{ tone: 'success' | 'error'; text: string } | null>(null);

  async function search(e?: FormEvent) {
    e?.preventDefault();
    setMsg(null);
    if (q.trim().length < 2) return;
    try {
      const rows = await returnsApi.lookup(q.trim());
      setHits(rows);
      if (rows.length === 1) open(rows[0].id);
    } catch (err) { setMsg({ tone: 'error', text: (err as ApiError).message }); }
  }
  async function open(id: number) {
    setPick({});
    try { setData(await returnsApi.invoice(id)); } catch (err) { setMsg({ tone: 'error', text: (err as ApiError).message }); }
  }

  const inv = data?.invoice;
  const factor = inv ? inv.total / Math.max(inv.items.reduce((s, i) => s + i.line_total, 0), 0.001) : 1;
  const value = inv ? inv.items.reduce((s, i) => (pick[i.id] ? s + (i.line_total / i.quantity) * pick[i.id].qty * factor : s), 0) : 0;
  const debt = Math.min(value, inv?.due_amount ?? 0);
  const refund = value - debt;
  const toggle = (id: number, max: number) => setPick((p) => {
    const n = { ...p };
    if (n[id]) delete n[id]; else n[id] = { qty: max, condition: 'resellable' };
    return n;
  });

  async function submit() {
    if (!inv) return;
    if (!reason.trim()) return setMsg({ tone: 'error', text: 'اكتب سبب الإرجاع' });
    setBusy(true);
    try {
      const r = await returnsApi.createSale({
        sale_invoice_id: inv.id, refund_method: method, reason: reason.trim(),
        items: Object.entries(pick).map(([id, v]) => ({ sale_item_id: Number(id), quantity: v.qty, condition: v.condition })),
      });
      setMsg({ tone: 'success', text: `تم تسجيل المرتجع ${r.number} بقيمة ${money.format(r.total)}${r.refund_amount ? ` — المسترد ${money.format(r.refund_amount)} (${REFUND[r.refund_method]})` : ''}` });
      setReason('');
      open(inv.id);
    } catch (err) { setMsg({ tone: 'error', text: (err as ApiError).message }); } finally { setBusy(false); }
  }

  return (
    <>
      <form className="rbar" onSubmit={search}>
        <div className="field rbar__grow">
          <label className="field__label" htmlFor="rt_q">ابحث برقم الفاتورة أو اسم / هاتف العميل أو IMEI</label>
          <input id="rt_q" className="input" type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder="SAL-B01-… / 9999… / 35…" autoFocus />
        </div>
        <button type="submit" className="btn btn--primary">بحث</button>
      </form>
      {msg && <Alert tone={msg.tone}>{msg.text}</Alert>}
      {hits && !data && (hits.length ? (
        <ul className="rlist">
          {hits.map((h) => (
            <li key={h.id}><button type="button" className="rlist__btn" onClick={() => open(h.id)}>
              <b className="mono" dir="ltr">{h.number}</b><span>{h.customer?.name ?? 'عميل نقدي'} · {fmtDate(h.created_at)}</span>
              <b>{money.format(h.total)}</b>{h.returned_total > 0 && <span className="badge badge--partial">مرتجع {money.format(h.returned_total)}</span>}
            </button></li>
          ))}
        </ul>
      ) : <p className="muted">لا توجد فواتير مطابقة.</p>)}

      {inv && (
        <section className="pbox">
          <div className="pbox__head">
            <h2><span className="mono" dir="ltr">{inv.number}</span> · {inv.customer?.name ?? 'عميل نقدي'}</h2>
            <button type="button" className="btn btn--secondary btn--sm" onClick={() => { setData(null); }}>فاتورة أخرى</button>
          </div>
          <p className="muted">الإجمالي {money.format(inv.total)} · غير مدفوع {money.format(inv.due_amount)} · مرتجع سابقاً {money.format(inv.returned_total)} · {inv.branch.name}</p>
          <ul className="rlines">
            {inv.items.map((i) => {
              const sel = pick[i.id];
              const done = i.returnable <= 0;
              return (
                <li key={i.id} className={`rline${sel ? ' rline--on' : ''}${done ? ' rline--done' : ''}`}>
                  <label className="check">
                    <input type="checkbox" checked={!!sel} disabled={done} onChange={() => toggle(i.id, i.returnable)} />
                    <span><b>{i.product?.name}</b>{i.imei && <small className="mono" dir="ltr"> {i.imei.imei}</small>}</span>
                  </label>
                  <span className="muted">{done ? 'أُرجع بالكامل' : `مباع ${i.quantity} · متاح للإرجاع ${i.returnable}`} · {money.format(i.line_total / i.quantity)}</span>
                  {sel && (
                    <div className="rline__opts">
                      {!i.imei && i.returnable > 1 && (
                        <input className="input input--sm" type="text" inputMode="numeric" min={1} max={i.returnable} step={1} value={sel.qty} aria-label="الكمية"
                          onChange={(e) => setPick((p) => ({ ...p, [i.id]: { ...sel, qty: Math.min(Math.max(Number(e.target.value) || 1, 1), i.returnable) } }))} />
                      )}
                      <div className="seg" role="radiogroup" aria-label="حالة المرتجع">
                        {(Object.keys(CONDITION) as Condition[]).map((c) => (
                          <button key={c} type="button" role="radio" aria-checked={sel.condition === c} className="seg__btn"
                            onClick={() => setPick((p) => ({ ...p, [i.id]: { ...sel, condition: c } }))}>{CONDITION[c]}</button>
                        ))}
                      </div>
                    </div>
                  )}
                </li>
              );
            })}
          </ul>

          {Object.keys(pick).length > 0 && (
            <div className="rsum">
              <div className="kv">
                <div><span>قيمة المرتجع</span><b>{money.format(value)}</b></div>
                {debt > 0 && <div><span>يُخصم من المتبقي على الفاتورة</span><b>{money.format(debt)}</b></div>}
                <div className="kv__grand"><span>المبلغ المسترد</span><b>{money.format(refund)}</b></div>
              </div>
              {refund > 0.0005 && (
                <div className="seg" role="radiogroup" aria-label="طريقة الاسترداد">
                  {(Object.keys(REFUND) as RefundMethod[]).filter((m) => m !== 'credit' || inv.customer).map((m) => (
                    <button key={m} type="button" role="radio" aria-checked={method === m} className="seg__btn" onClick={() => setMethod(m)}>{REFUND[m]}</button>
                  ))}
                </div>
              )}
              <div className="field">
                <label className="field__label" htmlFor="rt_reason">سبب الإرجاع<span className="field__req">*</span></label>
                <input id="rt_reason" className="input" value={reason} onChange={(e) => setReason(e.target.value)} placeholder="عيب مصنعي، لم يعجب العميل…" />
              </div>
              <Button onClick={submit} loading={busy}>تأكيد المرتجع</Button>
            </div>
          )}

          {data.returns.length > 0 && (
            <>
              <h3 className="rsub">مرتجعات سابقة على هذه الفاتورة</h3>
              <ul className="rlist">{data.returns.map((r) => (
                <li key={r.id} className="rlist__row"><b className="mono" dir="ltr">{r.number}</b><span>{r.items.map((x) => x.product?.name + (x.imei ? ` (${x.imei.imei})` : '')).join('، ')}</span><b>{money.format(r.total)}</b><span className="muted">{fmtDate(r.created_at)}</span></li>
              ))}</ul>
            </>
          )}
        </section>
      )}
    </>
  );
}

// ------------------------------------------------------------------ history
function HistoryTab({ money }: { money: Money }) {
  const [input, setInput] = useState('');
  const [search, setSearch] = useState('');
  const [p, setP] = useState(1);
  const [res, setRes] = useState<Awaited<ReturnType<typeof returnsApi.sales>> | null>(null);
  const [purch, setPurch] = useState<PurchaseReturnRow[] | null>(null);
  useEffect(() => { const t = setTimeout(() => { setSearch(input.trim()); setP(1); }, 300); return () => clearTimeout(t); }, [input]);
  useEffect(() => { returnsApi.sales({ search }, p).then(setRes).catch(() => setRes(null)); }, [search, p]);
  useEffect(() => { if (can('purchases.view')) returnsApi.purchases().then((r) => setPurch(r.data)).catch(() => {}); }, []);

  return (
    <>
      <div className="rbar"><div className="field rbar__grow"><label className="field__label" htmlFor="rh_s">بحث</label>
        <input id="rh_s" className="input" type="search" value={input} onChange={(e) => setInput(e.target.value)} placeholder="رقم المرتجع / الفاتورة / العميل / IMEI" /></div></div>
      {res && (
        <section className="rcards">
          <div className="rcard"><span>عدد المرتجعات</span><b>{res.extra.count}</b></div>
          <div className="rcard"><span>قيمة المرتجعات</span><b>{money.format(res.extra.sum)}</b></div>
          <div className="rcard"><span>المسترد نقداً / كي نت</span><b>{money.format(Math.abs(res.extra.refunded))}</b></div>
        </section>
      )}
      <div className="tscroll"><table className="stable stable--always">
        <thead><tr><th>المرتجع</th><th>الفاتورة</th><th>العميل</th><th>الأصناف</th><th className="num">القيمة</th><th>الاسترداد</th><th>بواسطة</th><th>التاريخ</th></tr></thead>
        <tbody>{res?.data.map((r: SaleReturnRow) => (
          <tr key={r.id}>
            <td className="mono" dir="ltr">{r.number}</td><td className="mono" dir="ltr">{r.invoice?.number}</td><td>{r.customer?.name ?? '—'}</td>
            <td>{r.items.map((x) => <div key={x.id}>{x.product?.name}{x.imei && <small className="mono" dir="ltr"> {x.imei.imei}</small>} <span className={`badge badge--${x.condition === 'resellable' ? 'paid' : x.condition === 'defective' ? 'voided' : 'partial'}`}>{CONDITION[x.condition]}</span></div>)}</td>
            <td className="num"><b>{money.format(r.total)}</b></td><td>{r.refund_amount > 0 ? `${money.format(r.refund_amount)} · ${REFUND[r.refund_method]}` : 'خصم من الآجل'}</td>
            <td>{r.user?.name}</td><td>{fmtDate(r.created_at)}</td>
          </tr>
        ))}</tbody>
      </table></div>
      {res && res.meta.last_page > 1 && (
        <nav className="spager"><button type="button" className="btn btn--secondary btn--sm" disabled={p <= 1} onClick={() => setP(p - 1)}>السابق</button>
          <span>صفحة {p} من {res.meta.last_page}</span><button type="button" className="btn btn--secondary btn--sm" disabled={p >= res.meta.last_page} onClick={() => setP(p + 1)}>التالي</button></nav>
      )}
      {purch && purch.length > 0 && (
        <>
          <h3 className="rsub">مرتجعات للموردين</h3>
          <div className="tscroll"><table className="stable stable--always">
            <thead><tr><th>الرقم</th><th>المورد</th><th>الأصناف</th><th className="num">القيمة</th><th>السبب</th><th>التاريخ</th></tr></thead>
            <tbody>{purch.map((r) => (
              <tr key={r.id}><td className="mono" dir="ltr">{r.number}</td><td>{r.supplier?.name}</td>
                <td>{r.items.map((x) => <div key={x.id}>{x.product?.name} × {x.quantity}{x.imei && <small className="mono" dir="ltr"> {x.imei.imei}</small>}</div>)}</td>
                <td className="num"><b>{money.format(r.total)}</b></td><td>{r.reason}</td><td>{fmtDate(r.created_at)}</td></tr>
            ))}</tbody>
          </table></div>
        </>
      )}
    </>
  );
}

// ------------------------------------------------------------------ purchase return
interface PLine { product: CatalogProduct; quantity: number; imeis: string }

function PurchaseReturnTab({ money }: { money: Money }) {
  const [suppliers, setSuppliers] = useState<Ref[]>([]);
  const [supplierId, setSupplierId] = useState('');
  const [q, setQ] = useState('');
  const [found, setFound] = useState<CatalogProduct[]>([]);
  const [lines, setLines] = useState<PLine[]>([]);
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<{ tone: 'success' | 'error'; text: string } | null>(null);
  useEffect(() => { productsApi.suppliers().then(setSuppliers).catch(() => {}); }, []);
  useEffect(() => {
    if (q.trim().length < 2) return setFound([]);
    const ctl = new AbortController();
    const t = setTimeout(() => productsApi.list({ search: q.trim(), category_id: '', brand_id: '', stock: '', status: '' }, 1, ctl.signal).then((r) => setFound(r.data)).catch(() => {}), 250);
    return () => { clearTimeout(t); ctl.abort(); };
  }, [q]);

  const add = (p: CatalogProduct) => { setLines((l) => (l.some((x) => x.product.id === p.id) ? l : [...l, { product: p, quantity: 1, imeis: '' }])); setQ(''); setFound([]); };
  const estimate = lines.reduce((s, l) => s + (l.product.cost_price ?? 0) * (l.product.tracks_imei ? l.imeis.split(/[\s,]+/).filter(Boolean).length : l.quantity), 0);

  async function submit() {
    if (!supplierId || !lines.length || !reason.trim()) return setMsg({ tone: 'error', text: 'اختر المورد وأضف الأصناف واكتب السبب' });
    setBusy(true);
    try {
      const r = await returnsApi.createPurchase({
        supplier_id: Number(supplierId), reason: reason.trim(),
        items: lines.map((l) => (l.product.tracks_imei ? { product_id: l.product.id, imeis: l.imeis.split(/[\s,]+/).filter(Boolean) } : { product_id: l.product.id, quantity: l.quantity })),
      });
      setMsg({ tone: 'success', text: `تم إرجاع البضاعة ${r.number} بقيمة ${money.format(r.total)} — خُصمت من رصيد المورد` });
      setLines([]); setReason('');
    } catch (err) { setMsg({ tone: 'error', text: (err as ApiError).message }); } finally { setBusy(false); }
  }

  return (
    <section className="pbox">
      {msg && <Alert tone={msg.tone}>{msg.text}</Alert>}
      <div className="rbar">
        <div className="field"><label className="field__label" htmlFor="pr_s">المورد</label>
          <select id="pr_s" className="input" value={supplierId} onChange={(e) => setSupplierId(e.target.value)}>
            <option value="">اختر المورد</option>{suppliers.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select></div>
        <div className="field rbar__grow"><label className="field__label" htmlFor="pr_q">أضف صنف (اسم / باركود)</label>
          <input id="pr_q" className="input" type="search" value={q} onChange={(e) => setQ(e.target.value)} />
          {found.length > 0 && <ul className="rlist rlist--pop">{found.slice(0, 8).map((p) => <li key={p.id}><button type="button" className="rlist__btn" onClick={() => add(p)}><b>{p.name}</b><span>{p.tracks_imei ? 'IMEI' : `المتوفر ${p.quantity}`}</span></button></li>)}</ul>}
        </div>
      </div>
      <ul className="rlines">
        {lines.map((l, i) => (
          <li key={l.product.id} className="rline rline--on">
            <b>{l.product.name}</b>
            {l.product.tracks_imei ? (
              <textarea className="input" rows={2} dir="ltr" placeholder="أرقام IMEI (مسح أو لصق، كل رقم بسطر)" value={l.imeis}
                onChange={(e) => setLines((ls) => ls.map((x, j) => (j === i ? { ...x, imeis: e.target.value } : x)))} />
            ) : (
              <input className="input input--sm" type="text" inputMode="numeric" min={1} value={l.quantity} aria-label="الكمية"
                onChange={(e) => setLines((ls) => ls.map((x, j) => (j === i ? { ...x, quantity: Math.max(Number(e.target.value) || 1, 1) } : x)))} />
            )}
            <button type="button" className="btn btn--secondary btn--sm" onClick={() => setLines((ls) => ls.filter((_, j) => j !== i))}>حذف</button>
          </li>
        ))}
      </ul>
      {lines.length > 0 && (
        <div className="rsum">
          {can('products.view_cost') && <p className="muted">القيمة التقديرية بالتكلفة: <b>{money.format(estimate)}</b> (الأجهزة بتكلفتها الفعلية)</p>}
          <div className="field"><label className="field__label" htmlFor="pr_r">السبب<span className="field__req">*</span></label>
            <input id="pr_r" className="input" value={reason} onChange={(e) => setReason(e.target.value)} placeholder="عيب مصنعي / استبدال" /></div>
          <Button onClick={submit} loading={busy}>إرجاع للمورد وخصم الرصيد</Button>
        </div>
      )}
    </section>
  );
}

// ------------------------------------------------------------------ warranty
function WarrantyTab({ money }: { money: Money }) {
  const [code, setCode] = useState('');
  const [card, setCard] = useState<WarrantyCard | null>(null);
  const [error, setError] = useState<string | null>(null);
  async function check(e: FormEvent) {
    e.preventDefault();
    setError(null); setCard(null);
    try { setCard(await returnsApi.warranty(code.trim())); } catch (err) { setError((err as ApiError).message); }
  }
  const w = card?.warranty;

  return (
    <>
      <h2 className="rsub">استعلام سريع بالهاتف أو IMEI / السيريال</h2>
      <WarrantyLookup autoFocus={false} />
      <h2 className="rsub">بطاقة الجهاز ومساره</h2>
      <form className="rbar" onSubmit={check}>
        <div className="field rbar__grow"><label className="field__label" htmlFor="w_c">رقم IMEI أو السيريال (مسح بالباركود)</label>
          <input id="w_c" className="input mono" dir="ltr" value={code} onChange={(e) => setCode(e.target.value)} inputMode="numeric" /></div>
        <button type="submit" className="btn btn--primary" disabled={code.trim().length < 4}>فحص الكفالة</button>
      </form>
      {error && <Alert tone="error">{error}</Alert>}
      {card && (
        <section className={`wcard${w?.active ? ' wcard--on' : ''}`}>
          <div className="wcard__head">
            <div><h2>{card.product?.name}</h2><p className="mono" dir="ltr">{card.imei.imei}{card.imei.imei2 ? ` / ${card.imei.imei2}` : ''}</p></div>
            <span className={`wbadge ${w?.active ? 'wbadge--on' : 'wbadge--off'}`}>{!w?.has ? 'بدون كفالة' : w.active ? 'ضمن الكفالة' : 'خارج الكفالة'}</span>
          </div>
          <dl className="pinfo">
            <div><dt>الحالة الحالية</dt><dd>{IMEI_STATUS[card.imei.status] ?? card.imei.status}</dd></div>
            <div><dt>تاريخ البيع</dt><dd>{fmtDate(card.sold_at)}</dd></div>
            <div><dt>فاتورة البيع</dt><dd className="mono" dir="ltr">{card.sale?.sale?.number ?? '—'}</dd></div>
            <div><dt>العميل</dt><dd>{card.customer ? `${card.customer.name} · ${card.customer.phone ?? ''}` : '—'}</dd></div>
            <div><dt>الكفالة تنتهي</dt><dd>{w?.until ?? '—'}</dd></div>
            <div><dt>المتبقي</dt><dd><b>{w?.days_left != null ? `${w.days_left} يوم` : '—'}</b></dd></div>
            <div><dt>الصيانة / الاستبدال</dt><dd>{card.service ? SERVICE[card.service] : 'لا يوجد'}</dd></div>
          </dl>
          {card.returns.length > 0 && (
            <>
              <h3 className="rsub">مرتجعات هذا الجهاز</h3>
              <ul className="rlist">{card.returns.map((r) => (
                <li key={r.number} className="rlist__row"><b className="mono" dir="ltr">{r.number}</b><span>{CONDITION[r.condition]} · {r.reason}</span><b>{money.format(r.amount)}</b><span className="muted">{fmtDate(r.at)}</span></li>
              ))}</ul>
            </>
          )}
          <h3 className="rsub">مسار الجهاز</h3>
          <ol className="wtrail">{card.history.map((h) => (
            <li key={h.id}><b>{h.event}</b> <span className="muted">{fmtDate(h.created_at)} · {h.branch?.name ?? ''} · {h.user?.name ?? ''}</span>{h.notes && <small> — {h.notes}</small>}</li>
          ))}</ol>
        </section>
      )}
    </>
  );
}
