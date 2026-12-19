import type { Money } from '../../auth/company';
import type { HeldOrder } from '../../types/pos';
import { Dialog } from '../ui/Dialog';

interface Props {
  money: Money;
  holds: HeldOrder[];
  onResume: (h: HeldOrder) => void;
  onDelete: (id: string) => void;
  onClose: () => void;
}

export function HoldsDialog({ money, holds, onResume, onDelete, onClose }: Props) {
  return (
    <Dialog title="الطلبات المعلّقة" onClose={onClose}>
      <ul className="picklist">
        {holds.map((h) => {
          const total = h.lines.reduce((s, l) => s + l.product.price * l.quantity, 0) - h.discount;
          return (
            <li key={h.id} className="hold">
              <button type="button" className="picklist__item" onClick={() => onResume(h)}>
                <span className="picklist__name">{h.customer?.name ?? 'بدون عميل'} · {h.lines.length} صنف</span>
                <span className="picklist__meta">{new Date(h.at).toLocaleTimeString('ar', { hour: '2-digit', minute: '2-digit' })} · {money.format(total)}</span>
              </button>
              <button type="button" className="linkbtn" onClick={() => onDelete(h.id)}>حذف</button>
            </li>
          );
        })}
      </ul>
    </Dialog>
  );
}
