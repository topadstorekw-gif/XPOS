import type { LookupResult } from '../../types/pos';
import { Dialog } from '../ui/Dialog';
import { tt } from '../../i18n';
import { deviceCodes, serialOnly } from '../../lib/deviceCodes';

type Matches = Extract<LookupResult, { type: 'imei_matches' }>['matches'];

/** Several devices in stock end with the typed digits: pick the one being sold. */
export function MatchesDialog({ code, matches, onPick, onClose }: { code: string; matches: Matches; onPick: (m: Matches[number]) => void; onClose: () => void }) {
  return (
    <Dialog title={tt("أجهزة تنتهي بـ {0}", code)} onClose={onClose}>
      <ul className="matches">
        {matches.map((m) => {
          // the main number is shown above; a serial-only device (imei = serial) does not repeat it as S/N
          const more = deviceCodes(m).filter((c) => c.label !== 'IMEI1' && !(c.label === 'S/N' && serialOnly(m)));
          return (
            <li key={m.id}>
              <button type="button" onClick={() => onPick(m)}>
                <b dir="auto">{m.product?.name ?? '—'}</b>
                <span className="mono" dir="ltr">{m.imei}</span>
                {more.length > 0 && <small className="mono" dir="ltr">{more.map((c) => `${c.label} ${c.value}`).join(' · ')}</small>}
              </button>
            </li>
          );
        })}
      </ul>
    </Dialog>
  );
}
