import { useState } from 'react';
import type { Money } from '../../auth/company';
import { can } from '../../auth/RequireAuth';
import { CUSTOMER_METHODS, isElectronic, methodLabel, type PaymentMethod } from '../../lib/paymentMethods';
import type { CartLine, Customer, OrderType } from '../../types/pos';
import { Icon, type IconName } from '../ui/Icon';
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

/** How this sale is paid: one method for the whole total, or a split. */
export type PayMode = PaymentMethod | 'split';
const PAY_ICONS: Record<PayMode, IconName> = { cash: 'cash', knet: 'card', wamd: 'phone', transfer: 'bank', link: 'link', split: 'split' };
const PAY_MODES: PayMode[] = [...CUSTOMER_METHODS, 'split'];

interface Props {
  money: Money;
  /** number of pieces in words, and as a number for narrow screens; null when the cart is empty */
  pieces: string | null;
  count: string;
  lines: CartLine[];
  customer: Customer | null;
  orderType: OrderType;
  deliveryAddress: string;
  addressError?: string;
  subtotal: number;
  discount: number;
  total: number;
  canDiscount: boolean;
  /** phones: back to the product grid */
  onBack: () => void;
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
  onDiscount: () => void;
  method: PayMode;
  onMethod: (m: PayMode) => void;
  reference: string;
  onReference: (v: string) => void;
  paying: boolean;
  /** cash and split open the payment dialog; an electronic method for the whole total is collected here */
  onPay: () => void;
}

/** The cart as a paper receipt on the green frame, with the payment methods under it. */
export function CartPanel(p: Props) {
  const empty = p.lines.length === 0;

  return (
    <section className="cart" aria-label={tt("السلة وإتمام الطلب")}>
      <header className="cart__head">
        <button type="button" className="cart__tool cart__back" onClick={p.onBack} aria-label={tt("رجوع للمنتجات")}><Icon name="right" size={22} flip /></button>
        <h2 className="cart__title">{tt("السلة")}{p.pieces && <><span className="cart__words"> · {p.pieces}</span><span className="cart__n" aria-hidden="true">{p.count}</span></>}</h2>
        <button type="button" className="cart__tool" onClick={p.onDiscount} disabled={empty || !p.canDiscount}
          title={p.canDiscount ? undefined : tt("ليس لديك صلاحية منح خصم")}><Icon name="tag" size={18} />{tt("خصم")}</button>
        {can('sales.hold') && <button type="button" className="cart__tool" onClick={p.onHold} disabled={empty}><Icon name="pause" size={18} />{tt("تعليق")}</button>}
      </header>

      <div className="cart__paper">
        {/* Customer */}
        {p.customer ? (
          <div className="cust">
            <span className="cust__av" aria-hidden="true">{p.customer.name.trim().charAt(0)}</span>
            <div className="cust__info">
              <span className="cust__name">{p.customer.name}</span>
              <span className="cust__meta" dir="ltr">{p.customer.phone ?? '—'}</span>
            </div>
            <button type="button" className="linkbtn" onClick={p.onCustomer}>{tt("تغيير")}</button>
            <button type="button" className="line__del" onClick={p.onClearCustomer} aria-label={tt("إزالة العميل")}><Icon name="x" size={18} /></button>
          </div>
        ) : (
          <button type="button" className="cust cust--add" onClick={p.onCustomer}><span className="cust__av" aria-hidden="true"><Icon name="user" size={20} /></span>{tt("إضافة عميل")}<Icon name="plus" size={18} /></button>
        )}

        {/* Order type */}
        <div className="seg cart__type" role="radiogroup" aria-label={tt("نوع الطلب")}>
          {ORDER_TYPES.map((t) => (
            <button key={t.value} type="button" role="radio" aria-checked={p.orderType === t.value}
              className="seg__btn" onClick={() => p.onOrderType(t.value)}>{t.label}</button>
          ))}
        </div>
        {p.orderType === 'delivery' && (
          <div className="field cart__addr">
            <label className="field__label" htmlFor="delivery_address">{tt("عنوان التوصيل")}<span className="field__req" aria-hidden="true">*</span></label>
            <input id="delivery_address" className="input" value={p.deliveryAddress} onChange={(e) => p.onAddress(e.target.value)}
              placeholder={tt("المنطقة، القطعة، الشارع، المنزل")} aria-invalid={p.addressError ? true : undefined}
              aria-describedby={p.addressError ? 'delivery_address-error' : undefined} />
            {p.addressError && <span id="delivery_address-error" className="field__error">{p.addressError}</span>}
          </div>
        )}

        {/* Lines */}
        {empty ? (
          <div className="cart__empty"><Icon name="scan" size={40} stroke={1.6} /><p>{tt("السلة فارغة. اضغط على أي منتج لإضافته.")}</p></div>
        ) : (
          <ul className="lines">{p.lines.map((l) => <Line key={l.product.id} l={l} p={p} />)}</ul>
        )}

        {/* Totals */}
        <dl className="totals cart__totals">
          {p.discount > 0 && <>
            <dt>{tt("المجموع")}</dt><dd>{p.money.format(p.subtotal)}</dd>
            <dt>{tt("الخصم")}</dt><dd className="totals__disc">− {p.money.format(p.discount)}</dd>
          </>}
          <dt className="totals__grand">{tt("الإجمالي")}</dt><dd className="totals__grand">{p.money.amount(p.total)} <small>{p.money.currency}</small></dd>
        </dl>
      </div>
      <div className="cart__zig" aria-hidden="true" />

      {/* Payment */}
      <div className="cart__pay">
        <div className="paym" role="radiogroup" aria-label={tt("طريقة الدفع")}>
          {PAY_MODES.map((m) => (
            <button key={m} type="button" role="radio" aria-checked={p.method === m} className="paym__btn" onClick={() => p.onMethod(m)}>
              <Icon name={PAY_ICONS[m]} size={21} />{m === 'split' ? tt("دفع مقسّم") : methodLabel(m)}
            </button>
          ))}
        </div>
        {p.method !== 'split' && isElectronic(p.method) && !empty && (
          <input className="input input--ltr cart__ref" value={p.reference} onChange={(e) => p.onReference(e.target.value)} maxLength={100} autoComplete="off"
            placeholder={tt("رقم العملية (اختياري)")} aria-label={tt("رقم العملية (اختياري)")} />
        )}
        <button type="button" className="btn btn--primary btn--block cart__collect" onClick={p.onPay} disabled={empty || p.paying} aria-busy={p.paying || undefined}>
          {p.paying ? <><span className="spinner" aria-hidden="true" />{tt("جارٍ إصدار الفاتورة…")}</> : tt("تحصيل {0}", p.money.format(p.total))}
        </button>
      </div>
    </section>
  );
}

function Line({ l, p }: { l: CartLine; p: Props }) {
  const unit = l.price ?? l.product.price;
  const used = l.product.condition === 'used';
  const part = !used && !!l.product.is_spare_part;
  const tech = l.product.technician_price;
  const tier = part && tech != null && tech < l.product.price && p.canDiscount;
  const onTier = tier && l.price !== undefined && Math.abs(l.price - tech) < 0.0005;
  return (
    <li className="line">
      <span className="line__img" aria-hidden="true">{l.product.image_url ? <img src={l.product.image_url} alt="" /> : l.product.name.trim().charAt(0)}</span>
      <div className="line__main">
        <div className="line__top">
          <span className="line__name" dir="auto">{l.product.name}</span>
          <span className="line__total">{p.money.format(unit * l.quantity)}</span>
        </div>
        <div className="line__bottom">
          <button type="button" className={`line__price${l.price !== undefined ? ' is-manual' : ''}`} onClick={() => p.onPrice(l.product.id)}
            aria-label={tt("تعديل سعر {0}", l.product.name)} title={tt("تعديل السعر يدوياً (يحتاج موافقة المدير)")}>
            {p.money.format(unit)} × {formatQty(l.quantity)}<Icon name="edit" size={13} />
          </button>
          <button type="button" className="line__del" onClick={() => p.onRemove(l.product.id)} aria-label={tt("حذف {0}", l.product.name)}><Icon name="trash" size={18} /></button>
          {l.product.tracks_imei ? (
            <button type="button" className="line__imei" onClick={() => p.onImei(l.product.id)} disabled={l.quantity >= l.product.quantity}><Icon name="plus" size={15} stroke={2.6} />IMEI</button>
          ) : (
            <div className="stepper" role="group" aria-label={tt("كمية {0}", l.product.name)}>
              <button type="button" onClick={() => p.onQty(l.product.id, l.quantity - 1)} aria-label={tt("إنقاص")}><Icon name="minus" size={16} stroke={2.4} /></button>
              <input type="text" inputMode="numeric" min={1} max={l.product.quantity} value={l.quantity}
                onChange={(e) => p.onQty(l.product.id, Number(e.target.value))} aria-label={tt("الكمية")} />
              <button type="button" onClick={() => p.onQty(l.product.id, l.quantity + 1)}
                disabled={l.quantity >= l.product.quantity} aria-label={tt("زيادة")}><Icon name="plus" size={16} stroke={2.4} /></button>
            </div>
          )}
        </div>
        {l.product.tracks_imei && (
          <ul className="imeis">
            {l.imeis.map((im) => (
              <li key={im} className="imeis__chip" dir="ltr">
                {im}
                <button type="button" onClick={() => p.onRemoveImei(l.product.id, im)} aria-label={tt("إزالة {0}", im)}><Icon name="x" size={13} stroke={2.6} /></button>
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
            <WarrantyPick l={l} part={part} onDays={(d) => p.onWarranty(l.product.id, d)} />
            {part && (l.warrantyDays ?? 0) > 0 && (
              <input type="text" className="line__terms" dir="auto" aria-label={tt("شروط الضمان")} placeholder={tt("شروط الضمان")}
                value={l.warrantyTerms ?? PART_TERMS} maxLength={300} onChange={(e) => p.onTerms(l.product.id, e.target.value)} />
            )}
          </div>
        )}
      </div>
    </li>
  );
}

/** Warranty period; the custom field stays open while its number passes through a listed period (7 on the way to 75). */
function WarrantyPick({ l, part, onDays }: { l: CartLine; part: boolean; onDays: (days: number) => void }) {
  const options = part ? PART_WARRANTY : WARRANTY_OPTIONS;
  const days = l.warrantyDays ?? 0;
  const [custom, setCustom] = useState(!options.some((o) => o.days === days));
  return (
    <>
      <label htmlFor={`war${l.product.id}`}>{tt("الضمان")}</label>
      <select id={`war${l.product.id}`} value={custom ? 'custom' : String(days)}
        onChange={(e) => { const c = e.target.value === 'custom'; setCustom(c); onDays(c ? (part ? 60 : 14) : Number(e.target.value)); }}>
        {options.map((o) => <option key={o.days} value={o.days}>{o.label}</option>)}
        <option value="custom">{tt("مدة مخصصة")}</option>
      </select>
      {custom && (
        <>
          <input type="text" inputMode="numeric" aria-label={tt("عدد أيام الضمان")} value={days || ''}
            onChange={(e) => onDays(Math.min(Number(e.target.value.replace(/\D/g, '')) || 0, 3650))} />
          <span>{tt("يوم")}</span>
        </>
      )}
    </>
  );
}
