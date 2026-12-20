import type { LookupResult } from '../../types/pos';
import { Dialog } from '../ui/Dialog';
import { tt } from '../../i18n';

type Matches = Extract<LookupResult, { type: 'imei_matches' }>['matches'];

/** Several devices in stock end with the typed digits: pick the one being sold. */
export function MatchesDialog({ code, matches, onPick, onClose }: { code: string; matches: Matches; onPick: (m: Matches[number]) => void; onClose: () => void }) {
  return (
    <Dialog title={tt("أجهزة تنتهي بـ {0}", code)} onClose={onClose}>
      <ul className="matches">
        {matches.map((m) => (
          <li key={m.id}>
            <button type="button" onClick={() => onPick(m)}>
              <b dir="auto">{m.product?.name ?? '—'}</b>
              <span className="mono" dir="ltr">{m.imei}</span>
              {(m.imei2 || m.serial) && <small className="mono" dir="ltr">{[m.imei2 && `IMEI2 ${m.imei2}`, m.serial && `S/N ${m.serial}`].filter(Boolean).join(' · ')}</small>}
            </button>
          </li>
        ))}
      </ul>
    </Dialog>
  );
}
