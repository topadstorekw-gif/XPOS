import { useState } from 'react';
import type { ApiError } from '../../api/client';
import { posApi } from '../../api/pos';
import type { Money } from '../../auth/company';
import type { CheckoutResult, InvoiceFormat } from '../../types/pos';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { printHtml } from '../../utils/print';
import { tt } from '../../i18n';
import { Icon } from '../ui/Icon';

const FORMATS: { value: InvoiceFormat; label: string; hint: string }[] = [
  { value: '80mm', label: tt("حراري 80mm"), hint: tt("طابعة الإيصالات") },
  { value: 'a4', label: 'A4', hint: tt("طباعة قياسية") },
];
const ORDER_TYPES = { in_store: tt("داخل المحل"), pickup: tt("استلام من الفرع"), delivery: tt("توصيل") } as const;

interface Props {
  money: Money;
  result: CheckoutResult;
  canWhatsapp: boolean;
  onClose: () => void;
}

/** Shown right after a successful payment: summary, print (80mm / A4), WhatsApp (80mm / A4), new order. */
export function ReceiptDialog({ money, result, canWhatsapp, onClose }: Props) {
  const inv = result.invoice;
  const [phone, setPhone] = useState(inv.customer?.phone ?? '');
  const [phoneError, setPhoneError] = useState<string>();
  const [busy, setBusy] = useState<string | null>(null);
  const [sent, setSent] = useState<Partial<Record<InvoiceFormat, boolean>>>({});
  const [error, setError] = useState<string | null>(null);

  async function print(format: InvoiceFormat) {
    setBusy('print-' + format);
    setError(null);
    try {
      printHtml(await posApi.printInvoice(inv.id, format));
    } catch (e) {
      setError((e as ApiError).message);
    } finally {
      setBusy(null);
    }
  }

  async function send(format: InvoiceFormat) {
    const p = phone.trim();
    if (!p) return setPhoneError(tt("يرجى إدخال رقم واتساب العميل"));
    if (!/^\+?[0-9 ]{7,20}$/.test(p)) return setPhoneError(tt("رقم الهاتف غير صحيح"));
    setBusy('wa-' + format);
    setError(null);
    try {
      await posApi.sendWhatsapp(inv.id, p, format);
      setSent((s) => ({ ...s, [format]: true }));
    } catch (e) {
      const err = e as ApiError;
      if (err.fieldErrors?.phone) setPhoneError(err.fieldErrors.phone);
      else setError(err.message);
    } finally {
      setBusy(null);
    }
  }

  const count = inv.items?.reduce((s, i) => s + Number(i.quantity), 0) ?? 0;

  return (
    <Dialog title={tt("تم الدفع بنجاح")} onClose={onClose} wide
      footer={<Button block className="btn--lg" data-autofocus onClick={onClose}>{tt("إغلاق وبدء طلب جديد")}</Button>}>
      <div className="rcpt__head">
        <span className="done__icon" aria-hidden="true">✓</span>
        <div>
          <p className="rcpt__label">{tt("رقم الفاتورة")}</p>
          <p className="rcpt__number" dir="ltr">{inv.number}</p>
        </div>
      </div>

      {result.change_due > 0 && (
        <div className="bigline"><span>{tt("الباقي للعميل")}</span><strong>{money.format(result.change_due)}</strong></div>
      )}

      <dl className="rcpt__sum">
        <dt>{tt("العميل")}</dt><dd>{inv.customer?.name ?? tt("عميل نقدي")}</dd>
        <dt>{tt("نوع الطلب")}</dt><dd>{ORDER_TYPES[inv.order_type]}{inv.delivery_address ? ` — ${inv.delivery_address}` : ''}</dd>
        <dt>{tt("عدد القطع")}</dt><dd>{count}</dd>
        {inv.discount > 0 && <><dt>{tt("الخصم")}</dt><dd>{money.format(inv.discount)}</dd></>}
        <dt className="rcpt__grand">{tt("الإجمالي")}</dt><dd className="rcpt__grand">{money.format(inv.total)}</dd>
        <dt>{tt("المدفوع")}</dt><dd>{money.format(inv.paid_amount)}</dd>
        {inv.due_amount > 0 && <><dt>{tt("على حساب العميل")}</dt><dd className="totals__disc">{money.format(inv.due_amount)}</dd></>}
      </dl>

      {error && <Alert tone="error">{error}</Alert>}

      <section className="rcpt__section" aria-labelledby="rcpt-print">
        <h3 id="rcpt-print" className="rcpt__title">{tt("طباعة الفاتورة")}</h3>
        <div className="rcpt__actions">
          {FORMATS.map((f) => (
            <Button key={f.value} variant="secondary" className="rcpt__btn" loading={busy === 'print-' + f.value} loadingText={tt("جارٍ التجهيز…")}
              disabled={!!busy && busy !== 'print-' + f.value} onClick={() => print(f.value)}>
              <Icon name="print" size={18} />{tt("طباعة")} {f.label}
            </Button>
          ))}
        </div>
      </section>

      {canWhatsapp && (
        <section className="rcpt__section" aria-labelledby="rcpt-wa">
          <h3 id="rcpt-wa" className="rcpt__title">{tt("إرسال عبر واتساب")}</h3>
          <div className="field">
            <label className="field__label" htmlFor="wa_phone">{tt("رقم واتساب العميل")}</label>
            <input id="wa_phone" className="input input--ltr" type="tel" inputMode="tel" autoComplete="off" placeholder="9xxxxxxx"
              value={phone} onChange={(e) => { setPhone(e.target.value); setPhoneError(undefined); }}
              aria-invalid={phoneError ? true : undefined} aria-describedby={phoneError ? 'wa_phone-error' : 'wa_phone-hint'} />
            {phoneError
              ? <span id="wa_phone-error" className="field__error" role="alert">{phoneError}</span>
              : <span id="wa_phone-hint" className="field__hint">{inv.customer?.phone ? tt("رقم العميل المسجل — يمكنك تعديله") : tt("أدخل الرقم لإرسال رابط الفاتورة")}</span>}
          </div>
          <div className="rcpt__actions">
            {FORMATS.map((f) => (
              <Button key={f.value} variant="secondary" className={`rcpt__btn rcpt__btn--wa${sent[f.value] ? ' is-sent' : ''}`}
                loading={busy === 'wa-' + f.value} loadingText={tt("جارٍ الإرسال…")} disabled={!!busy && busy !== 'wa-' + f.value}
                onClick={() => send(f.value)}>
                {sent[f.value] ? tt("✓ تم الإرسال") : tt("واتساب")} {f.label}
              </Button>
            ))}
          </div>
          {(sent['80mm'] || sent.a4) && (
            <Alert tone="success">{tt("تمت إضافة الرسالة لقائمة الإرسال إلى")} <span dir="ltr">{phone}</span>.</Alert>
          )}
        </section>
      )}
    </Dialog>
  );
}
