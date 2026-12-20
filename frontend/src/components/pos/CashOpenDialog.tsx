import { useState, type FormEvent } from 'react';
import type { ApiError } from '../../api/client';
import { posApi } from '../../api/pos';
import type { Money } from '../../auth/company';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { TextField } from '../ui/TextField';
import { tt } from '../../i18n';

/** Cash sales need an open cash drawer session (POST /cash-sessions/open). */
export function CashOpenDialog({ money, onOpened, onClose }: { money: Money; onOpened: () => void; onClose: () => void }) {
  const [value, setValue] = useState('');
  const [error, setError] = useState<string>();
  const [apiError, setApiError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  async function submit(e: FormEvent) {
    e.preventDefault();
    const n = Number(value);
    if (value.trim() === '' || Number.isNaN(n) || n < 0) return setError(tt("يرجى إدخال مبلغ بداية الصندوق"));
    setSaving(true);
    try {
      await posApi.openCashSession(n);
      onOpened();
    } catch (err) {
      setApiError((err as ApiError).message);
    } finally {
      setSaving(false);
    }
  }

  return (
    <Dialog title={tt("فتح الصندوق")} onClose={onClose}>
      <form className="form" onSubmit={submit} noValidate>
        {apiError && <Alert tone="error">{apiError}</Alert>}
        <TextField id="opening_cash" label={tt("النقد الموجود في الدرج ({0})", money.currency)} value={value}
          onChange={(v) => { setValue(v); setError(undefined); }} error={error} required ltr inputMode="decimal" autoComplete="off" />
        <Button type="submit" block loading={saving} loadingText={tt("جارٍ الفتح…")}>{tt("فتح الصندوق")}</Button>
      </form>
    </Dialog>
  );
}
