import { useEffect, useState } from 'react';
import type { ApiError } from '../../api/client';
import { request } from '../../api/client';
import type { Money } from '../../auth/company';
import { Alert } from '../ui/Alert';
import { Dialog } from '../ui/Dialog';
import { tt, arrow } from '../../i18n';

interface Row {
  id: number; field: string; label: string; old_value: number | null; new_value: number | null;
  user: string | null; branch: string | null; notes: string | null; created_at: string;
  reference: { type: string; id: number; number: string | null } | null;
}
interface Data { product: { id: number; name: string; cost_price: number; sale_price: number }; history: Row[] }

const REF: Record<string, string> = { PurchaseInvoice: tt("فاتورة شراء"), UsedPurchase: tt("شراء مستعمل") };
const fmt = (s: string) => new Date(s).toLocaleString('en-GB', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false });

/** Cost & price history of a product: every change of cost / purchase cost / sale price / branch price (who, when, reference). */
export function PriceHistoryDialog({ productId, money, onClose }: { productId: number; money: Money; onClose: () => void }) {
  const [data, setData] = useState<Data | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    request<Data>(`/products/${productId}/price-history`).then(setData).catch((e) => setError((e as ApiError).message));
  }, [productId]);

  const val = (v: number | null) => (v == null ? '—' : money.format(v));
  const diff = (r: Row) => (r.old_value == null || r.new_value == null ? null : r.new_value - r.old_value);
  const ref = (r: Row) => (r.reference ? `${REF[r.reference.type] ?? r.reference.type} ${r.reference.number ?? ''}` : r.notes ?? '—');

  return (
    <Dialog title={data ? tt("سجل التكلفة والأسعار — {0}", data.product.name) : tt("سجل التكلفة والأسعار")} onClose={onClose} xl>
      {error && <Alert tone="error">{error}</Alert>}
      {!data ? (!error && <p className="muted">{tt("جارٍ التحميل…")}</p>) : data.history.length === 0 ? <p className="muted">{tt("لا توجد تغييرات مسجلة بعد.")}</p> : (
        <>
          <table className="ph ph-wide">
            <thead><tr><th>{tt("التاريخ")}</th><th>{tt("الحقل")}</th><th>{tt("القديم")}</th><th>{tt("الجديد")}</th><th>{tt("الفرق")}</th><th>{tt("المستخدم")}</th><th>{tt("المرجع")}</th></tr></thead>
            <tbody>
              {data.history.map((r) => {
                const d = diff(r);
                return (
                  <tr key={r.id}>
                    <td dir="ltr">{fmt(r.created_at)}</td>
                    <td>{r.label}{r.branch && <small className="muted"> · {r.branch}</small>}</td>
                    <td>{val(r.old_value)}</td>
                    <td><b>{val(r.new_value)}</b></td>
                    <td className={d == null ? '' : d > 0 ? 'up' : 'down'}>{d == null ? '—' : `${d > 0 ? '▲' : '▼'} ${money.format(Math.abs(d))}`}</td>
                    <td>{r.user ?? '—'}</td>
                    <td><bdi>{ref(r)}</bdi></td>
                  </tr>
                );
              })}
            </tbody>
          </table>
          <ul className="ph-list">
            {data.history.map((r) => {
              const d = diff(r);
              return (
                <li key={r.id}>
                  <b>{r.label}: {val(r.old_value)} {arrow} {val(r.new_value)} {d != null && <span className={d > 0 ? 'ovr__below' : ''}>({d > 0 ? '▲' : '▼'} {money.format(Math.abs(d))})</span>}</b>
                  <small className="muted"><bdi>{fmt(r.created_at)}</bdi> · {r.user ?? '—'} · <bdi>{ref(r)}</bdi>{r.branch ? ` · ${r.branch}` : ''}</small>
                </li>
              );
            })}
          </ul>
        </>
      )}
    </Dialog>
  );
}
