import type { Money } from '../../auth/company';
import type { Product } from '../../types/pos';
import { tt } from '../../i18n';

interface Props {
  products: Product[];
  inCart: Record<number, number>;
  money: Money;
  onAdd: (p: Product) => void;
}

/** Product grid (3 per row on phones): photo on top, name, price and stock below. One tap adds to cart. */
export function ProductGrid({ products, inCart, money, onAdd }: Props) {
  return (
    <ul className="posgrid" aria-label={tt("المنتجات")}>
      {products.map((p) => {
        const left = p.quantity - (inCart[p.id] ?? 0);
        const out = left <= 0;
        return (
          <li key={p.id}>
            <button type="button" className={`pcard${inCart[p.id] ? ' is-in' : ''}`} onClick={() => onAdd(p)} disabled={out}
              title={`${p.name} · ${money.format(p.price)}`}
              aria-label={tt("{0}، {1}، المتوفر {2}", p.name, money.format(p.price), p.quantity)}>
              <span className="pcard__thumb" aria-hidden="true">
                {p.image_url ? <img src={p.image_url} alt="" loading="lazy" /> : p.name.trim().charAt(0)}
              </span>
              <span className="pcard__name" dir="auto">{p.name}</span>
              <span className="pcard__foot">
                <span className="pcard__price">{money.amount(p.price)} <small>{money.currency}</small></span>
                <span className={`pcard__stock${out ? ' pcard__stock--out' : left <= 3 ? ' pcard__stock--low' : ''}`}>{out ? tt("نفد") : tt("متوفر {0}", formatQty(left))}</span>
              </span>
              {p.tracks_imei && <span className="pcard__tag">IMEI</span>}
              {p.condition === 'used' && <span className="pcard__tag pcard__tag--used">{tt("مستعمل")}</span>}
              {inCart[p.id] ? <span className="pcard__badge" aria-hidden="true">{formatQty(inCart[p.id])}</span> : null}
            </button>
          </li>
        );
      })}
    </ul>
  );
}

export const formatQty = (n: number) => (Number.isInteger(n) ? String(n) : n.toFixed(2));
