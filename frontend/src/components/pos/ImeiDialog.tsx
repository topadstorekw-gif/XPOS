import { useEffect, useState, type FormEvent } from 'react';
import { posApi } from '../../api/pos';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { TextField } from '../ui/TextField';
import { tt } from '../../i18n';
import { deviceCodes, serialOnly } from '../../lib/deviceCodes';

interface Props {
  productId: number;
  productName: string;
  taken: string[];
  onAdd: (imei: string) => void;
  onClose: () => void;
}

type Hit = { id: number; imei: string; imei2: string | null; serial: string | null };

/**
 * Serialized products: scan / type the IMEI of the unit being sold, or type its last digits and pick it
 * from the devices in stock in this branch (IMEI1 / IMEI2 / serial). The server checks it again at checkout.
 */
export function ImeiDialog({ productId, productName, taken, onAdd, onClose }: Props) {
  const [value, setValue] = useState('');
  const [error, setError] = useState<string>();
  const [hits, setHits] = useState<Hit[]>([]);

  useEffect(() => {
    const term = value.trim();
    if (term.length < 4) { setHits([]); return; }
    const ac = new AbortController();
    const t = setTimeout(() => {
      posApi.stockImeis(productId, term, ac.signal).then((r) => setHits(r.filter((h) => !taken.includes(h.imei)))).catch(() => {});
    }, 200);
    return () => { clearTimeout(t); ac.abort(); };
  }, [value, productId, taken]);

  function pick(code: string) {
    if (taken.includes(code)) return setError(tt("هذا الـ IMEI مضاف بالفعل"));
    onAdd(code);
  }

  function submit(e: FormEvent) {
    e.preventDefault();
    const v = value.trim().toUpperCase();
    if (!v) return setError(tt("يرجى إدخال IMEI"));
    // one device matches the typed digits (IMEI2 / serial / end of the number) → use its IMEI1
    const exact = hits.find((h) => [h.imei, h.imei2, h.serial].includes(v));
    if (exact) return pick(exact.imei);
    if (hits.length === 1 && v.length < 15) return pick(hits[0].imei);
    pick(v);
  }

  return (
    <Dialog title={`IMEI — ${productName}`} onClose={onClose}>
      <form className="form" onSubmit={submit} noValidate>
        <TextField id="imei" label={tt("رقم IMEI أو السيريال")} value={value} onChange={(v) => { setValue(v); setError(undefined); }}
          error={error} required ltr inputMode="numeric" autoComplete="off" hint={tt("امسح الباركود، أو اكتب آخر 4 أرقام واختر الجهاز")} />
        {hits.length > 0 && (
          <ul className="matches" aria-label={tt("أجهزة متوفرة مطابقة")}>
            {hits.map((h) => {
              // the main number is shown in bold; a serial-only device (imei = serial) does not repeat it as S/N
              const more = deviceCodes(h).filter((c) => c.label !== 'IMEI1' && !(c.label === 'S/N' && serialOnly(h)));
              return (
                <li key={h.id}>
                  <button type="button" onClick={() => pick(h.imei)}>
                    <b className="mono" dir="ltr">{h.imei}</b>
                    {more.length > 0 && <small className="mono" dir="ltr">{more.map((c) => `${c.label} ${c.value}`).join(' · ')}</small>}
                  </button>
                </li>
              );
            })}
          </ul>
        )}
        <Button type="submit" block>{tt("إضافة")}</Button>
      </form>
    </Dialog>
  );
}
