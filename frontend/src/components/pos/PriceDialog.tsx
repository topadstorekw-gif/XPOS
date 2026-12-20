import { useState, type FormEvent } from 'react';
import type { Money } from '../../auth/company';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { TextField } from '../ui/TextField';
import { tt } from '../../i18n';

/** Manual unit price for one cart line. Selling at another price / below cost needs the manager's approval at checkout. */
export function PriceDialog({ money, name, listPrice, current, onApply, onClose }: {
  money: Money; name: string; listPrice: number; current?: number; onApply: (price: number | undefined) => void; onClose: () => void;
}) {
  const [value, setValue] = useState(current !== undefined ? String(current) : String(listPrice));
  const [error, setError] = useState<string>();

  function submit(e: FormEvent) {
    e.preventDefault();
    const n = Number(value);
    if (value.trim() === '' || Number.isNaN(n) || n < 0) return setError(tt("سعر غير صحيح"));
    onApply(Math.abs(n - listPrice) < 0.0005 ? undefined : n);
  }

  return (
    <Dialog title={tt("تعديل السعر — {0}", name)} onClose={onClose}>
      <form className="form" onSubmit={submit} noValidate>
        <TextField id="manual_price" label={tt("سعر الوحدة ({0})", money.currency)} value={value} onChange={(v) => { setValue(v); setError(undefined); }}
          error={error} ltr inputMode="decimal" autoComplete="off" hint={tt("السعر الأصلي {0} — تغيير السعر يحتاج موافقة المدير عند الدفع", money.format(listPrice))} />
        <div className="row2">
          <Button type="button" variant="secondary" onClick={() => onApply(undefined)}>{tt("السعر الأصلي")}</Button>
          <Button type="submit">{tt("تطبيق")}</Button>
        </div>
      </form>
    </Dialog>
  );
}
