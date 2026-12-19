import { describedBy, Field } from './Field';

export interface SelectGroup {
  label: string;
  options: { value: string; label: string }[];
}

interface Props {
  id: string;
  label: string;
  value: string;
  onChange: (value: string) => void;
  groups: SelectGroup[];
  error?: string;
  hint?: string;
  required?: boolean;
  className?: string;
}

export function SelectField({ id, label, value, onChange, groups, error, hint, required, className }: Props) {
  return (
    <Field id={id} label={label} required={required} hint={hint} error={error} className={className}>
      <select
        id={id}
        name={id}
        className="select"
        value={value}
        onChange={(e) => onChange(e.target.value)}
        aria-invalid={error ? true : undefined}
        aria-required={required || undefined}
        aria-describedby={describedBy(id, error, hint)}
      >
        {groups.map((g) => (
          <optgroup key={g.label} label={g.label}>
            {g.options.map((o) => (
              <option key={o.value} value={o.value}>{o.label}</option>
            ))}
          </optgroup>
        ))}
      </select>
    </Field>
  );
}
