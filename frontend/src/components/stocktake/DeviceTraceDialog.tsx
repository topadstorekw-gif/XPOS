import { useEffect, useState } from 'react';
import type { ApiError } from '../../api/client';
import { productsApi } from '../../api/products';
import { stocktakesApi } from '../../api/stocktakes';
import { can } from '../../auth/RequireAuth';
import { tt } from '../../i18n';
import type { ImeiTrace } from '../../types/products';
import { ImeiSourceCard, ImeiTimeline } from '../products/ImeiTrace';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { ConfirmDialog } from '../ui/ConfirmDialog';
import { Dialog } from '../ui/Dialog';

/** Movement of a scanned device. One lost in an earlier stocktake goes back to stock from here. */
export function DeviceTraceDialog({ code, stocktake, onClose, onRestored }: { code: string; stocktake: string; onClose: () => void; onRestored: () => void }) {
  const [trace, setTrace] = useState<ImeiTrace | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [asking, setAsking] = useState(false);
  useEffect(() => {
    let alive = true;
    productsApi.trace(code).then((t) => alive && setTrace(t)).catch((e) => alive && setError((e as ApiError).message));
    return () => { alive = false; };
  }, [code]);
  const lost = trace?.imei.status === 'lost' && can('inventory.adjust');

  return (
    <>
      <Dialog title={tt("حركة IMEI {0}", code)} onClose={onClose} wide footer={lost ? <Button block onClick={() => setAsking(true)}>{tt("وُجد الجهاز: أعده للمخزون")}</Button> : undefined}>
        {error && <Alert tone="error">{error}</Alert>}
        {!trace && !error && <p className="muted">{tt("جارٍ التحميل…")}</p>}
        {trace && <><ImeiSourceCard trace={trace} /><ImeiTimeline trace={trace} /></>}
      </Dialog>
      {asking && trace && (
        <ConfirmDialog title={tt("إعادة الجهاز للمخزون")} message={tt("يعود الجهاز {0} متاحاً للبيع في {1} ويزيد مخزونه واحداً.", trace.imei.imei, trace.imei.branch?.name ?? '—')}
          confirmLabel={tt("أعده للمخزون")} onCancel={() => setAsking(false)}
          onConfirm={async () => { await stocktakesApi.deviceFound(trace.imei.id, tt("وُجد في الجرد {0}", stocktake)); onRestored(); }} />
      )}
    </>
  );
}
