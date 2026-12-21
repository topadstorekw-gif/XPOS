import type { ReactNode } from 'react';
import { stocktakesApi } from '../../api/stocktakes';
import type { Money } from '../../auth/company';
import { tt } from '../../i18n';
import { deviceCodesText } from '../../lib/deviceCodes';
import type { StocktakeDevice, StocktakeDeviceFilter } from '../../types/stocktake';
import { fmtDT, REASON } from './labels';
import { ListState } from './ListState';
import { usePaged } from './usePaged';

/** Devices of the count: missing (approvers) or unexpected. `actions` = what the approver can do about one. */
export function DeviceList({ id, filter, search = '', rev, empty, money, onRemove, actions }: {
  id: number; filter: StocktakeDeviceFilter; search?: string; rev: number; empty: string; money?: Money;
  onRemove?: (d: StocktakeDevice) => void; actions?: (d: StocktakeDevice) => ReactNode;
}) {
  const list = usePaged<StocktakeDevice>(`${filter}|${search}`, rev, (page, signal) => stocktakesApi.devices(id, { filter, search }, page, signal));
  return (
    <ListState list={list} empty={search ? tt("لا توجد أجهزة مطابقة.") : empty}>
      {(rows) => (
        <ul className="stk__rows">
          {rows.map((d) => {
            const reason = d.reason ? REASON[d.reason] : undefined;
            const label = d.reason_label || reason?.[0];
            return (
              <li key={d.id} className="stk__row stk__row--dev">
                <div className="stk__info">
                  <div className="stk__top"><b><bdi>{d.product?.name ?? tt("جهاز غير مسجل")}</bdi></b>
                    {label && <span className={`badge ${d.reason === 'reserved' ? 'badge--wait' : 'badge--ret'}`}>{label}</span>}</div>
                  <small className="mono"><bdi dir="ltr">{deviceCodesText(d) || d.code}</bdi></small>
                  {(d.scanned_at || d.cost != null) && (
                    <small>{d.scanned_at && <>{d.scanned_by && <><bdi>{d.scanned_by.name}</bdi> · </>}<bdi dir="ltr">{fmtDT(d.scanned_at)}</bdi></>}
                      {d.cost != null && money && <>{d.scanned_at && ' · '}{tt("التكلفة")} <b>{money.format(d.cost)}</b></>}</small>
                  )}
                  {actions && reason && <p className="stk__help">{reason[1]}</p>}
                  {actions && <div className="stk__acts">{actions(d)}</div>}
                </div>
                {onRemove && <button type="button" className="link-btn" onClick={() => onRemove(d)}>{tt("إزالة")}</button>}
              </li>
            );
          })}
        </ul>
      )}
    </ListState>
  );
}
