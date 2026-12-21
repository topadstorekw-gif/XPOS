import { useRef, useState } from 'react';
import { tt } from '../../i18n';

/** Longer than any count: a barcode / IMEI scanned while the cursor was still in this box. */
const isCode = (s: string) => s.length >= 7 || !/^\d*\.?\d*$/.test(s);

/** − [counted] + ; an empty box = back to «not counted». A code scanned into it goes to the scanner, never into the quantity. */
export function QtyField({ value, name, waiting, onMore, onLess, onTotal, onCode, onDone }: {
  value: number | null; name: string; waiting?: boolean;
  onMore: () => void; onLess: () => void; onTotal: (v: number | null) => void; onCode: (code: string) => void; onDone: () => void;
}) {
  const [draft, setDraftState] = useState<string | null>(null);
  const typed = useRef<string | null>(null); // read by the blur that follows Enter, before React has rendered again
  const setDraft = (v: string | null) => { typed.current = v; setDraftState(v); };

  function commit(raw = typed.current) {
    if (typed.current === null && raw === null) return;
    setDraft(null);
    const s = (raw ?? '').trim();
    if (s === '') { if (value !== null) onTotal(null); return; }
    if (isCode(s)) return onCode(s);
    const n = Math.round(Number(s) * 1000) / 1000;
    if (Number.isFinite(n) && n !== value) onTotal(n);
  }

  return (
    <div className={`stk__qty${waiting ? ' is-waiting' : ''}`}>
      <button type="button" className="stk__step" onClick={onLess} disabled={!value} aria-label={tt("إنقاص {0}", name)}>−</button>
      <input className="stk__num" inputMode="decimal" autoComplete="off" dir="ltr" value={draft ?? (value === null ? '' : String(value))} placeholder="—"
        aria-label={tt("الكمية المعدودة: {0}", name)}
        onFocus={(e) => e.currentTarget.select()}
        onChange={(e) => setDraft(e.target.value)}
        onBlur={() => commit()}
        onKeyDown={(e) => {
          if (e.key !== 'Enter') return;
          e.preventDefault();
          if (!e.nativeEvent.isTrusted) { setDraft(null); onCode(e.currentTarget.value); } // typed by the app's camera scanner
          else commit(e.currentTarget.value);
          onDone();
        }} />
      <button type="button" className="stk__step" onClick={onMore} aria-label={tt("زيادة {0}", name)}>+</button>
    </div>
  );
}
