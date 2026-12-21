import { isElectronic, methodLabel } from '../../lib/paymentMethods';
import { tt } from '../../i18n';
import { TextField } from '../ui/TextField';

/** Payment method choice: a segmented control that wraps into full rows, so no label is cut on a phone. */
export function MethodPicker<M extends string>({ methods, value, onChange, labels, label }: {
  methods: readonly M[]; value: M; onChange: (m: M) => void; labels?: Partial<Record<M, string>>; label?: string;
}) {
  return (
    <div className="seg seg--pay" role="radiogroup" aria-label={label ?? tt("طريقة الدفع")}>
      {methods.map((m) => (
        <button key={m} type="button" role="radio" aria-checked={value === m} className="seg__btn" onClick={() => onChange(m)}>{labels?.[m] ?? methodLabel(m)}</button>
      ))}
    </div>
  );
}

/** Optional reference of an electronic payment (nothing for cash). */
export function ReferenceField({ id, method, value, onChange }: { id: string; method: string; value: string; onChange: (v: string) => void }) {
  if (!isElectronic(method)) return null;
  return (
    <TextField id={id} label={method === 'knet' ? tt("رقم العملية / التفويض") : tt("رقم العملية / المرجع")} value={value} onChange={onChange}
      optional ltr maxLength={100} autoComplete="off" />
  );
}
