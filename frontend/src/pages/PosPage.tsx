import { useCallback, useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import type { ApiError } from '../api/client';
import { posApi } from '../api/pos';
import { round, useMoney } from '../auth/company';
import { can } from '../auth/RequireAuth';
import { AppHeader } from '../components/layout/AppHeader';
import { CartPanel } from '../components/pos/CartPanel';
import { CashOpenDialog } from '../components/pos/CashOpenDialog';
import { CustomerDialog } from '../components/pos/CustomerDialog';
import { DiscountDialog } from '../components/pos/DiscountDialog';
import { HoldsDialog } from '../components/pos/HoldsDialog';
import { ImeiDialog } from '../components/pos/ImeiDialog';
import { PaymentDialog } from '../components/pos/PaymentDialog';
import { ProductGrid } from '../components/pos/ProductGrid';
import { Alert } from '../components/ui/Alert';
import { Button } from '../components/ui/Button';
import type { CartLine, CashSessionSummary, CheckoutPayload, Customer, HeldOrder, OrderType, Product } from '../types/pos';

type DialogName = 'customer' | 'discount' | 'pay' | 'holds' | 'cash' | { imei: number } | null;

const HOLDS_KEY = 'xpos.pos.holds';
const loadHolds = (): HeldOrder[] => {
  try { return JSON.parse(localStorage.getItem(HOLDS_KEY) ?? '[]') as HeldOrder[]; } catch { return []; }
};

export function PosPage() {
  const money = useMoney();

  // catalogue
  const [search, setSearch] = useState('');
  const [products, setProducts] = useState<Product[]>([]);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState<ApiError | null>(null);
  const [reload, setReload] = useState(0);

  // order
  const [lines, setLines] = useState<CartLine[]>([]);
  const [customer, setCustomer] = useState<Customer | null>(null);
  const [orderType, setOrderType] = useState<OrderType>('in_store');
  const [deliveryAddress, setDeliveryAddress] = useState('');
  const [addressError, setAddressError] = useState<string>();
  const [discount, setDiscount] = useState(0);
  const [holds, setHolds] = useState<HeldOrder[]>(loadHolds);

  // ui
  const [dialog, setDialog] = useState<DialogName>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [cash, setCash] = useState<CashSessionSummary | null | undefined>(undefined);
  const [view, setView] = useState<'products' | 'cart'>('products'); // phones only

  // ---- data --------------------------------------------------------------
  useEffect(() => {
    const ctrl = new AbortController();
    const t = setTimeout(() => {
      setLoading(true);
      posApi.products(search.trim(), ctrl.signal)
        .then((r) => { setProducts(r); setLoadError(null); })
        .catch((e) => (e as Error).name !== 'AbortError' && setLoadError(e as ApiError))
        .finally(() => setLoading(false));
    }, search ? 250 : 0);
    return () => { clearTimeout(t); ctrl.abort(); };
  }, [search, reload]);

  const refreshCash = useCallback(() => {
    if (!can('cash.open_close')) return setCash(null);
    posApi.cashSession().then(setCash).catch(() => setCash(null));
  }, []);
  useEffect(refreshCash, [refreshCash]);

  useEffect(() => localStorage.setItem(HOLDS_KEY, JSON.stringify(holds)), [holds]);

  // ---- totals ------------------------------------------------------------
  const subtotal = useMemo(() => round(lines.reduce((s, l) => s + l.product.price * l.quantity, 0), money.decimals), [lines, money.decimals]);
  const appliedDiscount = Math.min(discount, subtotal);
  const total = round(subtotal - appliedDiscount, money.decimals);
  const inCart = useMemo(() => Object.fromEntries(lines.map((l) => [l.product.id, l.quantity])), [lines]);
  const count = lines.reduce((s, l) => s + l.quantity, 0);

  // ---- cart ops (stock-aware) -------------------------------------------
  function add(p: Product) {
    setNotice(null);
    if (p.tracks_imei) return setDialog({ imei: p.id });
    setLines((ls) => {
      const found = ls.find((l) => l.product.id === p.id);
      if (found) {
        if (found.quantity + 1 > p.quantity) return ls;
        return ls.map((l) => (l.product.id === p.id ? { ...l, quantity: l.quantity + 1 } : l));
      }
      return p.quantity >= 1 ? [...ls, { product: p, quantity: 1, imeis: [] }] : ls;
    });
  }

  function setQty(id: number, qty: number) {
    if (Number.isNaN(qty)) return;
    setLines((ls) => ls.flatMap((l) => {
      if (l.product.id !== id) return [l];
      const q = Math.min(Math.max(qty, 0), l.product.quantity);
      return q === 0 ? [] : [{ ...l, quantity: q }];
    }));
  }

  function addImei(id: number, imei: string) {
    const p = products.find((x) => x.id === id) ?? lines.find((l) => l.product.id === id)?.product;
    if (!p) return;
    setLines((ls) => {
      const found = ls.find((l) => l.product.id === id);
      if (!found) return [...ls, { product: p, quantity: 1, imeis: [imei] }];
      if (found.quantity + 1 > p.quantity) return ls;
      return ls.map((l) => (l.product.id === id ? { ...l, quantity: l.quantity + 1, imeis: [...l.imeis, imei] } : l));
    });
    setDialog(null);
  }

  function removeImei(id: number, imei: string) {
    setLines((ls) => ls.flatMap((l) => {
      if (l.product.id !== id) return [l];
      const imeis = l.imeis.filter((x) => x !== imei);
      return imeis.length ? [{ ...l, imeis, quantity: imeis.length }] : [];
    }));
  }

  function reset() {
    setLines([]); setCustomer(null); setOrderType('in_store'); setDeliveryAddress(''); setDiscount(0); setAddressError(undefined);
  }

  function hold() {
    setHolds((h) => [{ id: crypto.randomUUID(), at: new Date().toISOString(), lines, customer, orderType, deliveryAddress, discount }, ...h]);
    reset();
    setNotice('تم تعليق الطلب. يمكنك استرجاعه من «المعلّقة».');
  }

  function resume(h: HeldOrder) {
    if (lines.length) hold();
    setLines(h.lines); setCustomer(h.customer); setOrderType(h.orderType); setDeliveryAddress(h.deliveryAddress); setDiscount(h.discount);
    setHolds((all) => all.filter((x) => x.id !== h.id));
    setDialog(null);
    setNotice(null);
  }

  function openPay() {
    if (orderType === 'delivery' && !deliveryAddress.trim()) {
      setAddressError('يرجى إدخال عنوان التوصيل');
      setView('cart');
      document.getElementById('delivery_address')?.focus();
      return;
    }
    setDialog('pay');
  }

  async function checkout(payments: CheckoutPayload['payments']) {
    const result = await posApi.checkout({
      customer_id: customer?.id,
      order_type: orderType,
      delivery_address: orderType === 'delivery' ? deliveryAddress.trim() : undefined,
      discount: appliedDiscount || undefined,
      items: lines.map((l) => (l.product.tracks_imei ? { product_id: l.product.id, imeis: l.imeis } : { product_id: l.product.id, quantity: l.quantity })),
      payments,
    });
    refreshCash();
    return result;
  }

  const imeiProduct = dialog && typeof dialog === 'object' ? (products.find((p) => p.id === dialog.imei) ?? lines.find((l) => l.product.id === dialog.imei)?.product) : undefined;

  return (
    <div className="app app--pos">
      <AppHeader title="نقطة البيع" back={<Link to="/apps" className="appbar__back" aria-label="رجوع للتطبيقات">→</Link>} />

      <div className={`pos pos--${view}`}>
        {/* Part 1: products */}
        <section className="pos__products" aria-label="المنتجات">
          <div className="pos__toolbar">
            <input className="input" type="search" placeholder="ابحث بالاسم أو الباركود" value={search}
              onChange={(e) => setSearch(e.target.value)} aria-label="بحث عن منتج" />
          </div>
          {cash === null && can('cash.open_close') && (
            <div className="pos__cashbar">
              <span>الصندوق مغلق — مطلوب للمبيعات النقدية</span>
              <Button variant="secondary" className="btn--sm" onClick={() => setDialog('cash')}>فتح الصندوق</Button>
            </div>
          )}
          {loadError ? (
            <div className="pos__state">
              <Alert tone="error">{loadError.message}</Alert>
              <Button variant="secondary" onClick={() => setReload((n) => n + 1)}>إعادة المحاولة</Button>
            </div>
          ) : loading && products.length === 0 ? (
            <p className="pos__state" aria-busy="true">جارٍ تحميل المنتجات…</p>
          ) : products.length === 0 ? (
            <p className="pos__state">{search ? 'لا توجد منتجات مطابقة' : 'لا توجد منتجات بعد'}</p>
          ) : (
            <ProductGrid products={products} inCart={inCart} money={money} onAdd={add} />
          )}
        </section>

        {/* Part 2: cart + checkout */}
        <div className="pos__cart">
          {notice && <div className="pos__notice"><Alert tone="success">{notice}</Alert></div>}
          <CartPanel
            money={money} lines={lines} customer={customer} orderType={orderType} deliveryAddress={deliveryAddress}
            addressError={addressError} subtotal={subtotal} discount={appliedDiscount} total={total}
            holdsCount={holds.length} canDiscount={can('sales.discount')}
            onCustomer={() => setDialog('customer')} onClearCustomer={() => setCustomer(null)}
            onOrderType={(t) => { setOrderType(t); setAddressError(undefined); }}
            onAddress={(v) => { setDeliveryAddress(v); setAddressError(undefined); }}
            onQty={setQty} onRemove={(id) => setLines((ls) => ls.filter((l) => l.product.id !== id))}
            onImei={(id) => setDialog({ imei: id })} onRemoveImei={removeImei}
            onHold={hold} onHolds={() => setDialog('holds')} onDiscount={() => setDialog('discount')} onPay={openPay}
          />
        </div>
      </div>

      {/* Phones: switch between the two halves */}
      <nav className="pos__tabs" aria-label="عرض">
        <button type="button" aria-pressed={view === 'products'} onClick={() => setView('products')}>المنتجات</button>
        <button type="button" aria-pressed={view === 'cart'} onClick={() => setView('cart')}>
          السلة ({count}) · {money.format(total)}
        </button>
      </nav>

      {dialog === 'customer' && (
        <CustomerDialog canCreate={can('customers.manage')} onPick={(c) => { setCustomer(c); setDialog(null); }} onClose={() => setDialog(null)} />
      )}
      {dialog === 'discount' && (
        <DiscountDialog money={money} base={subtotal} current={appliedDiscount} onApply={(a) => { setDiscount(a); setDialog(null); }} onClose={() => setDialog(null)} />
      )}
      {dialog === 'holds' && (
        <HoldsDialog money={money} holds={holds} onResume={resume} onDelete={(id) => setHolds((h) => h.filter((x) => x.id !== id))} onClose={() => setDialog(null)} />
      )}
      {dialog === 'cash' && (
        <CashOpenDialog money={money} onOpened={() => { refreshCash(); setDialog(null); setNotice('تم فتح الصندوق.'); }} onClose={() => setDialog(null)} />
      )}
      {imeiProduct && (
        <ImeiDialog productName={imeiProduct.name} taken={lines.find((l) => l.product.id === imeiProduct.id)?.imeis ?? []}
          onAdd={(im) => addImei(imeiProduct.id, im)} onClose={() => setDialog(null)} />
      )}
      {dialog === 'pay' && (
        <PaymentDialog money={money} total={total} customer={customer} canCredit={can('sales.credit')} cashOpen={!!cash}
          onOpenCash={() => setDialog('cash')} onSubmit={checkout} onClose={() => setDialog(null)}
          onDone={() => { reset(); setDialog(null); setView('products'); setReload((n) => n + 1); }} />
      )}
    </div>
  );
}
