import type { ReactNode } from 'react';
import { tt } from '../../i18n';

interface Props {
  id: string;
  label: string;
  required?: boolean;
  optional?: boolean;
  hint?: string;
  error?: string;
  className?: string;
  children: ReactNode;
}

/** Label + control + hint/error. Ids follow `${id}-hint` / `${id}-error` for aria-describedby. */
export function Field({ id, label, required, optional, hint, error, className = '', children }: Props) {
  return (
    <div className={`field ${className}`.trim()}>
      <label className="field__label" htmlFor={id}>
        {label}
        {required && <span className="field__req" aria-hidden="true">*</span>}
        {optional && <span className="field__opt">{tt("(اختياري)")}</span>}
      </label>
      {children}
      {hint && !error && <span id={`${id}-hint`} className="field__hint">{hint}</span>}
      {error && <span id={`${id}-error`} className="field__error" role="alert">{error}</span>}
    </div>
  );
}

export function describedBy(id: string, error?: string, hint?: string): string | undefined {
  if (error) return `${id}-error`;
  if (hint) return `${id}-hint`;
  return undefined;
}
