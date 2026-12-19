import { useState, type FormEvent } from 'react';
import type { ApiError } from '../../api/client';
import { salesApi } from '../../api/sales';
import type { Money } from '../../auth/company';
import type { SaleRow } from '../../types/sales';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { TextField } from '../ui/TextField';

/** "Delete" = void: effects are reversed, the invoice stays in the records as voided. */
export function VoidDialog({ sale, money, onDone, onClose }: { sale: SaleRow; money: Money; onDone: () => void; onClose: () => void }) {
  const [reason, setReason] = useState('');
  const [error, setError] = useState<string>();
  const [apiError, setApiError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function submit(e: FormEvent) {
    e.preventDefault();
    if (!reason.trim()) return setError('يرجى إدخال سبب الإلغاء');
    setBusy(true);
    setApiError(null);
    try {
      await salesApi.void(sale.id, reason.trim());
      onDone();
    } catch (err) {
      setApiError((err as ApiError).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={`حذف / إلغاء الفاتورة ${sale.number}`} onClose={onClose}>
      <form className="form" onSubmit={submit} noValidate>
        <Alert tone="warning" title="لن يتم حذف أي بيانات">
          سيتم عكس أثر الفاتورة ({money.format(sale.total)}): إرجاع المخزون والـ IMEI، ورد المدفوعات، وتسوية حساب العميل. تبقى الفاتورة في السجل بحالة «ملغاة».
        </Alert>
        {apiError && <Alert tone="error">{apiError}</Alert>}
        <TextField id="void_reason" label="سبب الإلغاء" value={reason} onChange={(v) => { setReason(v); setError(undefined); }} error={error} required autoComplete="off" />
        <div className="row2">
          <Button type="button" variant="secondary" onClick={onClose}>تراجع</Button>
          <Button type="submit" className="btn--danger" loading={busy} loadingText="جارٍ الإلغاء…">تأكيد الإلغاء</Button>
        </div>
      </form>
    </Dialog>
  );
}
