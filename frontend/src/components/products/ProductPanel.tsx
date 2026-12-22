import { useEffect, useState, type ReactNode } from 'react';
import { Link } from 'react-router-dom';
import type { ApiError } from '../../api/client';
import { productsApi } from '../../api/products';
import type { Money } from '../../auth/company';
import { can } from '../../auth/RequireAuth';
import { getSession } from '../../auth/session';
import type { CatalogProduct, DeviceRow } from '../../types/products';
import { printHtml } from '../../utils/print';
import { Icon } from '../ui/Icon';
import { tt } from '../../i18n';

const num = new Intl.NumberFormat('en-US', { maximumFractionDigits: 3 });

interface Props {
  product: CatalogProduct;
  money: Money;
  /** changes after every save, so branch quantities and devices are read again */
  version: number;
  badges: ReactNode;
  status: ReactNode;
  onEdit?: () => void;
  onPrices?: () => void;
  onDevices: () => void;
  onClose?: () => void;
  onError: (m: string) => void;
}

/** One product in detail: price / cost / profit, quantity per branch, devices in stock. Side panel on wide screens, dialog on the rest. */
export function ProductPanel({ product: p, money, version, badges, status, onEdit, onPrices, onDevices, onClose, onError }: Props) {
  const me = getSession();
  const [stocks, setStocks] = useState<NonNullable<CatalogProduct['stocks']> | null>(null);
  const [devices, setDevices] = useState<{ rows: DeviceRow[]; total: number } | null>(null);
  const showDevices = p.tracks_imei && can('imei.view');

  useEffect(() => {
    let alive = true;
    setStocks(null);
    setDevices(null);
    productsApi.show(p.id).then((d) => alive && setStocks(d.stocks ?? [])).catch(() => {});
    if (showDevices) productsApi.devices({ product_id: p.id, per_page: 4 }).then((d) => alive && setDevices(d)).catch(() => {});
    return () => { alive = false; };
  }, [p.id, version, showDevices]);

  const branches = (stocks ?? []).filter((s) => me?.all_branches || s.branch_id === me?.branch?.id).sort((a, b) => b.quantity - a.quantity);
  const max = Math.max(1, ...branches.map((s) => Number(s.quantity)));
  const profit = p.cost_price != null ? p.price - p.cost_price : null;
  const sum = (v: number) => <b dir="ltr">{money.amount(v)}</b>;

  async function label(id: number) {
    try {
      printHtml(await productsApi.labels({ ids: [id] }, '50x30'));
    } catch (e) {
      onError((e as ApiError).message);
    }
  }

  return (
    <div className="ppanel">
      <div className="ppanel__img">
        {p.image_url ? <img src={p.image_url} alt="" /> : <span aria-hidden="true">{p.name.slice(0, 1)}</span>}
        {onClose && <button type="button" className="ppanel__x" onClick={onClose} aria-label={tt("إغلاق التفاصيل")}><Icon name="x" size={19} /></button>}
      </div>
      <div className="ppanel__body">
        <div>
          <h2 className="ppanel__name"><bdi>{p.name}</bdi></h2>
          <p className="ppanel__sub">{[p.brand?.name, p.category?.name].filter((x, i, a) => x && a.indexOf(x) === i).map((x) => `${x} · `)}<bdi dir="ltr">{p.barcode ?? p.sku ?? '—'}</bdi></p>
        </div>
        <div className="ppanel__tags">{badges}{status}</div>

        <div className="ppanel__money">
          {p.cost_price != null && <div><small>{tt("الشراء")}</small>{sum(p.cost_price)}</div>}
          <div><small>{tt("البيع")}</small>{sum(p.price)}</div>
          {profit != null && <div className={profit < 0 ? 'is-loss' : 'is-gain'}><small>{tt("الربح")}</small>{sum(profit)}</div>}
        </div>

        {branches.length > 0 && (
          <section>
            <h3>{tt("الكمية حسب الفرع")} {can('transfers.create') && <Link to="/branches">{tt("نقل بين الفروع")}</Link>}</h3>
            <ul className="ppanel__branches">
              {branches.map((s) => (
                <li key={s.branch_id}>
                  <span>{s.branch?.name ?? '—'}</span>
                  <span className="ppanel__bar"><i style={{ width: `${Math.max(Number(s.quantity) > 0 ? 4 : 0, (Number(s.quantity) / max) * 100)}%` }} /></span>
                  <b>{num.format(Number(s.quantity))}</b>
                </li>
              ))}
            </ul>
          </section>
        )}

        {showDevices && !!devices?.rows.length && (
          <section>
            <h3>{tt("الأجهزة المتوفرة")} <button type="button" className="link-btn" onClick={onDevices}>{tt("عرض الكل ({0})", devices.total)}</button></h3>
            <ul className="ppanel__devs">
              {devices.rows.map((d) => (
                <li key={d.id}><bdi dir="ltr">{d.imei}</bdi><button type="button" onClick={() => label(d.id)} aria-label={tt("طباعة ملصق {0}", d.imei)}><Icon name="print" size={19} /></button></li>
              ))}
            </ul>
          </section>
        )}

        {(onEdit || onPrices) && (
          <div className="ppanel__foot">
            {onEdit && <button type="button" className="btn btn--dark" onClick={onEdit}><Icon name="edit" size={19} />{tt("تعديل المنتج")}</button>}
            {onPrices && <button type="button" className="btn btn--secondary" onClick={onPrices}><Icon name="hist" size={19} />{tt("سجل الأسعار")}</button>}
          </div>
        )}
      </div>
    </div>
  );
}
