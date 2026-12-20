import { tt } from '../../i18n';
/** Shared on/off switch (شغال / موقوف) with the same look as the products switch. */
export function Toggle({ on, label, onChange, disabled, onText = tt("شغال"), offText = tt("موقوف") }: {
  on: boolean; label: string; onChange: () => void; disabled?: boolean; onText?: string; offText?: string;
}) {
  return (
    <button type="button" role="switch" aria-checked={on} disabled={disabled} className={`pswitch${on ? ' is-on' : ''}`}
      onClick={(e) => { e.stopPropagation(); onChange(); }} aria-label={`${label}: ${on ? onText : offText}`}>
      <span className="pswitch__track" aria-hidden="true"><span className="pswitch__dot" /></span>
      <span className="pswitch__txt">{on ? onText : offText}</span>
    </button>
  );
}

export function StatusBadge({ on, onText = tt("شغال"), offText = tt("موقوف") }: { on: boolean; onText?: string; offText?: string }) {
  return <span className={`badge ${on ? 'badge--paid' : 'badge--voided'}`}>{on ? onText : offText}</span>;
}
