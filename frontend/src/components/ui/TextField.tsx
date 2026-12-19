import type { InputHTMLAttributes, Ref } from 'react';
import { describedBy, Field } from './Field';

interface Props extends Omit<InputHTMLAttributes<HTMLInputElement>, 'onChange' | 'value'> {
  id: string;
  label: string;
  value: string;
  onChange: (value: string) => void;
  error?: string;
  hint?: string;
  optional?: boolean;
  ltr?: boolean; // emails, phones, keys
  className?: string;
  ref?: Ref<HTMLInputElement>;
}

export function TextField({ id, label, value, onChange, error, hint, optional, required, ltr, className, ref, ...rest }: Props) {
  return (
    <Field id={id} label={label} required={required} optional={optional} hint={hint} error={error} className={className}>
      <input
        {...rest}
        ref={ref}
        id={id}
        name={id}
        className={`input${ltr ? ' input--ltr' : ''}`}
        value={value}
        onChange={(e) => onChange(e.target.value)}
        aria-invalid={error ? true : undefined}
        aria-required={required || undefined}
        aria-describedby={describedBy(id, error, hint)}
      />
    </Field>
  );
}
