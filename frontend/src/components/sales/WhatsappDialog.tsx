import { useState, type FormEvent } from 'react';
import type { ApiError } from '../../api/client';
import { salesApi } from '../../api/sales';
import type { InvoiceFormat } from '../../types/pos';
import type { SaleRow } from '../../types/sales';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { TextField } from '../ui/TextField';
import { tt } from '../../i18n';

export function WhatsappDialog({ sale, onClose }: { sale: SaleRow; onClose: () => void }) {
  const [phone, setPhone] = useState(sale.customer?.phone ?? '');
  const [format, setFormat] = useState<InvoiceFormat>('a4');
  const [error, setError] = useState<string>();
  const [apiError, setApiError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [sent, setSent] = useState<string | null>(null);

  async function submit(e: FormEvent) {
    e.preventDefault();
    const p = phone.trim();
    if (!p) return setError(tt("يرجى إدخال رقم واتساب العميل"));
    if (!/^\+?[0-9 ]{7,20}$/.test(p)) return setError(tt("رقم الهاتف غير صحيح"));
    setBusy(true);
    setApiError(null);
    try {
      await salesApi.whatsapp(sale.id, p, format);
      setSent(format === 'a4' ? 'A4' : '80mm');
    } catch (err) {
      const a = err as ApiError;
      if (a.fieldErrors?.phone) setError(a.fieldErrors.phone);
      else setApiError(a.message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={tt("إرسال {0} عبر واتساب", sale.number)} onClose={onClose}>
      <form className="form" onSubmit={submit} noValidate>
        {sent && <Alert tone="success">{tt("تمت إضافة رسالة الفاتورة (")}{sent}{tt(") لقائمة الإرسال.")}</Alert>}
        {apiError && <Alert tone="error">{apiError}</Alert>}
        <TextField id="wa_phone2" label={tt("رقم واتساب العميل")} value={phone} onChange={(v) => { setPhone(v); setError(undefined); setSent(null); }}
          error={error} required ltr type="tel" inputMode="tel" autoComplete="off"
          hint={sale.customer?.phone ? tt("رقم العميل المسجل — يمكنك تعديله") : undefined} />
        <div className="field">
          <span className="field__label">{tt("صيغة الفاتورة")}</span>
          <div className="seg" role="radiogroup" aria-label={tt("صيغة الفاتورة")}>
            <button type="button" role="radio" aria-checked={format === 'a4'} className="seg__btn" onClick={() => setFormat('a4')}>A4</button>
            <button type="button" role="radio" aria-checked={format === '80mm'} className="seg__btn" onClick={() => setFormat('80mm')}>{tt("حراري 80mm")}</button>
          </div>
        </div>
        <Button type="submit" block loading={busy} loadingText={tt("جارٍ الإرسال…")}>{tt("إرسال")}</Button>
      </form>
    </Dialog>
  );
}
