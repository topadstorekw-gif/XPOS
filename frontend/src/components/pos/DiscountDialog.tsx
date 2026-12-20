import { useState, type FormEvent } from 'react';
import { round, type Money } from '../../auth/company';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { TextField } from '../ui/TextField';
import { tt } from '../../i18n';

interface Props {
  money: Money;
  base: number;
  current: number;
  onApply: (amount: number) => void;
  onClose: () => void;
}

/** Invoice-level discount as an amount or a percentage. The server enforces the user's limit. */
export function DiscountDialog({ money, base, current, onApply, onClose }: Props) {
  const [mode, setMode] = useState<'amount' | 'percent'>('amount');
  const [value, setValue] = useState(current ? String(current) : '');
  const [error, setError] = useState<string>();

  const n = Number(value || 0);
  const amount = round(mode === 'percent' ? (base * n) / 100 : n, money.decimals);

  function submit(e: FormEvent) {
    e.preventDefault();
    if (Number.isNaN(n) || n < 0) return setError(tt("قيمة غير صحيحة"));
    if (mode === 'percent' && n > 100) return setError(tt("النسبة لا تتجاوز 100%"));
    if (amount > base) return setError(tt("الخصم أكبر من قيمة الفاتورة"));
    onApply(amount);
  }

  return (
    <Dialog title={tt("خصم على الفاتورة")} onClose={onClose}>
      <form className="form" onSubmit={submit} noValidate>
        <div className="seg" role="radiogroup" aria-label={tt("نوع الخصم")}>
          <button type="button" role="radio" aria-checked={mode === 'amount'} className="seg__btn" onClick={() => setMode('amount')}>{tt("مبلغ (")}{money.currency})</button>
          <button type="button" role="radio" aria-checked={mode === 'percent'} className="seg__btn" onClick={() => setMode('percent')}>{tt("نسبة %")}</button>
        </div>
        <TextField id="discount" label={mode === 'percent' ? tt("نسبة الخصم") : tt("مبلغ الخصم")} value={value}
          onChange={(v) => { setValue(v); setError(undefined); }} error={error} ltr inputMode="decimal" autoComplete="off"
          hint={tt("الخصم: {0} — الإجمالي بعد الخصم: {1}", money.format(amount), money.format(Math.max(base - amount, 0)))} />
        <div className="row2">
          <Button type="button" variant="secondary" onClick={() => onApply(0)}>{tt("إزالة الخصم")}</Button>
          <Button type="submit">{tt("تطبيق")}</Button>
        </div>
      </form>
    </Dialog>
  );
}
