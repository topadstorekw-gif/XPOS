import { useState } from 'react';
import type { ApiError } from '../../api/client';
import { productsApi } from '../../api/products';
import { can } from '../../auth/RequireAuth';
import { printHtml } from '../../utils/print';
import { tt } from '../../i18n';
import { Icon } from '../ui/Icon';

/** "Print IMEI label" for the carton: 50×30 mm label roll, or an A4 sheet of labels. */
export function ImeiLabelButton({ by, label = tt("ملصق IMEI"), onError }: { by: { ids?: number[]; purchase_id?: number; imei?: string }; label?: string; onError?: (m: string) => void }) {
  const [busy, setBusy] = useState(false);
  if (!can('imei.view')) return null;
  async function go(size: '50x30' | 'a4') {
    setBusy(true);
    try {
      printHtml(await productsApi.labels(by, size));
    } catch (e) {
      onError?.((e as ApiError).message);
    } finally {
      setBusy(false);
    }
  }
  return (
    <span className="lblbtn" role="group" aria-label={tt("طباعة ملصق IMEI")}>
      <button type="button" className="btn btn--secondary btn--sm" disabled={busy} onClick={() => go('50x30')}><Icon name="print" size={18} />{label} 50×30</button>
      <button type="button" className="btn btn--secondary btn--sm" disabled={busy} onClick={() => go('a4')}>{tt("ورقة A4")}</button>
    </span>
  );
}
