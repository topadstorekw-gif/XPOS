import type { Money } from '../../auth/company';
import type { Product } from '../../types/pos';

interface Props {
  products: Product[];
  inCart: Record<number, number>;
  money: Money;
  onAdd: (p: Product) => void;
}

/** Responsive product grid: name, price, available quantity. One tap adds to cart. */
export function ProductGrid({ products, inCart, money, onAdd }: Props) {
  return (
    <ul className="pgrid" aria-label="المنتجات">
      {products.map((p) => {
        const left = p.quantity - (inCart[p.id] ?? 0);
        const out = left <= 0;
        return (
          <li key={p.id}>
            <button type="button" className="pcard" onClick={() => onAdd(p)} disabled={out}
              aria-label={`${p.name}، ${money.format(p.price)}، المتوفر ${p.quantity}`}>
              <span className="pcard__thumb" aria-hidden="true">
                {p.image_url ? <img src={p.image_url} alt="" loading="lazy" /> : p.name.trim().charAt(0)}
              </span>
              <span className="pcard__name">{p.name}</span>
              <span className="pcard__price">{money.format(p.price)}</span>
              <span className={`pcard__stock${out ? ' pcard__stock--out' : left <= 3 ? ' pcard__stock--low' : ''}`}>
                {out ? 'نفدت الكمية' : `المتوفر: ${formatQty(left)}`}
              </span>
              {p.tracks_imei && <span className="pcard__tag">IMEI</span>}
              {inCart[p.id] ? <span className="pcard__badge" aria-hidden="true">{formatQty(inCart[p.id])}</span> : null}
            </button>
          </li>
        );
      })}
    </ul>
  );
}

export const formatQty = (n: number) => (Number.isInteger(n) ? String(n) : n.toFixed(2));
