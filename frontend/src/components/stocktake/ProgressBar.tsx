import { tt } from '../../i18n';
import type { StocktakeProgress } from '../../types/stocktake';
import { fmtQty } from './labels';

/** «عُدّ X من Y» */
export function ProgressBar({ progress: p }: { progress: StocktakeProgress }) {
  const text = tt("عُدّ {0} من {1}", fmtQty(p.counted_items), fmtQty(p.items));
  return (
    <span className="stk__prog">
      <span className="stk__track" role="progressbar" aria-valuemin={0} aria-valuemax={p.items} aria-valuenow={p.counted_items} aria-label={text}>
        <span style={{ width: `${p.items ? Math.min(100, (p.counted_items / p.items) * 100) : 0}%` }} />
      </span>
      <span className="stk__progtx"><b>{text}</b>{p.devices_scanned > 0 && <span>{tt("الأجهزة الممسوحة: {0}", fmtQty(p.devices_scanned))}</span>}</span>
    </span>
  );
}
