import { useState, type FormEvent } from 'react';
import type { Money } from '../../auth/company';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { TextField } from '../ui/TextField';

/** Manual unit price for one cart line. Selling at another price / below cost needs the manager's approval at checkout. */
export function PriceDialog({ money, name, listPrice, current, onApply, onClose }: {
  money: Money; name: string; listPrice: number; current?: number; onApply: (price: number | undefined) => void; onClose: () => void;
}) {
  const [value, setValue] = useState(current !== undefined ? String(current) : String(listPrice));
  const [error, setError] = useState<string>();

  function submit(e: FormEvent) {
    e.preventDefault();
    const n = Number(value);
    if (value.trim() === '' || Number.isNaN(n) || n < 0) return setError('سعر غير صحيح');
    onApply(Math.abs(n - listPrice) < 0.0005 ? undefined : n);
  }

  return (
    <Dialog title={`تعديل السعر — ${name}`} onClose={onClose}>
      <form className="form" onSubmit={submit} noValidate>
        <TextField id="manual_price" label={`سعر الوحدة (${money.currency})`} value={value} onChange={(v) => { setValue(v); setError(undefined); }}
          error={error} ltr inputMode="decimal" autoComplete="off" hint={`السعر الأصلي ${money.format(listPrice)} — تغيير السعر يحتاج موافقة المدير عند الدفع`} />
        <div className="row2">
          <Button type="button" variant="secondary" onClick={() => onApply(undefined)}>السعر الأصلي</Button>
          <Button type="submit">تطبيق</Button>
        </div>
      </form>
    </Dialog>
  );
}
