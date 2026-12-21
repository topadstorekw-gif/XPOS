import { useEffect, useState } from 'react';
import type { ApiError } from '../../api/client';
import { stocktakesApi } from '../../api/stocktakes';
import { localName, tt } from '../../i18n';
import { deviceCodesText } from '../../lib/deviceCodes';
import type { StocktakeDevice, StocktakeItem } from '../../types/stocktake';
import { Alert } from '../ui/Alert';
import { fmtDT, fmtQty } from './labels';
import { QtyField } from './QtyField';
import type { ScanQueue } from './scanQueue';

/** One product of the count. Never shows what the system expects, whoever is counting. */
export function CountRow({ stocktakeId, item, queue, devRev, editable, onCode, onDone }: {
  stocktakeId: number; item: StocktakeItem; queue: ScanQueue; devRev: number; editable: boolean; onCode: (code: string) => void; onDone: () => void;
}) {
  const [open, setOpen] = useState(false);
  const name = localName(item.product);
  const qty = queue.shown(item);
  const waiting = queue.waitingFor(item.id);
  const none = item.tracks_imei ? item.scanned_devices === 0 && qty === 0 : qty === 0;
  const counted = item.tracks_imei ? item.scanned_devices > 0 || qty === 0 : qty !== null;

  return (
    <li className={`stk__row${counted ? ' is-counted' : ''}`}>
      <span className="stk__img" aria-hidden="true">{item.product.image ? <img src={item.product.image} alt="" loading="lazy" /> : counted ? '✓' : name.slice(0, 1)}</span>
      <div className="stk__info">
        <b><bdi>{name}</bdi></b>
        {(item.product.barcode || item.product.sku) && <small className="mono"><bdi dir="ltr">{item.product.barcode || item.product.sku}</bdi></small>}
        {counted && item.counted_at && <small>{item.counted_by && <><bdi>{item.counted_by.name}</bdi> · </>}<bdi dir="ltr">{fmtDT(item.counted_at)}</bdi></small>}
      </div>
      <div className="stk__ctl">
        {item.tracks_imei ? (
          <button type="button" className="stk__devs" aria-expanded={open} disabled={!item.scanned_devices} onClick={() => setOpen((o) => !o)}>
            <b>{counted ? fmtQty(item.scanned_devices) : '—'}</b> {tt("أجهزة ممسوحة")}{item.scanned_devices > 0 && <span aria-hidden="true">{open ? ' ▴' : ' ▾'}</span>}
          </button>
        ) : editable ? (
          <QtyField value={qty} name={name} waiting={waiting} onMore={() => queue.more(item)} onLess={() => queue.less(item)}
            onTotal={(v) => queue.total(item, v)} onCode={onCode} onDone={onDone} />
        ) : <b className="stk__fixed">{qty === null ? '—' : fmtQty(qty)}</b>}
        {editable && (none ? (
          <span className="stk__none"><span className="badge badge--voided">{tt("لا يوجد")}</span>
            <button type="button" className="link-btn" onClick={() => queue.total(item, null)}>{tt("تراجع")}</button></span>
        ) : !counted ? (
          <button type="button" className="btn btn--secondary btn--sm" onClick={() => queue.total(item, 0)}>{tt("لا يوجد")}</button>
        ) : null)}
        {!editable && none && <span className="badge badge--voided">{tt("لا يوجد")}</span>}
        {!counted && !editable && <span className="badge badge--wait">{tt("غير معدود")}</span>}
      </div>
      {open && item.scanned_devices > 0 && (
        <ItemDevices stocktakeId={stocktakeId} item={item} rev={devRev} onRemove={editable ? (d) => queue.remove(d) : undefined} />
      )}
    </li>
  );
}

/** The devices of one product scanned so far, with «remove» for a wrong scan. */
function ItemDevices({ stocktakeId, item, rev, onRemove }: { stocktakeId: number; item: StocktakeItem; rev: number; onRemove?: (d: StocktakeDevice) => void }) {
  const [rows, setRows] = useState<StocktakeDevice[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [removed, setRemoved] = useState<number[]>([]);
  const [tick, setTick] = useState(0);
  const { id: productId, name } = item.product;
  const wanted = item.scanned_devices;

  useEffect(() => {
    const ac = new AbortController();
    (async () => {
      const mine: StocktakeDevice[] = []; // the search also finds products with a similar name
      for (let page = 1; page <= 20; page++) {
        const r = await stocktakesApi.devices(stocktakeId, { filter: 'found', search: name.slice(0, 100) }, page, ac.signal, 100);
        mine.push(...r.data.filter((d) => d.product?.id === productId));
        if (mine.length >= wanted || page >= r.meta.last_page) break;
      }
      setRows(mine);
      setRemoved([]);
      setError(null);
    })().catch((e) => { if (!ac.signal.aborted) setError((e as ApiError).message); });
    return () => ac.abort();
  }, [stocktakeId, productId, name, wanted, rev, tick]);

  return (
    <div className="stk__sub">
      {error && <div className="stk__error"><Alert tone="error">{error}</Alert><button type="button" className="btn btn--secondary btn--sm" onClick={() => setTick((n) => n + 1)}>{tt("إعادة المحاولة")}</button></div>}
      {!rows ? !error && <p className="muted">{tt("جارٍ التحميل…")}</p> : (
        <ul>
          {rows.filter((d) => !removed.includes(d.id)).map((d) => (
            <li key={d.id}>
              <span className="mono"><bdi dir="ltr">{deviceCodesText(d) || d.code}</bdi></span>
              {onRemove && <button type="button" className="link-btn" onClick={() => { setRemoved((x) => [...x, d.id]); onRemove(d); }}>{tt("إزالة")}</button>}
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
