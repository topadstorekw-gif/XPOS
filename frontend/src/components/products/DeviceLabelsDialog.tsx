import { useEffect, useState } from 'react';
import type { ApiError } from '../../api/client';
import { productsApi } from '../../api/products';
import type { DeviceRow } from '../../types/products';
import { printHtml } from '../../utils/print';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { tt } from '../../i18n';

/** Devices in stock (one product or all): tick what you need and print its carton labels. */
export function DeviceLabelsDialog({ product, onClose }: { product?: { id: number; name: string }; onClose: () => void }) {
  const [input, setInput] = useState('');
  const [search, setSearch] = useState('');
  const [rows, setRows] = useState<DeviceRow[] | null>(null);
  const [total, setTotal] = useState(0);
  const [picked, setPicked] = useState<Set<number>>(new Set());
  const [size, setSize] = useState<'50x30' | 'a4'>('50x30');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => { const t = setTimeout(() => setSearch(input.trim()), 300); return () => clearTimeout(t); }, [input]);
  useEffect(() => {
    const ac = new AbortController();
    productsApi.devices({ product_id: product?.id, search, per_page: 200 }, ac.signal)
      .then((r) => { setRows(r.rows); setTotal(r.total); })
      .catch((e) => { if ((e as Error).name !== 'AbortError') setError((e as ApiError).message); });
    return () => ac.abort();
  }, [product?.id, search]);

  const all = !!rows?.length && rows.every((r) => picked.has(r.id));
  const flip = (ids: number[], on: boolean) => setPicked((s) => { const n = new Set(s); ids.forEach((id) => (on ? n.add(id) : n.delete(id))); return n; });

  async function print() {
    setBusy(true);
    setError(null);
    try {
      printHtml(await productsApi.labels({ ids: [...picked] }, size));
    } catch (e) {
      setError((e as ApiError).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={product ? tt("أجهزة «{0}» المتوفرة", product.name) : tt("طباعة ملصقات الأجهزة")} onClose={onClose} wide
      footer={<Button type="button" block loading={busy} loadingText={tt("جارٍ التجهيز…")} disabled={!picked.size} onClick={print}>{picked.size ? tt("طباعة {0} ملصق", picked.size) : tt("اختر الأجهزة لطباعة ملصقاتها")}</Button>}>
      {error && <Alert tone="error">{error}</Alert>}
      <input className="input" type="search" value={input} onChange={(e) => setInput(e.target.value)} placeholder={tt("ابحث برقم IMEI أو جزء منه")} aria-label={tt("ابحث برقم IMEI أو جزء منه")} autoComplete="off" />
      <div className="seg" role="radiogroup" aria-label={tt("مقاس الملصق")}>
        <button type="button" role="radio" aria-checked={size === '50x30'} className="seg__btn" onClick={() => setSize('50x30')}>{tt("ملصق 50×30")}</button>
        <button type="button" role="radio" aria-checked={size === 'a4'} className="seg__btn" onClick={() => setSize('a4')}>{tt("ورقة A4")}</button>
      </div>
      {rows && !rows.length && <p className="slist__empty">{tt("لا توجد أجهزة متوفرة.")}</p>}
      {!!rows?.length && (
        <ul className="devlist">
          <li><label className="devlist__row devlist__row--all"><input type="checkbox" checked={all} onChange={(e) => flip(rows.map((r) => r.id), e.target.checked)} /><b>{tt("تحديد الكل ({0})", rows.length)}</b></label></li>
          {rows.map((r) => (
            <li key={r.id}>
              <label className="devlist__row">
                <input type="checkbox" checked={picked.has(r.id)} onChange={(e) => flip([r.id], e.target.checked)} />
                <span className="devlist__txt">
                  <b dir="ltr">{r.imei}</b>
                  <small>{[product ? null : r.product?.name, r.serial, r.branch?.name].filter(Boolean).join(' · ')}</small>
                </span>
              </label>
            </li>
          ))}
        </ul>
      )}
      {rows && total > rows.length && <p className="muted">{tt("المعروض أول {0} من {1}. ابحث برقم IMEI للوصول للباقي.", rows.length, total)}</p>}
    </Dialog>
  );
}
