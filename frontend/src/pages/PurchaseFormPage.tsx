import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { requestEnvelope, type ApiError } from '../api/client';
import { purchasesApi, suppliersApi } from '../api/suppliers';
import { round, useMoney } from '../auth/company';
import { can } from '../auth/RequireAuth';
import { getSession } from '../auth/session';
import { AppHeader } from '../components/layout/AppHeader';
import { SupplierFormDialog } from '../components/suppliers/SupplierFormDialog';
import { Alert } from '../components/ui/Alert';
import { Button } from '../components/ui/Button';
import type { CatalogProduct } from '../types/products';
import type { PayMethod, PurchasePayStatus, SupplierRow } from '../types/suppliers';
import { duplicates, parseCodes } from '../utils/barcode';
import { isoDate } from '../utils/print';
import { MediaButton } from '../components/media/MediaButton';
import type { MediaPick } from '../types/media';
import { tt, listSep } from '../i18n';

interface Line { key: number; product: CatalogProduct; qty: string; cost: string; imeis: string; dual: boolean; imeis2: string }

/** Weighted average cost = (oldQty×oldCost + newQty×newCost) / (oldQty+newQty). */
export function wac(oldQty: number, oldCost: number, qty: number, cost: number): number {
  const base = Math.max(oldQty, 0);
  return base + qty > 0 ? (base * oldCost + qty * cost) / (base + qty) : cost;
}

export function PurchaseFormPage() {
  const money = useMoney();
  const navigate = useNavigate();
  const [params] = useSearchParams();
  const me = getSession();
  const seeCost = can('products.view_cost');
  const [branches, setBranches] = useState<{ id: number; name: string }[]>(me?.branch ? [me.branch] : []);
  const [branchId, setBranchId] = useState(String(me?.branch?.id ?? ''));
  const [suppliers, setSuppliers] = useState<SupplierRow[]>([]);
  const [supplierId, setSupplierId] = useState(params.get('supplier') ?? '');
  const [addingSupplier, setAddingSupplier] = useState(false);
  const [invoiceDate, setInvoiceDate] = useState(isoDate(new Date()));
  const [dueDate, setDueDate] = useState('');
  const [ref, setRef] = useState('');
  const [notes, setNotes] = useState('');
  const [discount, setDiscount] = useState('');
  const [pay, setPay] = useState<PurchasePayStatus>('paid');
  const [paid, setPaid] = useState('');
  const [method, setMethod] = useState<PayMethod>('cash');
  const [file, setFile] = useState<File | null>(null);
  const [libFile, setLibFile] = useState<MediaPick | null>(null); // invoice picked from the media library
  const [preview, setPreview] = useState<string | null>(null);
  const [lines, setLines] = useState<Line[]>([]);
  const [q, setQ] = useState('');
  const [hits, setHits] = useState<CatalogProduct[]>([]);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [apiError, setApiError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const keyRef = useRef(1);
  const searchRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    suppliersApi.all().then(setSuppliers).catch(() => {});
    if (can('branches.view')) purchasesApi.branches().then((b) => { setBranches(b); if (!branchId && b[0]) setBranchId(String(b[0].id)); }).catch(() => {});
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  // product search by name / barcode (debounced)
  useEffect(() => {
    const term = q.trim();
    if (!term) { setHits([]); return; }
    const ac = new AbortController();
    const t = setTimeout(() => {
      requestEnvelope<CatalogProduct[]>(`/products?search=${encodeURIComponent(term)}&per_page=8${branchId ? `&branch_id=${branchId}` : ''}`, { signal: ac.signal })
        .then((r) => setHits(r.data)).catch(() => {});
    }, 200);
    return () => { clearTimeout(t); ac.abort(); };
  }, [q, branchId]);

  useEffect(() => {
    if (!file || !file.type.startsWith('image/')) { setPreview(null); return; }
    const u = URL.createObjectURL(file);
    setPreview(u);
    return () => URL.revokeObjectURL(u);
  }, [file]);

  function add(p: CatalogProduct) {
    setLines((ls) => {
      const found = ls.find((l) => l.product.id === p.id);
      if (found && !p.tracks_imei) return ls.map((l) => (l === found ? { ...l, qty: String(Number(l.qty || 0) + 1) } : l));
      if (found) return ls;
      return [...ls, { key: keyRef.current++, product: p, qty: p.tracks_imei ? '0' : '1', cost: p.cost_price != null ? String(p.cost_price) : '', imeis: '', dual: false, imeis2: '' }];
    });
    setQ('');
    setHits([]);
    searchRef.current?.focus();
  }
  const upd = (key: number, patch: Partial<Line>) => {
    setLines((ls) => ls.map((l) => {
      if (l.key !== key) return l;
      const n = { ...l, ...patch };
      if (patch.imeis !== undefined && l.product.tracks_imei) n.qty = String(parseCodes(patch.imeis).length);
      return n;
    }));
    setErrors({});
  };

  const subtotal = useMemo(() => round(lines.reduce((s, l) => s + Number(l.qty || 0) * Number(l.cost || 0), 0), money.decimals), [lines, money.decimals]);
  const disc = Number(discount || 0);
  const total = round(Math.max(subtotal - disc, 0), money.decimals);
  const paidAmount = pay === 'paid' ? total : pay === 'credit' ? 0 : Number(paid || 0);
  const due = round(total - paidAmount, money.decimals);

  async function submit(e: FormEvent) {
    e.preventDefault();
    const errs: Record<string, string> = {};
    if (!supplierId) errs.supplier = tt("اختر المورد");
    if (!branchId) errs.branch = tt("اختر الفرع");
    if (!lines.length) errs.lines = tt("أضف منتجاً واحداً على الأقل");
    lines.forEach((l) => {
      const codes = parseCodes(l.imeis);
      if (!(Number(l.qty) > 0)) errs[`q${l.key}`] = l.product.tracks_imei ? tt("أدخل أرقام IMEI (الكمية = عدد الأرقام)") : tt("الكمية غير صحيحة");
      if (!(Number(l.cost) >= 0) || l.cost === '') errs[`c${l.key}`] = tt("أدخل سعر الشراء");
      const codes2 = l.dual ? parseCodes(l.imeis2) : [];
      if (l.product.tracks_imei && duplicates([...codes, ...codes2]).length) errs[`q${l.key}`] = tt("أرقام مكررة: {0}", duplicates([...codes, ...codes2]).join(listSep));
      else if (l.dual && codes2.length !== codes.length) errs[`q${l.key}`] = tt("عدد IMEI2 ({0}) يجب أن يساوي عدد IMEI1 ({1}) وبنفس الترتيب", codes2.length, codes.length);
    });
    if (disc < 0 || disc > subtotal) errs.discount = tt("الخصم غير صحيح");
    if (pay === 'partial' && !(paidAmount > 0 && paidAmount < total)) errs.paid = tt("أدخل المبلغ المدفوع (أقل من الإجمالي)");
    if (pay !== 'paid' && !dueDate) errs.due = tt("حدد تاريخ الاستحقاق");
    setErrors(errs);
    if (Object.keys(errs).length) return;

    const form = new FormData();
    form.append('supplier_id', supplierId);
    form.append('branch_id', branchId);
    form.append('invoice_date', invoiceDate);
    if (dueDate) form.append('due_date', dueDate);
    if (ref.trim()) form.append('supplier_reference', ref.trim());
    if (notes.trim()) form.append('notes', notes.trim());
    form.append('discount', String(disc));
    form.append('paid_amount', String(paidAmount));
    if (paidAmount > 0) form.append('payment_method', method);
    form.append('items', JSON.stringify(lines.map((l) => ({
      product_id: l.product.id, quantity: Number(l.qty), unit_cost: Number(l.cost),
      ...(l.product.tracks_imei ? { imeis: parseCodes(l.imeis) } : {}),
      ...(l.product.tracks_imei && l.dual ? { imeis2: parseCodes(l.imeis2) } : {}),
    }))));
    if (file) form.append('attachment', file);
    else if (libFile) form.append('attachment_media_id', String(libFile.id));

    setBusy(true);
    setApiError(null);
    try {
      const r = await purchasesApi.create(form);
      navigate(`/purchases?created=${encodeURIComponent(r.number)}`);
    } catch (err) {
      const a = err as ApiError;
      setApiError(a.message + (Object.keys(a.fieldErrors).length ? ' — ' + Object.values(a.fieldErrors).join(listSep) : ''));
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="app">
      <AppHeader title={tt("فاتورة مشتريات جديدة")} back={<Link to="/purchases" className="appbar__back" aria-label={tt("رجوع للمشتريات")}>→</Link>} />
      <main className="sales">
        <form className="pform" onSubmit={submit} noValidate>
          {apiError && <Alert tone="error">{apiError}</Alert>}

          <section className="pbox">
            <h2 className="pbox__title">{tt("بيانات الفاتورة")}</h2>
            <div className="pgrid">
              <div className="field">
                <label className="field__label" htmlFor="pf_sup">{tt("المورد")}<span className="field__req">*</span></label>
                <div className="inline">
                  <select id="pf_sup" className="input" value={supplierId} onChange={(e) => { setSupplierId(e.target.value); setErrors({}); }} aria-invalid={!!errors.supplier}>
                    <option value="">{tt("— اختر المورد —")}</option>
                    {suppliers.map((s) => <option key={s.id} value={s.id}>{s.name}{s.phone ? ` · ${s.phone}` : ''}</option>)}
                  </select>
                  {can('suppliers.manage') && <button type="button" className="btn btn--secondary" onClick={() => setAddingSupplier(true)}>{tt("+ جديد")}</button>}
                </div>
                {errors.supplier && <span className="field__error">{errors.supplier}</span>}
              </div>
              {branches.length > 1 && (
                <div className="field">
                  <label className="field__label" htmlFor="pf_br">{tt("الفرع المستلم")}<span className="field__req">*</span></label>
                  <select id="pf_br" className="input" value={branchId} onChange={(e) => setBranchId(e.target.value)}>
                    {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                  </select>
                </div>
              )}
              <div className="field"><label className="field__label" htmlFor="pf_date">{tt("تاريخ الفاتورة")}</label><input id="pf_date" type="date" className="input" value={invoiceDate} onChange={(e) => setInvoiceDate(e.target.value)} /></div>
              <div className="field"><label className="field__label" htmlFor="pf_ref">{tt("رقم فاتورة المورد")} <span className="field__opt">{tt("(اختياري)")}</span></label><input id="pf_ref" className="input input--ltr" value={ref} onChange={(e) => setRef(e.target.value)} /></div>
            </div>
          </section>

          <section className="pbox">
            <h2 className="pbox__title">{tt("المنتجات")} <span>{lines.length}</span></h2>
            <div className="psearch">
              <input ref={searchRef} className="input" type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={tt("ابحث بالاسم أو امسح الباركود ثم Enter")}
                aria-label={tt("بحث عن منتج")} autoComplete="off"
                onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); const exact = hits.find((h) => h.barcode === q.trim()) ?? (hits.length === 1 ? hits[0] : undefined); if (exact) add(exact); } }} />
              {hits.length > 0 && (
                <ul className="psearch__hits" role="listbox">
                  {hits.map((h) => (
                    <li key={h.id}><button type="button" onClick={() => add(h)}>
                      <b>{h.name}</b><small dir="ltr" className="mono">{h.barcode ?? ''}</small>
                      <small>{tt("متوفر:")} {h.quantity}{h.tracks_imei ? ' · IMEI' : ''}{!h.is_active ? tt(" · موقوف") : ''}</small>
                    </button></li>
                  ))}
                </ul>
              )}
            </div>
            {errors.lines && <span className="field__error">{errors.lines}</span>}

            {lines.length > 0 && (
              <ul className="plines">
                {lines.map((l) => {
                  const qty = Number(l.qty || 0);
                  const cost = Number(l.cost || 0);
                  const oldCost = l.product.cost_price ?? 0;
                  const avg = wac(l.product.quantity, oldCost, qty, cost);
                  const codes = parseCodes(l.imeis);
                  return (
                    <li key={l.key} className="pline">
                      <div className="pline__head">
                        <div><b>{l.product.name}</b>{l.product.barcode && <small className="mono" dir="ltr">{l.product.barcode}</small>}</div>
                        <button type="button" className="btn btn--secondary btn--sm" onClick={() => setLines((ls) => ls.filter((x) => x.key !== l.key))} aria-label={tt("حذف {0}", l.product.name)}>{tt("✕ حذف")}</button>
                      </div>
                      <div className="pline__grid">
                        <div className="field">
                          <label className="field__label" htmlFor={`q${l.key}`}>{tt("الكمية")}</label>
                          <input id={`q${l.key}`} className="input input--ltr" inputMode="decimal" value={l.qty} readOnly={l.product.tracks_imei}
                            onChange={(e) => upd(l.key, { qty: e.target.value })} aria-invalid={!!errors[`q${l.key}`]} />
                        </div>
                        <div className="field">
                          <label className="field__label" htmlFor={`c${l.key}`}>{tt("سعر الشراء للوحدة")}</label>
                          <input id={`c${l.key}`} className="input input--ltr" inputMode="decimal" value={l.cost} onChange={(e) => upd(l.key, { cost: e.target.value })} aria-invalid={!!errors[`c${l.key}`]} />
                          {errors[`c${l.key}`] && <span className="field__error">{errors[`c${l.key}`]}</span>}
                        </div>
                        <div className="pline__tot"><span>{tt("الإجمالي")}</span><b>{money.format(round(qty * cost, money.decimals))}</b></div>
                      </div>
                      {seeCost && qty > 0 && (
                        <p className="wac">
                          {tt("متوسط التكلفة الجديد:")} <b>{money.format(round(avg, money.decimals))}</b>
                          <small> = ({l.product.quantity} × {oldCost} + {qty} × {cost}) ÷ {Math.max(l.product.quantity, 0) + qty}</small>
                        </p>
                      )}
                      {l.product.tracks_imei && (
                        <>
                          <label className="check pline__dual">
                            <input type="checkbox" checked={l.dual} onChange={(e) => upd(l.key, { dual: e.target.checked })} />
                            <span>{tt("جهاز شريحتين (IMEI1 + IMEI2)")}</span>
                          </label>
                          <div className={l.dual ? 'pline__imeis pline__imeis--two' : 'pline__imeis'}>
                            <div className="field">
                              <label className="field__label" htmlFor={`i${l.key}`}>{l.dual ? 'IMEI1' : tt("أرقام IMEI / Serial")} {tt("(رقم في كل سطر) — العدد:")} <b>{codes.length}</b></label>
                              <textarea id={`i${l.key}`} className="input textarea mono" dir="ltr" rows={3} value={l.imeis} onChange={(e) => upd(l.key, { imeis: e.target.value })} />
                            </div>
                            {l.dual && (
                              <div className="field">
                                <label className="field__label" htmlFor={`i2${l.key}`}>{tt("IMEI2 بنفس الترتيب — العدد:")} <b>{parseCodes(l.imeis2).length}</b></label>
                                <textarea id={`i2${l.key}`} className="input textarea mono" dir="ltr" rows={3} value={l.imeis2} onChange={(e) => upd(l.key, { imeis2: e.target.value })} />
                              </div>
                            )}
                          </div>
                          {l.dual && codes.length > 0 && (
                            <ol className="pline__pairs mono" dir="ltr">
                              {codes.map((c, i) => <li key={c + i}><b>{c}</b><span>{parseCodes(l.imeis2)[i] ?? '—'}</span></li>)}
                            </ol>
                          )}
                        </>
                      )}
                      {errors[`q${l.key}`] && <span className="field__error">{errors[`q${l.key}`]}</span>}
                    </li>
                  );
                })}
              </ul>
            )}
          </section>

          <div className="pform__cols">
            <section className="pbox">
              <h2 className="pbox__title">{tt("الدفع والاستحقاق")}</h2>
              <div className="seg" role="radiogroup" aria-label={tt("حالة الدفع")}>
                {([['paid', tt("مدفوعة")], ['partial', tt("جزئي")], ['credit', tt("آجل")]] as [PurchasePayStatus, string][]).map(([k, l]) => (
                  <button key={k} type="button" role="radio" aria-checked={pay === k} className="seg__btn" onClick={() => { setPay(k); setErrors({}); }}>{l}</button>
                ))}
              </div>
              {pay === 'partial' && (
                <div className="field"><label className="field__label" htmlFor="pf_paid">{tt("المبلغ المدفوع")}</label>
                  <input id="pf_paid" className="input input--ltr" inputMode="decimal" value={paid} onChange={(e) => setPaid(e.target.value)} aria-invalid={!!errors.paid} />
                  {errors.paid && <span className="field__error">{errors.paid}</span>}</div>
              )}
              {paidAmount > 0 && (
                <div className="seg" role="radiogroup" aria-label={tt("طريقة الدفع")}>
                  {([['cash', tt("كاش")], ['knet', tt("كي نت")], ['transfer', tt("تحويل")]] as [PayMethod, string][]).map(([k, l]) => (
                    <button key={k} type="button" role="radio" aria-checked={method === k} className="seg__btn" onClick={() => setMethod(k)}>{l}</button>
                  ))}
                </div>
              )}
              <div className="field"><label className="field__label" htmlFor="pf_due">{tt("تاريخ الاستحقاق")}{pay !== 'paid' && <span className="field__req">*</span>}</label>
                <input id="pf_due" type="date" className="input" value={dueDate} onChange={(e) => setDueDate(e.target.value)} aria-invalid={!!errors.due} />
                {errors.due && <span className="field__error">{errors.due}</span>}</div>
              <div className="field"><label className="field__label" htmlFor="pf_disc">{tt("خصم على الفاتورة")} <span className="field__opt">{tt("(اختياري)")}</span></label>
                <input id="pf_disc" className="input input--ltr" inputMode="decimal" value={discount} onChange={(e) => setDiscount(e.target.value)} />
                {errors.discount && <span className="field__error">{errors.discount}</span>}</div>
              <div className="field"><label className="field__label" htmlFor="pf_notes">{tt("ملاحظات")} <span className="field__opt">{tt("(اختياري)")}</span></label>
                <textarea id="pf_notes" className="input textarea" rows={2} value={notes} onChange={(e) => setNotes(e.target.value)} /></div>
            </section>

            <section className="pbox">
              <h2 className="pbox__title">{tt("صورة / ملف الفاتورة")}</h2>
              <div className="mfield">
                <label className="attach">
                  <input type="file" accept="image/*,application/pdf" onChange={(e) => { setFile(e.target.files?.[0] ?? null); setLibFile(null); }} />
                  <span className="btn btn--secondary">{file || libFile ? tt("تغيير — من الجهاز") : tt("⬆ من الجهاز")}</span>
                </label>
                <MediaButton accept="any" className="btn btn--secondary" onPick={(l) => { setLibFile(l[0] ?? null); setFile(null); }} />
              </div>
              <span className="muted">{file ? file.name : libFile ? libFile.name : tt("JPG / PNG / PDF حتى 8MB")}</span>
              {preview && <img className="attach__img" src={preview} alt={tt("معاينة فاتورة المورد")} />}
              {libFile?.kind === 'image' && libFile.url && <img className="attach__img" src={libFile.url} alt={tt("معاينة فاتورة المورد")} />}
              {file && !preview && <p className="attach__pdfname">📄 {file.name}</p>}
              {libFile?.kind === 'pdf' && <p className="attach__pdfname">📄 {libFile.name}</p>}
              {(file || libFile) && <button type="button" className="link-btn" onClick={() => { setFile(null); setLibFile(null); }}>{tt("إزالة الملف")}</button>}

              <dl className="totals">
                <dt>{tt("المجموع")}</dt><dd>{money.format(subtotal)}</dd>
                {disc > 0 && <><dt>{tt("الخصم")}</dt><dd>− {money.format(disc)}</dd></>}
                <dt className="totals__grand">{tt("الإجمالي")}</dt><dd className="totals__grand">{money.format(total)}</dd>
                <dt>{tt("المدفوع")}</dt><dd>{money.format(paidAmount)}</dd>
                <dt>{tt("المتبقي (يضاف لرصيد المورد)")}</dt><dd className={due > 0 ? 'due' : ''}>{money.format(due)}</dd>
              </dl>
              <Button type="submit" block loading={busy} loadingText={tt("جارٍ الحفظ والاعتماد…")}>{tt("حفظ واعتماد")}</Button>
              <small className="muted">{tt("عند الاعتماد: يُضاف المخزون، تُثبّت أرقام IMEI، يُحدَّث متوسط التكلفة ورصيد المورد.")}</small>
            </section>
          </div>
        </form>
      </main>
      {addingSupplier && <SupplierFormDialog onClose={() => setAddingSupplier(false)} onSaved={(s) => { setSuppliers((x) => [...x, s]); setSupplierId(String(s.id)); setAddingSupplier(false); }} />}
    </div>
  );
}
