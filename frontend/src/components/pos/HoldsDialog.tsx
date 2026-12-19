import type { Money } from '../../auth/company';
import type { HeldOrder } from '../../types/pos';
import { Dialog } from '../ui/Dialog';

interface Props {
  money: Money;
  holds: HeldOrder[];
  onResume: (h: HeldOrder) => void;
  onDelete: (h: HeldOrder) => void;
  onClose: () => void;
}

/** Parked orders of the branch (all devices) + offline ones still waiting to sync. */
export function HoldsDialog({ money, holds, onResume, onDelete, onClose }: Props) {
  return (
    <Dialog title="الطلبات المعلّقة في الفرع" onClose={onClose}>
      {holds.length === 0 ? (
        <p className="picklist__empty">لا توجد طلبات معلّقة</p>
      ) : (
        <ul className="picklist">
          {holds.map((h) => (
            <li key={h.id} className="hold">
              <button type="button" className="picklist__item" onClick={() => onResume(h)}>
                <span className="picklist__name">{h.customer?.name ?? 'بدون عميل'} · {h.lines.length} صنف · {money.format(h.total)}</span>
                <span className="picklist__meta">
                  {new Date(h.at).toLocaleTimeString('ar', { hour: '2-digit', minute: '2-digit' })}
                  {h.user ? ` · ${h.user}` : ''}
                </span>
                {h.pending && (
                  <span className={`hold__sync${h.syncError ? ' hold__sync--err' : ''}`}>
                    {h.syncError ? `لم تتم المزامنة: ${h.syncError}` : 'على هذا الجهاز — بانتظار المزامنة'}
                  </span>
                )}
              </button>
              <button type="button" className="linkbtn" onClick={() => onDelete(h)}>إلغاء</button>
            </li>
          ))}
        </ul>
      )}
    </Dialog>
  );
}
