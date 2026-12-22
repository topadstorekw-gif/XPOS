import { tt } from '../../i18n';
import type { RejectedScan, ScanQueue } from './scanQueue';
import { Icon } from '../ui/Icon';

/** Scans the server refused (out of scope, device number expected…): kept on screen so none is missed while scanning fast. */
export function RejectedScans({ rows, queue }: { rows: RejectedScan[]; queue: ScanQueue }) {
  if (!rows.length) return null;
  return (
    <section className="stk__rejected" aria-label={tt("مسح لم يُقبل")}>
      <div className="stk__stuckhead"><b>{tt("مسح لم يُقبل: {0}", rows.length)}</b><button type="button" className="link-btn" onClick={() => queue.dismiss()}>{tt("إخفاء الكل")}</button></div>
      <ul>
        {rows.map((r) => (
          <li key={r.key}><span><bdi className="mono">{r.code}</bdi> — {r.message}</span>
            <button type="button" className="link-btn" aria-label={tt("إخفاء {0}", r.code)} onClick={() => queue.dismiss(r.key)}><Icon name="x" size={18} /></button></li>
        ))}
      </ul>
    </section>
  );
}
