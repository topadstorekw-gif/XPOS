import { useState, type FormEvent } from 'react';
import type { ApiError } from '../../api/client';
import { usedApi } from '../../api/used';
import type { Money } from '../../auth/company';
import type { UsedDevice } from '../../types/used';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';

/** Edit a used device: name, sale price (while not sold), RAM, source, inspection note. Cost and number never change. */
export function UsedEditDialog({ money, device, onSaved, onClose }: { money: Money; device: UsedDevice; onSaved: (d: UsedDevice) => void; onClose: () => void }) {
  const [f, setF] = useState({ name: device.name, sale_price: String(device.sale_price), ram: device.ram ?? '', source: device.source ?? '', inspection_notes: device.inspection_notes ?? '' });
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const sold = device.state === 'sold';

  async function submit(e: FormEvent) {
    e.preventDefault();
    if (!f.name.trim()) return setError('اسم الجهاز مطلوب');
    const price = Number(f.sale_price);
    if (!sold && (f.sale_price === '' || Number.isNaN(price) || price < 0)) return setError('سعر البيع غير صحيح');
    setBusy(true);
    setError(null);
    try {
      onSaved(await usedApi.update(device.id, {
        name: f.name.trim(), ram: f.ram.trim() || null, source: f.source.trim() || null, inspection_notes: f.inspection_notes.trim() || null,
        ...(sold ? {} : { sale_price: price }),
      }));
    } catch (err) {
      setError((err as ApiError).message);
    } finally {
      setBusy(false);
    }
  }

  const input = (k: keyof typeof f, label: string, ltr = false, disabled = false) => (
    <div className="field">
      <label className="field__label" htmlFor={`ue_${k}`}>{label}</label>
      <input id={`ue_${k}`} className={`input${ltr ? ' input--ltr' : ''}`} value={f[k]} disabled={disabled} onChange={(e) => setF((x) => ({ ...x, [k]: e.target.value }))} />
    </div>
  );

  return (
    <Dialog title={`تعديل ${device.number}`} onClose={onClose}>
      <form className="form" onSubmit={submit} noValidate>
        {error && <Alert tone="error">{error}</Alert>}
        {input('name', 'اسم الجهاز')}
        {input('sale_price', `سعر البيع (${money.currency})`, true, sold)}
        {input('ram', 'سعة الرام (RAM)')}
        {input('source', 'مصدر الشراء')}
        {input('inspection_notes', 'ملاحظة الفحص')}
        <Button type="submit" block loading={busy}>حفظ</Button>
      </form>
    </Dialog>
  );
}
