import { useEffect, useState, type FormEvent } from 'react';
import type { ApiError } from '../../api/client';
import { salesApi } from '../../api/sales';
import { round, type Money } from '../../auth/company';
import { deviceCodesText } from '../../lib/deviceCodes';
import { currentPayments, CUSTOMER_METHODS, isElectronic, methodLabel, type PaymentMethod } from '../../lib/paymentMethods';
import type { SaleDetail, SaleRow } from '../../types/sales';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { TextField } from '../ui/TextField';
import { tt } from '../../i18n';
import { Icon } from '../ui/Icon';

interface Line {
  key: string; product_id: number; name: string;
  /** the device number sent back (IMEI1, or the serial of a serial-only device) + its labelled numbers for display */
  imei: string | null; codes: string;
  quantity: string; unit_price: string; discount: number;
  /** warranty chosen at sale, sent back unchanged so an edit never drops it */
  warranty_days: number | null; warranty_until: string | null; warranty_terms: string | null;
}

/** a payment on the invoice: its method and reference are sent back as they are unless edited here */
interface Pay { key: number; method: PaymentMethod; amount: string; reference: string }

const num = (v: string) => (v.trim() === '' ? 0 : Number(v));

/** Edit after issue (sales.update): quantities, prices, invoice discount, payments + mandatory reason. */
export function EditSaleDialog({ sale, money, onDone, onClose }: { sale: SaleRow; money: Money; onDone: () => void; onClose: () => void }) {
  const [detail, setDetail] = useState<SaleDetail | null>(null);
  const [lines, setLines] = useState<Line[]>([]);
  const [discount, setDiscount] = useState('0');
  const [pays, setPays] = useState<Pay[]>([]);
  const [reason, setReason] = useState('');
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [apiError, setApiError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    salesApi.show(sale.id).then((d) => {
      setDetail(d);
      setLines(d.items.map((i) => ({
        key: String(i.id), product_id: i.product_id, name: i.product.name, imei: i.imei?.imei ?? null, codes: deviceCodesText(i.imei),
        quantity: String(Number(i.quantity)), unit_price: Number(i.unit_price).toFixed(money.decimals), discount: Number(i.discount),
        warranty_days: i.warranty_days ?? null, warranty_until: i.warranty_until ? String(i.warranty_until).slice(0, 10) : null,
        warranty_terms: i.warranty_terms ?? null,
      })));
      const lineDisc = d.items.reduce((s, i) => s + Number(i.discount), 0);
      setDiscount(round(Number(d.discount) - lineDisc, money.decimals).toFixed(money.decimals));
      setPays(currentPayments(d.payments).map((p) => ({ key: p.id, method: p.method, amount: p.amount.toFixed(money.decimals), reference: p.reference ?? '' })));
    }).catch((e) => setApiError((e as ApiError).message));
  }, [sale.id, money.decimals]);

  const gross = lines.reduce((s, l) => s + num(l.quantity) * num(l.unit_price) - l.discount, 0);
  const total = round(gross - num(discount), money.decimals);
  const paid = round(pays.reduce((s, p) => s + num(p.amount), 0), money.decimals);
  const electronic = round(pays.reduce((s, p) => s + (isElectronic(p.method) ? num(p.amount) : 0), 0), money.decimals);
  const due = round(total - paid, money.decimals);
  const set = (key: string, patch: Partial<Line>) => setLines((ls) => ls.map((l) => (l.key === key ? { ...l, ...patch } : l)));
  const setPay = (key: number, patch: Partial<Pay>) => setPays((ps) => ps.map((p) => (p.key === key ? { ...p, ...patch } : p)));
  const addPay = () => setPays((ps) => [...ps, { key: Math.min(0, ...ps.map((p) => p.key)) - 1, method: 'cash', amount: due > 0 ? due.toFixed(money.decimals) : '', reference: '' }]);

  async function submit(e: FormEvent) {
    e.preventDefault();
    const errs: Record<string, string> = {};
    if (!lines.length) errs.lines = tt("الفاتورة يجب أن تحتوي على صنف واحد على الأقل");
    lines.forEach((l) => {
      if (!(num(l.quantity) > 0)) errs['q' + l.key] = tt("كمية غير صحيحة");
      if (Number.isNaN(num(l.unit_price)) || num(l.unit_price) < 0) errs['p' + l.key] = tt("سعر غير صحيح");
    });
    if (total < 0) errs.discount = tt("الخصم أكبر من قيمة الفاتورة");
    if (pays.some((p) => !(num(p.amount) >= 0))) errs.payments = tt("قيمة غير صحيحة");
    else if (electronic > total + 0.0005) errs.payments = tt("المبالغ غير النقدية أكبر من المطلوب ({0})", money.format(Math.max(total, 0)));
    else if (due > 0 && !detail?.customer) errs.payments = tt("المتبقي يتطلب عميلاً على الفاتورة");
    if (!reason.trim()) errs.reason = tt("يرجى إدخال سبب التعديل");
    setErrors(errs);
    if (Object.keys(errs).length) return;

    setBusy(true);
    setApiError(null);
    try {
      await salesApi.update(sale.id, {
        customer_id: detail?.customer?.id ?? null,
        discount: num(discount),
        edit_reason: reason.trim(),
        items: lines.map((l) => ({
          product_id: l.product_id,
          ...(l.imei ? { imeis: [l.imei] } : { quantity: num(l.quantity) }),
          unit_price: num(l.unit_price), discount: l.discount || undefined,
          warranty_days: l.warranty_days, warranty_terms: l.warranty_terms,
        })),
        payments: pays.filter((p) => num(p.amount) > 0).map((p) => ({ method: p.method, amount: num(p.amount), reference: p.reference.trim() || undefined })),
      });
      onDone();
    } catch (err) {
      setApiError((err as ApiError).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={tt("تعديل الفاتورة {0}", sale.number)} onClose={onClose} wide>
      {!detail && !apiError ? <p className="preview__loading">{tt("جارٍ التحميل…")}</p> : (
        <form className="form" onSubmit={submit} noValidate>
          {apiError && <Alert tone="error">{apiError}</Alert>}
          <Alert tone="warning">{tt("التعديل يعكس أثر الفاتورة الأصلية ثم يطبّق القيم الجديدة، ويُسجَّل في سجل النشاط مع السبب.")}</Alert>
          <ul className="elines">
            {lines.map((l) => (
              <li key={l.key} className="eline">
                <div className="eline__name">{l.name}{l.imei && <span className="imeis__chip" dir="ltr">{l.codes || l.imei}</span>}</div>
                {!!l.warranty_days && (
                  <span className="field__hint">
                    {tt("الضمان")} {l.warranty_days} {tt("يوم حتى")} <bdi dir="ltr">{l.warranty_until ?? ''}</bdi>
                    {l.warranty_terms && <> · {tt("شروط الضمان:")} <bdi>{l.warranty_terms}</bdi></>}
                  </span>
                )}
                <div className="eline__fields">
                  <label className="field">
                    <span className="field__label">{tt("الكمية")}</span>
                    <input className="input input--ltr" inputMode="decimal" value={l.quantity} disabled={!!l.imei}
                      aria-invalid={errors['q' + l.key] ? true : undefined} onChange={(e) => set(l.key, { quantity: e.target.value })} />
                  </label>
                  <label className="field">
                    <span className="field__label">{tt("السعر")}</span>
                    <input className="input input--ltr" inputMode="decimal" value={l.unit_price}
                      aria-invalid={errors['p' + l.key] ? true : undefined} onChange={(e) => set(l.key, { unit_price: e.target.value })} />
                  </label>
                  <button type="button" className="line__del" onClick={() => setLines((ls) => ls.filter((x) => x.key !== l.key))}>{tt("حذف")}</button>
                </div>
                {(errors['q' + l.key] || errors['p' + l.key]) && <span className="field__error">{errors['q' + l.key] ?? errors['p' + l.key]}</span>}
              </li>
            ))}
          </ul>
          {errors.lines && <span className="field__error">{errors.lines}</span>}
          <TextField id="e_discount" label={tt("خصم الفاتورة")} value={discount} onChange={setDiscount} error={errors.discount} ltr inputMode="decimal" />
          <div className="field">
            <span className="field__label">{tt("المدفوعات")}</span>
            {pays.length > 0 && (
              <ul className="epays">
                {pays.map((p) => (
                  <li key={p.key} className="epays__row">
                    <select className="select" aria-label={tt("طريقة الدفع")} value={p.method}
                      onChange={(e) => setPay(p.key, { method: e.target.value as PaymentMethod, ...(e.target.value === 'cash' ? { reference: '' } : {}) })}>
                      {CUSTOMER_METHODS.map((m) => <option key={m} value={m}>{methodLabel(m)}</option>)}
                    </select>
                    <input className="input input--ltr" inputMode="decimal" aria-label={tt("المبلغ")} value={p.amount}
                      aria-invalid={!(num(p.amount) >= 0) || undefined} onChange={(e) => setPay(p.key, { amount: e.target.value })} />
                    <button type="button" className="line__del" onClick={() => setPays((ps) => ps.filter((x) => x.key !== p.key))}>{tt("حذف")}</button>
                    {isElectronic(p.method) && (
                      <input className="input input--ltr epays__ref" maxLength={100} autoComplete="off" placeholder={tt("رقم العملية (اختياري)")}
                        aria-label={tt("رقم العملية (اختياري)")} value={p.reference} onChange={(e) => setPay(p.key, { reference: e.target.value })} />
                    )}
                  </li>
                ))}
              </ul>
            )}
            <button type="button" className="btn btn--secondary btn--sm" onClick={addPay}><Icon name="plus" size={18} />{tt("إضافة دفعة")}</button>
          </div>
          {errors.payments && <span className="field__error">{errors.payments}</span>}
          <dl className="totals">
            <dt className="totals__grand">{tt("الإجمالي الجديد")}</dt><dd className="totals__grand">{money.format(Math.max(total, 0))}</dd>
            <dt>{tt("المدفوع")}</dt><dd>{money.format(paid)}</dd>
            <dt>{due >= 0 ? tt("المتبقي على العميل") : tt("الباقي للعميل")}</dt><dd className={due > 0 ? 'totals__disc' : ''}>{money.format(Math.abs(due))}</dd>
          </dl>
          <TextField id="edit_reason" label={tt("سبب التعديل")} value={reason} onChange={setReason} error={errors.reason} required autoComplete="off" />
          <Button type="submit" block loading={busy} loadingText={tt("جارٍ الحفظ…")}>{tt("حفظ التعديل")}</Button>
        </form>
      )}
    </Dialog>
  );
}
