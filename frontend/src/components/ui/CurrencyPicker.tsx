import { CURRENCIES, QUICK_CURRENCIES } from '../../data/currencies';
import { describedBy, Field } from './Field';

interface Props {
  id: string;
  value: string;
  onChange: (code: string) => void;
  error?: string;
  /** Codes accepted by the server (GET /setup/status). Defaults to the local list. */
  allowed?: string[];
  className?: string;
}

/** Quick-pick buttons for the common currencies + a full list for the rest. */
export function CurrencyPicker({ id, value, onChange, error, allowed, className }: Props) {
  const list = allowed?.length ? CURRENCIES.filter((c) => allowed.includes(c.code)) : CURRENCIES;
  const quick = list.filter((c) => QUICK_CURRENCIES.includes(c.code));
  const selected = list.find((c) => c.code === value);
  const hint = selected ? `${selected.name} — ${selected.decimals} خانات عشرية` : undefined;

  return (
    <Field id={id} label="العملة" required hint={hint} error={error} className={className}>
      <div className="choices" role="radiogroup" aria-label="اختيار سريع للعملة">
        {quick.map((c) => (
          <button
            key={c.code}
            type="button"
            role="radio"
            className="choice"
            aria-checked={c.code === value}
            onClick={() => onChange(c.code)}
          >
            {c.code}
            <small>{c.name}</small>
          </button>
        ))}
      </div>
      <select
        id={id}
        name={id}
        className="select"
        value={value}
        onChange={(e) => onChange(e.target.value)}
        aria-label="كل العملات"
        aria-invalid={error ? true : undefined}
        aria-describedby={describedBy(id, error, hint)}
      >
        {list.map((c) => (
          <option key={c.code} value={c.code}>{`${c.code} — ${c.name}`}</option>
        ))}
      </select>
    </Field>
  );
}
