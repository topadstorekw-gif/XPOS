import { useState } from 'react';
import type { ApiError } from '../../api/client';
import { posApi } from '../../api/pos';
import type { Money } from '../../auth/company';
import type { CheckoutResult, InvoiceFormat } from '../../types/pos';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';

const FORMATS: { value: InvoiceFormat; label: string; hint: string }[] = [
  { value: '80mm', label: 'حراري 80mm', hint: 'طابعة الإيصالات' },
  { value: 'a4', label: 'A4', hint: 'طباعة قياسية' },
];
const ORDER_TYPES = { in_store: 'داخل المحل', pickup: 'استلام من الفرع', delivery: 'توصيل' } as const;

/** Prints server-rendered HTML through a hidden iframe (no pop-up blockers). */
function printHtml(html: string) {
  const frame = document.createElement('iframe');
  frame.setAttribute('aria-hidden', 'true');
  frame.style.cssText = 'position:fixed;inset-inline-end:0;bottom:0;width:0;height:0;border:0;';
  frame.onload = () => {
    frame.contentWindow?.focus();
    frame.contentWindow?.print();
    setTimeout(() => frame.remove(), 60_000);
  };
  frame.srcdoc = html;
  document.body.appendChild(frame);
}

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
    if (!p) return setPhoneError('يرجى إدخال رقم واتساب العميل');
    if (!/^\+?[0-9 ]{7,20}$/.test(p)) return setPhoneError('رقم الهاتف غير صحيح');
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
    <Dialog title="تم الدفع بنجاح" onClose={onClose} wide
      footer={<Button block className="btn--lg" data-autofocus onClick={onClose}>إغلاق وبدء طلب جديد</Button>}>
      <div className="rcpt__head">
        <span className="done__icon" aria-hidden="true">✓</span>
        <div>
          <p className="rcpt__label">رقم الفاتورة</p>
          <p className="rcpt__number" dir="ltr">{inv.number}</p>
        </div>
      </div>

      {result.change_due > 0 && (
        <div className="bigline"><span>الباقي للعميل</span><strong>{money.format(result.change_due)}</strong></div>
      )}

      <dl className="rcpt__sum">
        <dt>العميل</dt><dd>{inv.customer?.name ?? 'عميل نقدي'}</dd>
        <dt>نوع الطلب</dt><dd>{ORDER_TYPES[inv.order_type]}{inv.delivery_address ? ` — ${inv.delivery_address}` : ''}</dd>
        <dt>عدد القطع</dt><dd>{count}</dd>
        {inv.discount > 0 && <><dt>الخصم</dt><dd>{money.format(inv.discount)}</dd></>}
        <dt className="rcpt__grand">الإجمالي</dt><dd className="rcpt__grand">{money.format(inv.total)}</dd>
        <dt>المدفوع</dt><dd>{money.format(inv.paid_amount)}</dd>
        {inv.due_amount > 0 && <><dt>على حساب العميل</dt><dd className="totals__disc">{money.format(inv.due_amount)}</dd></>}
      </dl>

      {error && <Alert tone="error">{error}</Alert>}

      <section className="rcpt__section" aria-labelledby="rcpt-print">
        <h3 id="rcpt-print" className="rcpt__title">طباعة الفاتورة</h3>
        <div className="rcpt__actions">
          {FORMATS.map((f) => (
            <Button key={f.value} variant="secondary" className="rcpt__btn" loading={busy === 'print-' + f.value} loadingText="جارٍ التجهيز…"
              disabled={!!busy && busy !== 'print-' + f.value} onClick={() => print(f.value)}>
              <span aria-hidden="true">🖨</span> طباعة {f.label}
            </Button>
          ))}
        </div>
      </section>

      {canWhatsapp && (
        <section className="rcpt__section" aria-labelledby="rcpt-wa">
          <h3 id="rcpt-wa" className="rcpt__title">إرسال عبر واتساب</h3>
          <div className="field">
            <label className="field__label" htmlFor="wa_phone">رقم واتساب العميل</label>
            <input id="wa_phone" className="input input--ltr" type="tel" inputMode="tel" autoComplete="off" placeholder="9xxxxxxx"
              value={phone} onChange={(e) => { setPhone(e.target.value); setPhoneError(undefined); }}
              aria-invalid={phoneError ? true : undefined} aria-describedby={phoneError ? 'wa_phone-error' : 'wa_phone-hint'} />
            {phoneError
              ? <span id="wa_phone-error" className="field__error" role="alert">{phoneError}</span>
              : <span id="wa_phone-hint" className="field__hint">{inv.customer?.phone ? 'رقم العميل المسجل — يمكنك تعديله' : 'أدخل الرقم لإرسال رابط الفاتورة'}</span>}
          </div>
          <div className="rcpt__actions">
            {FORMATS.map((f) => (
              <Button key={f.value} variant="secondary" className={`rcpt__btn rcpt__btn--wa${sent[f.value] ? ' is-sent' : ''}`}
                loading={busy === 'wa-' + f.value} loadingText="جارٍ الإرسال…" disabled={!!busy && busy !== 'wa-' + f.value}
                onClick={() => send(f.value)}>
                {sent[f.value] ? '✓ تم الإرسال' : 'واتساب'} {f.label}
              </Button>
            ))}
          </div>
          {(sent['80mm'] || sent.a4) && (
            <Alert tone="success">تمت إضافة الرسالة لقائمة الإرسال إلى <span dir="ltr">{phone}</span>.</Alert>
          )}
        </section>
      )}
    </Dialog>
  );
}
