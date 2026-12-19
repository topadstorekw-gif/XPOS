import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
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
import { ReceiptDialog } from '../components/pos/ReceiptDialog';
import { ProductGrid, formatQty } from '../components/pos/ProductGrid';
import { Alert } from '../components/ui/Alert';
import { Button } from '../components/ui/Button';
import type { CartLine, CashSessionSummary, CheckoutPayload, CheckoutResult, Customer, HeldOrder, HeldOrderDto, HoldPayload, OrderType, Product } from '../types/pos';

type DialogName = 'customer' | 'discount' | 'pay' | 'holds' | 'cash' | { imei: number } | null;

/** Offline fallback only: holds that could not reach the server yet. Synced automatically, then removed. */
const PENDING_KEY = 'xpos.pos.holds.pending';
const loadPending = (): HeldOrder[] => {
  try { return JSON.parse(localStorage.getItem(PENDING_KEY) ?? '[]') as HeldOrder[]; } catch { return []; }
};

/** crypto.randomUUID needs a secure context (HTTPS / localhost); fall back for plain HTTP inside the shop LAN. */
const uuid = (): string =>
  typeof crypto.randomUUID === 'function'
    ? crypto.randomUUID()
    : '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, (c) => (Number(c) ^ (crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (Number(c) / 4)))).toString(16));

const fromDto = (d: HeldOrderDto): HeldOrder => ({
  id: d.uuid,
  serverId: d.id,
  at: d.held_at,
  user: d.user?.name,
  lines: d.items.filter((i) => i.product).map((i) => {
    const gone = new Set(i.unavailable_imeis ?? []);
    const imeis = (i.imeis ?? []).filter((c) => !gone.has(c));
    return { product: i.product!, quantity: i.product!.tracks_imei ? imeis.length : Number(i.quantity), imeis, dropped: gone.size };
  }),
  customer: d.customer,
  orderType: d.order_type,
  deliveryAddress: d.delivery_address ?? '',
  discount: Number(d.discount),
  total: Number(d.total),
});

const toPayload = (h: HeldOrder): HoldPayload => ({
  uuid: h.id,
  customer_id: h.customer?.id,
  order_type: h.orderType,
  delivery_address: h.orderType === 'delivery' && h.deliveryAddress ? h.deliveryAddress : undefined,
  discount: h.discount || undefined,
  held_at: h.at,
  items: h.lines.map((l) => (l.product.tracks_imei ? { product_id: l.product.id, imeis: l.imeis } : { product_id: l.product.id, quantity: l.quantity })),
});

type Notice = { tone: 'success' | 'warning' | 'error'; text: string } | null;

const svgProps = { viewBox: '0 0 24 24', width: 22, height: 22, fill: 'none', stroke: 'currentColor', strokeWidth: 2, strokeLinecap: 'round' as const, strokeLinejoin: 'round' as const, 'aria-hidden': true };
const CartIcon = <svg {...svgProps}><circle cx="9" cy="20" r="1.5" /><circle cx="18" cy="20" r="1.5" /><path d="M2 3h3l2.6 11.4a1.5 1.5 0 0 0 1.5 1.1h8.6a1.5 1.5 0 0 0 1.5-1.1L21 7H6" /></svg>;
const GridIcon = <svg {...svgProps}><rect x="4" y="4" width="6.5" height="6.5" rx="1.5" /><rect x="13.5" y="4" width="6.5" height="6.5" rx="1.5" /><rect x="4" y="13.5" width="6.5" height="6.5" rx="1.5" /><rect x="13.5" y="13.5" width="6.5" height="6.5" rx="1.5" /></svg>;
const ChevronIcon = <svg {...svgProps} width={18} height={18}><path d="M15 6l-6 6 6 6" /></svg>;
/** Arabic count of pieces: قطعة واحدة / قطعتان / 3 قطع / 11 قطعة */
const pieces = (n: number) => (n <= 0 ? 'السلة فارغة' : !Number.isInteger(n) ? `${formatQty(n)} قطعة` : n === 1 ? 'قطعة واحدة' : n === 2 ? 'قطعتان' : n <= 10 ? `${n} قطع` : `${n} قطعة`);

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
  const [serverHolds, setServerHolds] = useState<HeldOrder[]>([]);
  const [pending, setPending] = useState<HeldOrder[]>(loadPending);
  const holds = useMemo(() => [...pending, ...serverHolds], [pending, serverHolds]);
  const [receipt, setReceipt] = useState<CheckoutResult | null>(null);

  // ui
  const [dialog, setDialog] = useState<DialogName>(null);
  const [notice, setNotice] = useState<Notice>(null);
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

  // ---- held orders: server first, local queue as offline fallback --------
  useEffect(() => localStorage.setItem(PENDING_KEY, JSON.stringify(pending)), [pending]);

  const refreshHolds = useCallback(async () => {
    if (!can('sales.hold')) return;
    try { setServerHolds((await posApi.holds()).map(fromDto)); } catch { /* offline: keep last list */ }
  }, []);

  const syncing = useRef(false);
  const syncPending = useCallback(async () => {
    const queue = loadPending().filter((h) => !h.syncError);
    if (syncing.current || !queue.length || !navigator.onLine) return;
    syncing.current = true;
    try {
      for (const h of queue) {
        try {
          await posApi.hold(toPayload(h)); // idempotent on uuid
          setPending((p) => p.filter((x) => x.id !== h.id));
        } catch (e) {
          const err = e as ApiError;
          if (err.isNetwork || err.isLocked) break;               // try again later
          setPending((p) => p.map((x) => (x.id === h.id ? { ...x, syncError: err.message } : x))); // keep it, never drop
        }
      }
    } finally {
      syncing.current = false;
      refreshHolds();
    }
  }, [refreshHolds]);

  useEffect(() => {
    refreshHolds();
    syncPending();
    const onOnline = () => syncPending();
    window.addEventListener('online', onOnline);
    const timer = setInterval(() => { syncPending(); refreshHolds(); }, 30_000);
    return () => { window.removeEventListener('online', onOnline); clearInterval(timer); };
  }, [refreshHolds, syncPending]);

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

  function restore(h: HeldOrder) {
    setLines(h.lines); setCustomer(h.customer); setOrderType(h.orderType); setDeliveryAddress(h.deliveryAddress); setDiscount(h.discount);
  }

  async function hold(): Promise<void> {
    const h: HeldOrder = { id: uuid(), at: new Date().toISOString(), lines, customer, orderType, deliveryAddress, discount: appliedDiscount, total };
    reset();
    try {
      const dto = await posApi.hold(toPayload(h));
      setServerHolds((s) => [fromDto(dto), ...s.filter((x) => x.id !== dto.uuid)]);
      setNotice({ tone: 'success', text: 'تم تعليق الطلب. يظهر الآن في كل أجهزة الفرع.' });
    } catch (e) {
      const err = e as ApiError;
      if (err.isNetwork) {
        setPending((p) => [{ ...h, pending: true }, ...p]);
        setNotice({ tone: 'warning', text: 'لا يوجد اتصال: حُفظ الطلب على هذا الجهاز مؤقتاً وسيتزامن تلقائياً عند عودة الإنترنت.' });
      } else {
        restore(h); // keep the cart, nothing lost
        setNotice({ tone: 'error', text: err.message });
      }
    }
  }

  async function resume(h: HeldOrder) {
    setDialog(null);
    let order = h;
    if (h.pending) {
      setPending((p) => p.filter((x) => x.id !== h.id));
    } else {
      try {
        order = fromDto(await posApi.resumeHold(h.serverId!)); // fresh prices + stock; only one device can take it
        setServerHolds((s) => s.filter((x) => x.id !== h.id));
      } catch (e) {
        setNotice({ tone: 'error', text: (e as ApiError).message });
        refreshHolds();
        return;
      }
    }
    if (lines.length) await hold();

    let clamped = false;
    const issues: string[] = [];
    const fitted = order.lines.flatMap((l) => {
      const { dropped, ...line } = l as typeof l & { dropped?: number };
      if (!l.product.is_active) { issues.push(`«${l.product.name}» موقوف وتم حذفه من الطلب`); return []; }
      if (dropped) issues.push(`${dropped} IMEI من «${l.product.name}» لم يعد متاحاً وتم حذفه`);
      if (l.product.tracks_imei) return line.imeis.length ? [line] : [];
      const q = Math.min(l.quantity, l.product.quantity);
      if (q !== l.quantity) clamped = true;
      return q > 0 ? [{ ...line, quantity: q }] : [];
    });
    restore({ ...order, lines: fitted });
    if (clamped) issues.push('تم تعديل بعض الكميات حسب المخزون الحالي');
    setNotice(issues.length ? { tone: 'warning', text: issues.join(' · ') } : null);
    setView('cart');
  }

  async function cancelHold(h: HeldOrder) {
    if (h.pending) return setPending((p) => p.filter((x) => x.id !== h.id));
    try {
      await posApi.cancelHold(h.serverId!);
      setServerHolds((s) => s.filter((x) => x.id !== h.id));
    } catch (e) {
      setNotice({ tone: 'error', text: (e as ApiError).message });
      refreshHolds();
    }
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
      send_whatsapp: false, // sent from the receipt modal on demand
      source: 'pos',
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
          {notice && <div className="pos__notice"><Alert tone={notice.tone}>{notice.text}</Alert></div>}
          <CartPanel
            money={money} lines={lines} customer={customer} orderType={orderType} deliveryAddress={deliveryAddress}
            addressError={addressError} subtotal={subtotal} discount={appliedDiscount} total={total}
            holdsCount={holds.length} canDiscount={can('sales.discount')}
            onCustomer={() => setDialog('customer')} onClearCustomer={() => setCustomer(null)}
            onOrderType={(t) => { setOrderType(t); setAddressError(undefined); }}
            onAddress={(v) => { setDeliveryAddress(v); setAddressError(undefined); }}
            onQty={setQty} onRemove={(id) => setLines((ls) => ls.filter((l) => l.product.id !== id))}
            onImei={(id) => setDialog({ imei: id })} onRemoveImei={removeImei}
            onHold={hold} onHolds={() => { refreshHolds(); setDialog('holds'); }} onDiscount={() => setDialog('discount')} onPay={openPay}
          />
        </div>
      </div>

      {/* Phones: floating cart bar (products) / back to products (cart) */}
      <nav className="pos__bar" aria-label="عرض">
        {view === 'products' ? (
          <button type="button" className="pos__bar-btn" onClick={() => setView('cart')} aria-label={`عرض السلة، ${pieces(count)}، ${money.format(total)}`}>
            <span className="pos__bar-ic" aria-hidden="true">{CartIcon}{count > 0 && <span className="pos__bar-badge">{formatQty(count)}</span>}</span>
            <span className="pos__bar-tx"><b>عرض السلة</b><span>{pieces(count)}</span></span>
            <span className="pos__bar-go"><bdi>{money.format(total)}</bdi>{ChevronIcon}</span>
          </button>
        ) : (
          <button type="button" className="pos__bar-btn" onClick={() => setView('products')}>
            <span className="pos__bar-ic" aria-hidden="true">{GridIcon}</span>
            <span className="pos__bar-tx"><b>المنتجات</b><span>إضافة منتجات أخرى</span></span>
            <span className="pos__bar-go pos__bar-go--ghost"><bdi>{pieces(count)}</bdi>{ChevronIcon}</span>
          </button>
        )}
      </nav>

      {dialog === 'customer' && (
        <CustomerDialog canCreate={can('customers.manage')} onPick={(c) => { setCustomer(c); setDialog(null); }} onClose={() => setDialog(null)} />
      )}
      {dialog === 'discount' && (
        <DiscountDialog money={money} base={subtotal} current={appliedDiscount} onApply={(a) => { setDiscount(a); setDialog(null); }} onClose={() => setDialog(null)} />
      )}
      {dialog === 'holds' && (
        <HoldsDialog money={money} holds={holds} onResume={resume} onDelete={cancelHold} onClose={() => setDialog(null)} />
      )}
      {dialog === 'cash' && (
        <CashOpenDialog money={money} onOpened={() => { refreshCash(); setDialog(null); setNotice({ tone: 'success', text: 'تم فتح الصندوق.' }); }} onClose={() => setDialog(null)} />
      )}
      {imeiProduct && (
        <ImeiDialog productName={imeiProduct.name} taken={lines.find((l) => l.product.id === imeiProduct.id)?.imeis ?? []}
          onAdd={(im) => addImei(imeiProduct.id, im)} onClose={() => setDialog(null)} />
      )}
      {dialog === 'pay' && (
        <PaymentDialog money={money} total={total} customer={customer} canCredit={can('sales.credit')} cashOpen={!!cash}
          onOpenCash={() => setDialog('cash')} onSubmit={checkout} onClose={() => setDialog(null)}
          onPaid={(r) => { reset(); setDialog(null); setReceipt(r); setReload((n) => n + 1); }} />
      )}
      {receipt && (
        <ReceiptDialog money={money} result={receipt} canWhatsapp={can('sales.send_whatsapp')}
          onClose={() => { setReceipt(null); setNotice(null); setView('products'); }} />
      )}
    </div>
  );
}
