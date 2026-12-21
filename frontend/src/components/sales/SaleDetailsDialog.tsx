import { useEffect, useRef, useState, type FormEvent } from 'react';
import { newKey, type ApiError } from '../../api/client';
import { salesApi } from '../../api/sales';
import type { Money } from '../../auth/company';
import { round } from '../../auth/company';
import { currentPayments, CUSTOMER_METHODS, methodLabel, paymentRef, type PaymentMethod } from '../../lib/paymentMethods';
import type { InvoiceFormat } from '../../types/pos';
import type { SaleDetail, SaleRow } from '../../types/sales';
import { openExternal, printHtml, savePdf } from '../../utils/print';
import { MethodPicker, ReferenceField } from '../pos/MethodPicker';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { SOURCE_LABELS, StatusBadge } from './StatusBadge';
import { tt } from '../../i18n';
import { deviceCodes } from '../../lib/deviceCodes';

const ORDER_TYPES = { in_store: tt("داخل المحل"), pickup: tt("استلام من الفرع"), delivery: tt("توصيل") } as const;
const FORMAT_LABEL: Record<InvoiceFormat, string> = { a4: 'A4', '80mm': '80mm' };

const fmtDate = (s: string) => new Date(s).toLocaleString('en-GB', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false });

interface Props {
  row: SaleRow;
  money: Money;
  canPay: boolean;
  canWhatsapp: boolean;
  canEdit: boolean;
  canVoid: boolean;
  onEdit: (sale: SaleDetail) => void;
  onVoid: (sale: SaleDetail) => void;
  /** the invoice changed here (a payment): refresh the list behind */
  onChanged: () => void;
  onClose: () => void;
}

/** Sale details: invoice, customer, lines (IMEI), money; print / PDF / WhatsApp / pay the due. */
export function SaleDetailsDialog({ row, money, canPay, canWhatsapp, canEdit, canVoid, onEdit, onVoid, onChanged, onClose }: Props) {
  const [sale, setSale] = useState<SaleDetail | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [format, setFormat] = useState<InvoiceFormat>('a4');
  const [busy, setBusy] = useState<'print' | 'pdf' | null>(null);
  const docs = useRef<Partial<Record<InvoiceFormat, string>>>({});

  useEffect(() => {
    let alive = true;
    salesApi.show(row.id).then((s) => alive && setSale(s)).catch((e) => alive && setError((e as ApiError).message));
    return () => { alive = false; };
  }, [row.id]);

  async function getDoc(f: InvoiceFormat): Promise<string> {
    return (docs.current[f] ??= await salesApi.document(row.id, f));
  }

  async function run(kind: 'print' | 'pdf') {
    setBusy(kind);
    setError(null);
    setNotice(null);
    try {
      const html = await getDoc(format);
      if (kind === 'print') printHtml(html);
      else if (savePdf(html, tt("فاتورة-{0}-{1}", row.number, FORMAT_LABEL[format]), format) === 'dialog') {
        setNotice(tt("اختر «حفظ كـ PDF» من نافذة الطباعة لتحميل الفاتورة."));
      }
    } catch (e) {
      setError((e as ApiError).message);
    } finally {
      setBusy(null);
    }
  }

  function whatsapp() {
    if (!sale) return;
    const link = `${sale.public_url}${sale.public_url.includes('?') ? '&' : '?'}f=${format}`;
    const lines = [
      tt("فاتورة رقم: {0}", sale.number),
      tt("التاريخ: {0}", fmtDate(sale.created_at)),
      sale.customer ? tt("العميل: {0}", sale.customer.name) : null,
      tt("الإجمالي: {0}", money.format(sale.total)),
      tt("المدفوع: {0}", money.format(sale.paid_amount)),
      sale.due_amount > 0 ? tt("المتبقي: {0}", money.format(sale.due_amount)) : null,
      tt("عرض الفاتورة ({0}): {1}", FORMAT_LABEL[format], link),
      sale.branch ? `— ${sale.branch.name}` : null,
    ].filter(Boolean).join('\n');
    openExternal(`https://wa.me/${sale.whatsapp_phone ?? ''}?text=${encodeURIComponent(lines)}`);
  }

  const live = sale?.status === 'completed';
  // after an edit: what the invoice holds now, not every reversed row (a voided one lists the payment and its refund)
  const shownPays = !sale ? [] : live ? currentPayments(sale.payments) : sale.payments.filter((p) => p.amount !== 0);
  const address = sale?.customer?.address || sale?.delivery_address;

  return (
    <Dialog title={tt("فاتورة {0}", row.number)} onClose={onClose} xl
      footer={
        <div className="sdet__foot">
          <div className="seg" role="radiogroup" aria-label={tt("صيغة الفاتورة")}>
            <button type="button" role="radio" aria-checked={format === 'a4'} className="seg__btn" onClick={() => setFormat('a4')}>A4</button>
            <button type="button" role="radio" aria-checked={format === '80mm'} className="seg__btn" onClick={() => setFormat('80mm')}>{tt("حراري 80mm")}</button>
          </div>
          <div className="sdet__acts">
            <Button data-autofocus loading={busy === 'print'} loadingText={tt("جارٍ التجهيز…")} disabled={busy !== null} onClick={() => run('print')}>
              {tt("طباعة")} {FORMAT_LABEL[format]}
            </Button>
            <Button variant="secondary" loading={busy === 'pdf'} loadingText={tt("جارٍ التجهيز…")} disabled={busy !== null} onClick={() => run('pdf')}>
              {tt("تحميل / إرسال PDF")}
            </Button>
            {canWhatsapp && (
              <Button variant="secondary" className="sdet__wa" disabled={!sale} onClick={whatsapp}>{tt("واتساب")}</Button>
            )}
          </div>
        </div>
      }>
      {error && <Alert tone="error">{error}</Alert>}
      {notice && <Alert tone="success">{notice}</Alert>}
      {!sale && !error && <p className="sdet__loading">{tt("جارٍ تحميل الفاتورة…")}</p>}

      {sale && (
        <div className="sdet">
          <section className="sdet__box" aria-label={tt("بيانات الفاتورة")}>
            <dl className="sdet__grid">
              <div><dt>{tt("رقم الفاتورة")}</dt><dd className="mono" dir="ltr">{sale.number}</dd></div>
              <div><dt>{tt("التاريخ")}</dt><dd className="mono" dir="ltr">{fmtDate(sale.created_at)}</dd></div>
              <div><dt>{tt("الحالة")}</dt><dd><StatusBadge sale={sale} /></dd></div>
              <div><dt>{tt("الفرع")}</dt><dd>{sale.branch?.name ?? '—'}</dd></div>
              <div><dt>{tt("الكاشير")}</dt><dd>{sale.user?.name ?? '—'}</dd></div>
              <div><dt>{tt("المصدر / النوع")}</dt><dd>{SOURCE_LABELS[sale.source] ?? sale.source} · {ORDER_TYPES[sale.order_type] ?? sale.order_type}</dd></div>
            </dl>
            {sale.status === 'voided' && (
              <p className="sdet__void">{tt("ملغاة")}{sale.voided_by ? tt(" بواسطة {0}", sale.voided_by.name) : ''}{sale.void_reason ? ` — ${sale.void_reason}` : ''}</p>
            )}
          </section>

          <section className="sdet__box" aria-label={tt("العميل")}>
            <h3 className="sdet__h">{tt("العميل")}</h3>
            {sale.customer ? (
              <dl className="sdet__grid">
                <div><dt>{tt("الاسم")}</dt><dd>{sale.customer.name}</dd></div>
                <div><dt>{tt("الهاتف")}</dt><dd>{sale.customer.phone ? <a href={`tel:${sale.customer.phone}`} dir="ltr">{sale.customer.phone}</a> : '—'}</dd></div>
                <div className="sdet__wide"><dt>{tt("العنوان")}</dt><dd>{address || '—'}</dd></div>
              </dl>
            ) : (
              <p className="muted">{tt("عميل نقدي")}{sale.delivery_address ? ` — ${sale.delivery_address}` : ''}</p>
            )}
          </section>

          <section className="sdet__box" aria-label={tt("المنتجات")}>
            <h3 className="sdet__h">{tt("المنتجات (")}{sale.items.length})</h3>
            <ul className="sdet__items">
              {sale.items.map((i) => (
                <li key={i.id}>
                  <div className="sdet__item-name">
                    <b><bdi>{i.product?.name ?? '—'}</bdi></b>
                    {deviceCodes(i.imei).map((c) => <span key={c.label} className="sdet__imei">{c.label} <bdi className="mono">{c.value}</bdi></span>)}
                    {i.product.condition === 'used' && <span className="badge badge--used">{tt("مستعمل")}</span>}
                    {!!i.warranty_days && <span className="sdet__imei">{tt("الضمان")} {i.warranty_days} {tt("يوم حتى")} <bdi>{String(i.warranty_until ?? '').slice(0, 10)}</bdi></span>}
                    {!!i.warranty_days && i.warranty_terms && <span className="sdet__imei">{tt("شروط الضمان:")} <bdi>{i.warranty_terms}</bdi></span>}
                  </div>
                  <span className="sdet__qty"><bdi>{i.quantity}</bdi> × <bdi>{money.format(i.unit_price)}</bdi>{i.discount > 0 && <small> {tt("(خصم")} {money.format(i.discount)})</small>}</span>
                  <b className="sdet__line">{money.format(i.line_total)}</b>
                </li>
              ))}
            </ul>
          </section>

          <section className="sdet__box" aria-label={tt("الملخص المالي")}>
            <h3 className="sdet__h">{tt("الملخص المالي")}</h3>
            <dl className="sdet__sum">
              {sale.discount > 0 && <div><dt>{tt("المجموع قبل الخصم")}</dt><dd>{money.format(sale.subtotal)}</dd></div>}
              {sale.discount > 0 && <div><dt>{tt("الخصم")}</dt><dd>{money.format(sale.discount)}</dd></div>}
              <div className="sdet__total"><dt>{tt("الإجمالي")}</dt><dd>{money.format(sale.total)}</dd></div>
              <div><dt>{tt("المدفوع")}</dt><dd>{money.format(sale.paid_amount)}</dd></div>
              <div className={sale.due_amount > 0 ? 'sdet__due' : undefined}><dt>{tt("المتبقي / المستحق")}</dt><dd>{money.format(sale.due_amount)}</dd></div>
            </dl>
            {shownPays.length > 0 && (
              <p className="sdet__pays">
                {tt("عند البيع:")} {shownPays.map((p, i) => (
                  <span key={p.id}>{i > 0 && ' · '}{methodLabel(p.method)} {money.format(p.amount)}{p.amount > 0 && p.reference && <> (<bdi>{p.reference}</bdi>)</>}</span>
                ))}
              </p>
            )}
            {(sale.collections ?? []).length > 0 && (
              <p className="sdet__pays">
                {tt("سداد لاحق:")} {sale.collections.map((c, i) => (
                  <span key={i}>{i > 0 && ' · '}{methodLabel(c.method)} {money.format(c.amount)} (<bdi>{c.number}</bdi>{c.reference && <> · <bdi>{c.reference}</bdi></>})</span>
                ))}
              </p>
            )}
          </section>

          {canPay && live && sale.due_amount > 0 && (
            <PayDue sale={sale} money={money} onPaid={(s, number) => { setSale(s); setNotice(tt("تم تسجيل الدفعة (سند {0}).", number)); onChanged(); }} />
          )}

          {live && (canEdit || canVoid) && (
            <div className="sdet__manage">
              {canEdit && <button type="button" className="btn btn--secondary btn--sm" onClick={() => onEdit(sale)}>{tt("تعديل الفاتورة")}</button>}
              {canVoid && <button type="button" className="btn btn--sm btn--danger" onClick={() => onVoid(sale)}>{tt("حذف / إلغاء")}</button>}
            </div>
          )}
        </div>
      )}
    </Dialog>
  );
}

/** Pay (part of) the due. One Idempotency-Key per payment: a retry after a lost answer never pays twice. */
function PayDue({ sale, money, onPaid }: { sale: SaleDetail; money: Money; onPaid: (s: SaleDetail, receipt: string) => void }) {
  const [amount, setAmount] = useState(String(sale.due_amount));
  const [method, setMethod] = useState<PaymentMethod>('cash');
  const [reference, setReference] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const key = useRef(newKey());

  useEffect(() => { setAmount(String(sale.due_amount)); }, [sale.due_amount]);

  function change(fn: () => void) {
    fn();
    setError(null);
    key.current = newKey(); // a different payment
  }

  async function submit(e: FormEvent) {
    e.preventDefault();
    const n = round(Number(amount), money.decimals);
    if (!Number.isFinite(n) || n <= 0) return setError(tt("أدخل مبلغاً صحيحاً"));
    if (n > sale.due_amount + 1e-9) return setError(tt("المبلغ أكبر من المتبقي ({0})", money.format(sale.due_amount)));
    setBusy(true);
    setError(null);
    try {
      const r = await salesApi.pay(sale.id, { amount: n, method, reference: paymentRef(method, reference) }, key.current);
      key.current = newKey();
      setReference(''); // the next payment has its own reference
      onPaid(r.sale, r.receipt.number);
    } catch (err) {
      const a = err as ApiError;
      setError(a.fieldErrors?.amount ?? a.message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="sdet__box sdet__pay" onSubmit={submit} noValidate>
      <h3 className="sdet__h">{tt("دفع المستحق")} <span className="sdet__due">{money.format(sale.due_amount)}</span></h3>
      {error && <Alert tone="error">{error}</Alert>}
      <div className="sdet__pay-row">
        <label className="field">
          <span className="field__label">{tt("المبلغ")}</span>
          <input className="input input--ltr" type="text" inputMode="decimal" autoComplete="off" value={amount}
            onChange={(e) => change(() => setAmount(e.target.value))} />
        </label>
        <div className="field">
          <span className="field__label">{tt("طريقة الدفع")}</span>
          <MethodPicker methods={CUSTOMER_METHODS} value={method} onChange={(m) => change(() => { setMethod(m); setReference(''); })} />
        </div>
        <ReferenceField id="due_ref" method={method} value={reference} onChange={(v) => change(() => setReference(v))} />
      </div>
      <Button type="submit" block loading={busy} loadingText={tt("جارٍ التسجيل…")}>{tt("تسجيل الدفعة")}</Button>
    </form>
  );
}
