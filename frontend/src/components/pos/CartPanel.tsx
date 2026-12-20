import type { Money } from '../../auth/company';
import { can } from '../../auth/RequireAuth';
import type { CartLine, Customer, OrderType } from '../../types/pos';
import { formatQty } from './ProductGrid';
import { tt } from '../../i18n';

/** Warranty choices for a used device at sale: none / 7 days / a month / two months / custom */
export const WARRANTY_OPTIONS: { days: number; label: string }[] = [
  { days: 0, label: tt("بدون ضمان") }, { days: 7, label: tt("7 أيام") }, { days: 30, label: tt("شهر (30 يوماً)") }, { days: 60, label: tt("شهرين (60 يوماً)") },
];

/** Spare parts sold over the counter: none / 7 / 14 days / a month / 3 months / custom (+ terms) */
export const PART_WARRANTY: { days: number; label: string }[] = [
  { days: 0, label: tt("بدون ضمان") }, { days: 7, label: tt("7 أيام") }, { days: 14, label: tt("14 يوم") }, { days: 30, label: tt("شهر (30 يوماً)") }, { days: 90, label: tt("3 أشهر") },
];
export const PART_TERMS = tt("الضمان لا يشمل الكسر أو السوائل أو سوء الاستخدام");

const ORDER_TYPES: { value: OrderType; label: string }[] = [
  { value: 'in_store', label: tt("داخل المحل") },
  { value: 'pickup', label: tt("استلام من الفرع") },
  { value: 'delivery', label: tt("توصيل") },
];

interface Props {
  money: Money;
  lines: CartLine[];
  customer: Customer | null;
  orderType: OrderType;
  deliveryAddress: string;
  addressError?: string;
  subtotal: number;
  discount: number;
  total: number;
  holdsCount: number;
  canDiscount: boolean;
  onCustomer: () => void;
  onClearCustomer: () => void;
  onOrderType: (t: OrderType) => void;
  onAddress: (v: string) => void;
  onQty: (productId: number, qty: number) => void;
  onRemove: (productId: number) => void;
  onImei: (productId: number) => void;
  onRemoveImei: (productId: number, imei: string) => void;
  /** manual price (the server asks for the manager's approval) */
  onPrice: (productId: number) => void;
  /** used devices: warranty days (0 = none) */
  onWarranty: (productId: number, days: number) => void;
  /** spare parts: warranty terms */
  onTerms: (productId: number, terms: string) => void;
  /** spare parts: technician / wholesale price tier on or off */
  onTier: (productId: number, price: number | undefined) => void;
  onHold: () => void;
  onHolds: () => void;
  onDiscount: () => void;
  onPay: () => void;
}

export function CartPanel(p: Props) {
  const empty = p.lines.length === 0;

  return (
    <section className="cart" aria-label={tt("السلة وإتمام الطلب")}>
      {/* Customer */}
      <div className="cart__block">
        {p.customer ? (
          <div className="cust">
            <div className="cust__info">
              <span className="cust__name">{p.customer.name}</span>
              <span className="cust__meta" dir="ltr">{p.customer.phone ?? '—'}</span>
            </div>
            <button type="button" className="btn btn--secondary btn--sm" onClick={p.onCustomer}>{tt("تغيير")}</button>
            <button type="button" className="linkbtn" onClick={p.onClearCustomer}>{tt("إزالة")}</button>
          </div>
        ) : (
          <button type="button" className="btn btn--secondary btn--block" onClick={p.onCustomer}>{tt("+ إضافة عميل")}</button>
        )}
      </div>

      {/* Order type */}
      <div className="cart__block">
        <div className="seg" role="radiogroup" aria-label={tt("نوع الطلب")}>
          {ORDER_TYPES.map((t) => (
            <button key={t.value} type="button" role="radio" aria-checked={p.orderType === t.value}
              className="seg__btn" onClick={() => p.onOrderType(t.value)}>{t.label}</button>
          ))}
        </div>
        {p.orderType === 'delivery' && (
          <div className="field">
            <label className="field__label" htmlFor="delivery_address">{tt("عنوان التوصيل")}<span className="field__req" aria-hidden="true">*</span></label>
            <input id="delivery_address" className="input" value={p.deliveryAddress} onChange={(e) => p.onAddress(e.target.value)}
              placeholder={tt("المنطقة، القطعة، الشارع، المنزل")} aria-invalid={p.addressError ? true : undefined}
              aria-describedby={p.addressError ? 'delivery_address-error' : undefined} />
            {p.addressError && <span id="delivery_address-error" className="field__error">{p.addressError}</span>}
          </div>
        )}
      </div>

      {/* Lines */}
      <div className="cart__lines">
        {empty ? (
          <p className="cart__empty">{tt("السلة فارغة. اضغط على أي منتج لإضافته.")}</p>
        ) : (
          <ul className="lines">
            {p.lines.map((l) => {
              const unit = l.price ?? l.product.price;
              const used = l.product.condition === 'used';
              const part = !used && !!l.product.is_spare_part;
              const options = part ? PART_WARRANTY : WARRANTY_OPTIONS;
              const custom = l.warrantyDays !== undefined && !options.some((o) => o.days === l.warrantyDays);
              const tech = l.product.technician_price;
              const tier = part && tech != null && tech < l.product.price && p.canDiscount;
              const onTier = tier && l.price !== undefined && Math.abs(l.price - tech) < 0.0005;
              return (
              <li key={l.product.id} className="line">
                <div className="line__top">
                  <span className="line__name">{l.product.name}</span>
                  <span className="line__total">{p.money.format(unit * l.quantity)}</span>
                </div>
                <div className="line__bottom">
                  <button type="button" className={`line__price${l.price !== undefined ? ' is-manual' : ''}`} onClick={() => p.onPrice(l.product.id)}
                    aria-label={tt("تعديل سعر {0}", l.product.name)} title={tt("تعديل السعر يدوياً (يحتاج موافقة المدير)")}>
                    {p.money.format(unit)} × {formatQty(l.quantity)}{l.price !== undefined ? ' ✎' : ''}
                  </button>
                  {l.product.tracks_imei ? (
                    <button type="button" className="btn btn--secondary btn--sm" onClick={() => p.onImei(l.product.id)}
                      disabled={l.quantity >= l.product.quantity}>+ IMEI</button>
                  ) : (
                    <div className="stepper" role="group" aria-label={tt("كمية {0}", l.product.name)}>
                      <button type="button" onClick={() => p.onQty(l.product.id, l.quantity - 1)} aria-label={tt("إنقاص")}>−</button>
                      <input type="text" inputMode="numeric" min={1} max={l.product.quantity} value={l.quantity}
                        onChange={(e) => p.onQty(l.product.id, Number(e.target.value))} aria-label={tt("الكمية")} />
                      <button type="button" onClick={() => p.onQty(l.product.id, l.quantity + 1)}
                        disabled={l.quantity >= l.product.quantity} aria-label={tt("زيادة")}>+</button>
                    </div>
                  )}
                  <button type="button" className="line__del" onClick={() => p.onRemove(l.product.id)} aria-label={tt("حذف {0}", l.product.name)}>{tt("حذف")}</button>
                </div>
                {l.product.tracks_imei && (
                  <ul className="imeis">
                    {l.imeis.map((im) => (
                      <li key={im} className="imeis__chip" dir="ltr">
                        {im}
                        <button type="button" onClick={() => p.onRemoveImei(l.product.id, im)} aria-label={tt("إزالة {0}", im)}>✕</button>
                      </li>
                    ))}
                  </ul>
                )}
                {(used || part) && (
                  <div className="line__war">
                    {used ? <span className="badge badge--used">{tt("قسم المستعمل")}</span> : <span className="badge badge--work">{tt("قطعة غيار")}</span>}
                    {tier && (
                      <button type="button" className={`chip${onTier ? ' is-on' : ''}`} aria-pressed={onTier}
                        onClick={() => p.onTier(l.product.id, onTier ? undefined : tech)} title={tt("سعر الفني / الجملة")}>
                        {tt("سعر الفني {0}", p.money.format(tech))}
                      </button>
                    )}
                    <label htmlFor={`war${l.product.id}`}>{tt("الضمان")}</label>
                    <select id={`war${l.product.id}`} value={custom ? 'custom' : String(l.warrantyDays ?? 0)}
                      onChange={(e) => p.onWarranty(l.product.id, e.target.value === 'custom' ? (part ? 60 : 14) : Number(e.target.value))}>
                      {options.map((o) => <option key={o.days} value={o.days}>{o.label}</option>)}
                      <option value="custom">{tt("مدة مخصصة")}</option>
                    </select>
                    {custom && (
                      <>
                        <input type="text" inputMode="numeric" aria-label={tt("عدد أيام الضمان")} value={l.warrantyDays}
                          onChange={(e) => p.onWarranty(l.product.id, Math.min(Math.max(Number(e.target.value.replace(/\D/g, '')) || 0, 0), 3650))} />
                        <span>{tt("يوم")}</span>
                      </>
                    )}
                    {part && (l.warrantyDays ?? 0) > 0 && (
                      <input type="text" className="line__terms" dir="auto" aria-label={tt("شروط الضمان")} placeholder={tt("شروط الضمان")}
                        value={l.warrantyTerms ?? PART_TERMS} maxLength={300} onChange={(e) => p.onTerms(l.product.id, e.target.value)} />
                    )}
                  </div>
                )}
              </li>
              );
            })}
          </ul>
        )}
      </div>

      {/* Totals + actions */}
      <div className="cart__foot">
        <dl className="totals">
          <dt>{tt("المجموع")}</dt><dd>{p.money.format(p.subtotal)}</dd>
          {p.discount > 0 && <><dt>{tt("الخصم")}</dt><dd className="totals__disc">− {p.money.format(p.discount)}</dd></>}
          <dt className="totals__grand">{tt("الإجمالي")}</dt><dd className="totals__grand">{p.money.format(p.total)}</dd>
        </dl>
        <div className="quick">
          {can('sales.hold') && <>
            <button type="button" className="btn btn--secondary" onClick={p.onHold} disabled={empty}>{tt("تعليق")}</button>
            <button type="button" className="btn btn--secondary" onClick={p.onHolds} disabled={p.holdsCount === 0}>
              {tt("المعلّقة")}{p.holdsCount ? ` (${p.holdsCount})` : ''}
            </button>
          </>}
          <button type="button" className="btn btn--secondary" onClick={p.onDiscount} disabled={empty || !p.canDiscount}
            title={p.canDiscount ? undefined : tt("ليس لديك صلاحية منح خصم")}>{tt("خصم")}</button>
        </div>
        <button type="button" className="btn btn--primary btn--block btn--lg" onClick={p.onPay} disabled={empty}>
          {tt("الدفع ·")} {p.money.format(p.total)}
        </button>
      </div>
    </section>
  );
}
