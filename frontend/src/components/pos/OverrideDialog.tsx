import { useState, type FormEvent } from 'react';
import type { ApiError } from '../../api/client';
import { posApi } from '../../api/pos';
import type { Money } from '../../auth/company';
import type { OverrideLine } from '../../types/pos';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { PasswordField } from '../ui/PasswordField';
import { TextField } from '../ui/TextField';

interface Props {
  money: Money;
  lines: OverrideLine[];
  onApproved: (token: string, manager: string) => void;
  onClose: () => void;
}

/** Manager Override: the manager types their login on the cashier's screen → one-time approval (audited + alerted). */
export function OverrideDialog({ money, lines, onApproved, onClose }: Props) {
  const [username, setUsername] = useState('');
  const [password, setPassword] = useState('');
  const [reason, setReason] = useState('');
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [apiError, setApiError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function submit(e: FormEvent) {
    e.preventDefault();
    const errs: Record<string, string> = {};
    if (!username.trim()) errs.mo_user = 'اسم مستخدم المدير مطلوب';
    if (!password) errs.mo_pass = 'كلمة المرور مطلوبة';
    if (reason.trim().length < 3) errs.mo_reason = 'اكتب سبب الموافقة';
    setErrors(errs);
    if (Object.keys(errs).length) return;
    setBusy(true);
    setApiError(null);
    try {
      const r = await posApi.managerOverride({ username: username.trim(), password, reason: reason.trim(), details: { lines: lines.map((l) => ({ product: l.product, price: l.price, imei: l.imei })) } });
      onApproved(r.token, r.manager.name);
    } catch (err) {
      setApiError((err as ApiError).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title="موافقة المدير مطلوبة" onClose={onClose}>
      <form className="form" onSubmit={submit} noValidate>
        <ul className="ovr__lines">
          {lines.map((l, i) => (
            <li key={i}>
              <b dir="auto">{l.product}</b>
              {l.imei && <small className="mono" dir="ltr">{l.imei}</small>}
              <span>
                {l.manual && <>سعر يدوي <bdi>{money.format(l.price)}</bdi> بدل <bdi>{money.format(l.list_price)}</bdi></>}
                {l.below_cost && <span className="ovr__below"> · أقل من التكلفة{l.cost != null && <> (<bdi>{money.format(l.cost)}</bdi>)</>}</span>}
              </span>
            </li>
          ))}
        </ul>
        {apiError && <Alert tone="error">{apiError}</Alert>}
        <TextField id="mo_user" label="اسم مستخدم المدير" value={username} onChange={setUsername} error={errors.mo_user} ltr autoComplete="off" required />
        <PasswordField id="mo_pass" label="كلمة مرور المدير" value={password} onChange={setPassword} error={errors.mo_pass} autoComplete="current-password" required />
        <TextField id="mo_reason" label="السبب" value={reason} onChange={setReason} error={errors.mo_reason} required hint="يُسجَّل في سجل الرقابة ويصل تنبيه للمدير" />
        <Button type="submit" block loading={busy} loadingText="جارٍ التحقق…">موافقة وإكمال البيع</Button>
      </form>
    </Dialog>
  );
}
