import { useState } from 'react';
import { describedBy, Field } from './Field';
import { tt } from '../../i18n';

interface Props {
  id: string;
  label: string;
  value: string;
  onChange: (value: string) => void;
  error?: string;
  hint?: string;
  required?: boolean;
  autoComplete?: 'current-password' | 'new-password';
  className?: string;
}

export function PasswordField({ id, label, value, onChange, error, hint, required, autoComplete = 'current-password', className }: Props) {
  const [visible, setVisible] = useState(false);

  return (
    <Field id={id} label={label} required={required} hint={hint} error={error} className={className}>
      <div className="input-group">
        <input
          id={id}
          name={id}
          type={visible ? 'text' : 'password'}
          className="input input--ltr"
          value={value}
          onChange={(e) => onChange(e.target.value)}
          autoComplete={autoComplete}
          aria-invalid={error ? true : undefined}
          aria-required={required || undefined}
          aria-describedby={describedBy(id, error, hint)}
        />
        <button
          type="button"
          className="input-group__btn"
          onClick={() => setVisible((v) => !v)}
          aria-controls={id}
          aria-pressed={visible}
          aria-label={visible ? tt("إخفاء كلمة المرور") : tt("إظهار كلمة المرور")}
        >
          {visible ? tt("إخفاء") : tt("إظهار")}
        </button>
      </div>
    </Field>
  );
}
