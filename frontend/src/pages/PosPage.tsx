import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { ApiError } from '../api/client';
import { posApi, posBranchId } from '../api/pos';
import { round, useMoney } from '../auth/company';
import { can } from '../auth/RequireAuth';
import { AppHeader, BackLink } from '../components/layout/AppHeader';
import { CartPanel, PART_TERMS, type PayMode } from '../components/pos/CartPanel';
import { CashOpenDialog } from '../components/pos/CashOpenDialog';
import { CustomerDialog } from '../components/pos/CustomerDialog';
import { DiscountDialog } from '../components/pos/DiscountDialog';
import { HoldsDialog } from '../components/pos/HoldsDialog';
import { ImeiDialog } from '../components/pos/ImeiDialog';
import { PaymentDialog } from '../components/pos/PaymentDialog';
import { ReceiptDialog } from '../components/pos/ReceiptDialog';
import { ProductGrid, formatQty } from '../components/pos/ProductGrid';
import { DrawerDialog } from '../components/pos/DrawerDialog';
import { MatchesDialog } from '../components/pos/MatchesDialog';
import { OverrideDialog } from '../components/pos/OverrideDialog';
import { PriceDialog } from '../components/pos/PriceDialog';
import { EditSaleDialog } from '../components/sales/EditSaleDialog';
import { SaleDetailsDialog } from '../components/sales/SaleDetailsDialog';
import { VoidDialog } from '../components/sales/VoidDialog';
import type { SaleDetail } from '../types/sales';
import { Alert } from '../components/ui/Alert';
import { AppIcon } from '../components/ui/AppIcon';
import { Button } from '../components/ui/Button';
import { Icon } from '../components/ui/Icon';
import { isElectronic, paymentRef } from '../lib/paymentMethods';
import type { CartLine, CashSessionSummary, CheckoutPayload, CheckoutResult, Customer, HeldOrder, HeldOrderDto, HoldPayload, LookupResult, OrderType, OverrideLine, PosSection, Product } from '../types/pos';
import { tt } from '../i18n';

type DialogName = 'customer' | 'discount' | 'pay' | 'holds' | 'cash' | 'drawer' | { imei: number } | { price: number } | null;
type Matches = Extract<LookupResult, { type: 'imei_matches' }>;
/** the last invoice reopened from the POS: details / edit / void, the cart stays as it is */
type LastModal = { kind: 'details' | 'edit' | 'void'; sale: SaleDetail } | null;
type OverrideAsk = { lines: OverrideLine[]; resolve: (token: string | null) => void } | null;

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
const ChevronIcon = <svg {...svgProps} width={18} height={18}><path d="M15 6l-6 6 6 6" /></svg>;
/** Arabic count of pieces: قطعة واحدة / قطعتان / 3 قطع / 11 قطعة */
const pieces = (n: number) => (n <= 0 ? tt("السلة فارغة") : !Number.isInteger(n) ? tt("{0} قطعة", formatQty(n)) : n === 1 ? tt("قطعة واحدة") : n === 2 ? tt("قطعتان") : n <= 10 ? tt("{0} قطع", n) : tt("{0} قطعة", n));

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
  const [method, setMethod] = useState<PayMode>('cash');
  const [reference, setReference] = useState('');
  const [paying, setPaying] = useState(false);

  // ui
  const [dialog, setDialog] = useState<DialogName>(null);
  const [notice, setNotice] = useState<Notice>(null);
  const [cash, setCash] = useState<CashSessionSummary | null | undefined>(undefined);
  const [view, setView] = useState<'products' | 'cart'>('products'); // phones only
  const [section, setSection] = useState<PosSection>('all');
  const [matches, setMatches] = useState<(Matches & { code: string }) | null>(null);
  const [last, setLast] = useState<LastModal>(null);
  const [overrideAsk, setOverrideAsk] = useState<OverrideAsk>(null);

  // ---- data --------------------------------------------------------------
  // the branch the sale is booked to (owners / company managers: their home branch); re-read after a profile refresh
  const branchId = posBranchId();
  // each section is its own server query (used: condition=used, parts: spare_part=1), so nothing hides past the first page
  useEffect(() => {
    const ctrl = new AbortController();
    const t = setTimeout(() => {
      setLoading(true);
      posApi.products(search.trim(), ctrl.signal, section)
        .then((r) => { setProducts(r); setLoadError(null); })
        .catch((e) => (e as Error).name !== 'AbortError' && setLoadError(e as ApiError))
        .finally(() => setLoading(false));
    }, search ? 250 : 0);
    return () => { clearTimeout(t); ctrl.abort(); };
  }, [search, reload, section, branchId]);

  // «قسم المستعمل» chip: asked from the server (any used device for sale in the branch), not guessed from the loaded page
  const [usedInBranch, setUsedInBranch] = useState(false);
  useEffect(() => {
    const ctrl = new AbortController();
    posApi.hasUsed(ctrl.signal).then(setUsedInBranch).catch(() => { /* keep the last answer */ });
    return () => ctrl.abort();
  }, [reload, branchId]);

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
  const subtotal = useMemo(() => round(lines.reduce((s, l) => s + (l.price ?? l.product.price) * l.quantity, 0), money.decimals), [lines, money.decimals]);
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

  /** anti-fraud: every scanned item taken out of the cart is reported (manager alert over the limit) */
  function reportRemoval(p: Product, quantity: number, imei?: string) {
    posApi.event({ type: 'scanned_item_removed', product_id: p.id, product: p.name, quantity, imei }).catch(() => {});
  }

  function removeLine(id: number) {
    const l = lines.find((x) => x.product.id === id);
    if (l) reportRemoval(l.product, l.quantity, l.imeis.join(', ') || undefined);
    setLines((ls) => ls.filter((x) => x.product.id !== id));
  }

  const setLinePrice = (id: number, price: number | undefined) => setLines((ls) => ls.map((l) => (l.product.id === id ? { ...l, price } : l)));
  const setLineWarranty = (id: number, warrantyDays: number) => setLines((ls) => ls.map((l) => (l.product.id === id ? { ...l, warrantyDays } : l)));
  const setLineTerms = (id: number, warrantyTerms: string) => setLines((ls) => ls.map((l) => (l.product.id === id ? { ...l, warrantyTerms } : l)));

  function setQty(id: number, qty: number) {
    if (Number.isNaN(qty)) return;
    const cur = lines.find((l) => l.product.id === id);
    if (cur && qty < cur.quantity) reportRemoval(cur.product, cur.quantity - Math.max(qty, 0));
    setLines((ls) => ls.flatMap((l) => {
      if (l.product.id !== id) return [l];
      const q = Math.min(Math.max(qty, 0), l.product.quantity);
      return q === 0 ? [] : [{ ...l, quantity: q }];
    }));
  }

  function addImei(id: number, imei: string, known?: Product) {
    const p = known ?? products.find((x) => x.id === id) ?? lines.find((l) => l.product.id === id)?.product;
    if (!p) return;
    if (lines.some((l) => l.imeis.includes(imei))) { setDialog(null); return setNotice({ tone: 'warning', text: tt("IMEI {0} مضاف بالفعل في السلة", imei) }); }
    setLines((ls) => {
      const found = ls.find((l) => l.product.id === id);
      if (!found) return [...ls, { product: p, quantity: 1, imeis: [imei] }];
      if (found.quantity + 1 > p.quantity) return ls;
      return ls.map((l) => (l.product.id === id ? { ...l, quantity: l.quantity + 1, imeis: [...l.imeis, imei] } : l));
    });
    setDialog(null);
  }

  function removeImei(id: number, imei: string) {
    const cur = lines.find((l) => l.product.id === id);
    if (cur) reportRemoval(cur.product, 1, imei);
    setLines((ls) => ls.flatMap((l) => {
      if (l.product.id !== id) return [l];
      const imeis = l.imeis.filter((x) => x !== imei);
      return imeis.length ? [{ ...l, imeis, quantity: imeis.length }] : [];
    }));
  }

  function reset() {
    setLines([]); setCustomer(null); setOrderType('in_store'); setDeliveryAddress(''); setDiscount(0); setAddressError(undefined);
    setMethod('cash'); setReference('');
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
      setNotice({ tone: 'success', text: tt("تم تعليق الطلب. يظهر الآن في كل أجهزة الفرع.") });
    } catch (e) {
      const err = e as ApiError;
      if (err.isNetwork) {
        setPending((p) => [{ ...h, pending: true }, ...p]);
        setNotice({ tone: 'warning', text: tt("لا يوجد اتصال: حُفظ الطلب على هذا الجهاز مؤقتاً وسيتزامن تلقائياً عند عودة الإنترنت.") });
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
      if (!l.product.is_active) { issues.push(tt("«{0}» موقوف وتم حذفه من الطلب", l.product.name)); return []; }
      if (dropped) issues.push(tt("{0} IMEI من «{1}» لم يعد متاحاً وتم حذفه", dropped, l.product.name));
      if (l.product.tracks_imei) return line.imeis.length ? [line] : [];
      const q = Math.min(l.quantity, l.product.quantity);
      if (q !== l.quantity) clamped = true;
      return q > 0 ? [{ ...line, quantity: q }] : [];
    });
    restore({ ...order, lines: fitted });
    if (clamped) issues.push(tt("تم تعديل بعض الكميات حسب المخزون الحالي"));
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
      setAddressError(tt("يرجى إدخال عنوان التوصيل"));
      setView('cart');
      document.getElementById('delivery_address')?.focus();
      return;
    }
    // cash needs the received amount, a split its amounts; one electronic method for the whole total is collected right here
    if (method === 'split' || !isElectronic(method)) return setDialog('pay');
    void collect(method);
  }

  function paid(r: CheckoutResult) {
    reset(); setDialog(null); setReceipt(r); setReload((n) => n + 1);
  }

  async function collect(m: Exclude<PayMode, 'split'>) {
    if (paying) return;
    setPaying(true);
    setNotice(null);
    try {
      paid(await checkout([{ method: m, amount: total, reference: paymentRef(m, reference) }]));
    } catch (e) {
      setNotice({ tone: 'error', text: (e as ApiError).message });
    } finally {
      setPaying(false);
    }
  }

  async function checkout(payments: CheckoutPayload['payments']) {
    const body: CheckoutPayload = {
      customer_id: customer?.id,
      send_whatsapp: false, // sent from the receipt modal on demand
      source: 'pos',
      order_type: orderType,
      delivery_address: orderType === 'delivery' ? deliveryAddress.trim() : undefined,
      discount: appliedDiscount || undefined,
      items: lines.map((l) => ({
        product_id: l.product.id,
        ...(l.product.tracks_imei ? { imeis: l.imeis } : { quantity: l.quantity }),
        ...(l.price !== undefined ? { unit_price: l.price } : {}),
        ...(l.product.condition === 'used' ? { warranty_days: l.warrantyDays ?? 0 } : {}),
        ...(l.product.condition !== 'used' && l.product.is_spare_part && (l.warrantyDays ?? 0) > 0
          ? { warranty_days: l.warrantyDays, warranty_terms: (l.warrantyTerms ?? PART_TERMS).trim() || undefined } : {}),
      })),
      payments,
    };
    let result: CheckoutResult;
    try {
      result = await posApi.checkout(body);
    } catch (e) {
      const err = e as ApiError;
      if (err.code !== 'manager_override_required') throw err;
      // manual price / below cost: the manager approves on this screen, then the same sale goes through once
      const token = await new Promise<string | null>((resolve) => setOverrideAsk({ lines: (err.context?.lines ?? []) as OverrideLine[], resolve }));
      setOverrideAsk(null);
      if (!token) throw err;
      result = await posApi.checkout({ ...body, override_token: token });
    }
    refreshCash();
    return result;
  }

  // ---- quick scan: Enter in the search box (full barcode / IMEI, or the last 4+ digits of an IMEI / serial)
  async function scan(code: string) {
    const c = code.trim();
    if (!c) return;
    try {
      const r = await posApi.lookup(c);
      if (r.type === 'imei') { addImei(r.product.id, r.imei.imei, r.product); setSearch(''); return; }
      if (r.type === 'product') { add(r.product); setSearch(''); return; }
      setMatches({ ...r, code: c });
    } catch (e) {
      const err = e as ApiError;
      if (err.code !== 'product_not_found') setNotice({ tone: 'error', text: err.message });
    }
  }

  async function pickMatch(m: Matches['matches'][number]) {
    setMatches(null);
    try {
      const r = await posApi.lookup(m.imei);
      if (r.type === 'imei') { addImei(r.product.id, r.imei.imei, r.product); setSearch(''); }
    } catch (e) {
      setNotice({ tone: 'error', text: (e as ApiError).message });
    }
  }

  async function openLast() {
    try {
      setLast({ kind: 'details', sale: await posApi.lastSale() });
    } catch (e) {
      setNotice({ tone: 'error', text: (e as ApiError).message });
    }
  }

  // the server already returns only the section; filtering again keeps the previous list right while the next one loads
  const shown = useMemo(() => (section === 'used' ? products.filter((p) => p.condition === 'used')
    : section === 'parts' ? products.filter((p) => p.is_spare_part) : products), [products, section]);
  const hasUsed = useMemo(() => usedInBranch || products.some((p) => p.condition === 'used'), [usedInBranch, products]);
  // spare parts seen in the full list stay offered while another section is open (that list has no parts)
  const partsSeen = useRef(false);
  if (section === 'all' && products.some((p) => p.is_spare_part)) partsSeen.current = true;
  const hasParts = can('repairs.view') || partsSeen.current || products.some((p) => p.is_spare_part);
  const priceLine = dialog && typeof dialog === 'object' && 'price' in dialog ? lines.find((l) => l.product.id === dialog.price) : undefined;

  const imeiProduct = dialog && typeof dialog === 'object' && 'imei' in dialog ? (products.find((p) => p.id === dialog.imei) ?? lines.find((l) => l.product.id === dialog.imei)?.product) : undefined;

  return (
    <div className="app app--pos">
      <AppHeader tabs={false} title={tt("نقطة البيع")} back={<BackLink to="/apps" label={tt("رجوع للتطبيقات")} />} />

      <div className={`pos pos--${view}`}>
        {/* Part 1: products */}
        <section className="pos__products" aria-label={tt("المنتجات")}>
          <div className="pos__toolbar">
            <div className="pos__find">
              <Icon name="scan" size={24} stroke={2.2} />
              <input className="input" type="search" placeholder={tt("امسح الباركود، أو اكتب الاسم أو آخر أرقام IMEI")} value={search}
                onChange={(e) => setSearch(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); scan(search); } }}
                aria-label={tt("بحث عن منتج أو مسح باركود / IMEI")} enterKeyHint="search" />
            </div>
            <div className="pos__tools">
              {can('sales.view') && <button type="button" className="btn btn--secondary" onClick={openLast}><Icon name="receipt" size={19} />{tt("آخر فاتورة")}</button>}
              {can('cash.open_close') && cash && <button type="button" className="btn btn--secondary" onClick={() => setDialog('drawer')}><Icon name="drawer" size={19} />{tt("فتح الدرج")}</button>}
              {can('sales.hold') && <button type="button" className="btn btn--secondary" onClick={() => { refreshHolds(); setDialog('holds'); }} disabled={holds.length === 0}>
                <Icon name="pause" size={19} />{tt("المعلّقة")}{holds.length > 0 && <span className="pos__n">{holds.length}</span>}</button>}
            </div>
            {(hasUsed || hasParts || section !== 'all') && (
              <div className="pos__filter chips" role="radiogroup" aria-label={tt("القسم")}>
                <button type="button" role="radio" aria-checked={section === 'all'} className={`chip${section === 'all' ? ' is-on' : ''}`} onClick={() => setSection('all')}>{tt("الكل")}</button>
                {(hasUsed || section === 'used') && <button type="button" role="radio" aria-checked={section === 'used'} className={`chip${section === 'used' ? ' is-on' : ''}`} onClick={() => setSection('used')}><AppIcon id="used" size={24} />{tt("قسم المستعمل")}</button>}
                {(hasParts || section === 'parts') && <button type="button" role="radio" aria-checked={section === 'parts'} className={`chip${section === 'parts' ? ' is-on' : ''}`} onClick={() => setSection('parts')}><AppIcon id="repairs" size={24} />{tt("قطع الغيار")}</button>}
              </div>
            )}
          </div>
          {cash === null && can('cash.open_close') && (
            <div className="pos__cashbar">
              <span>{tt("الصندوق مغلق — مطلوب للمبيعات النقدية")}</span>
              <Button variant="secondary" className="btn--sm" onClick={() => setDialog('cash')}>{tt("فتح الصندوق")}</Button>
            </div>
          )}
          {loadError ? (
            <div className="pos__state">
              <Alert tone="error">{loadError.message}</Alert>
              <Button variant="secondary" onClick={() => setReload((n) => n + 1)}>{tt("إعادة المحاولة")}</Button>
            </div>
          ) : loading && shown.length === 0 ? (
            <p className="pos__state" aria-busy="true">{tt("جارٍ تحميل المنتجات…")}</p>
          ) : shown.length === 0 ? (
            <p className="pos__state">{section === 'used' ? <>{tt("لا توجد أجهزة مستعملة")}{search ? tt(" مطابقة") : ''}</>
              : search ? tt("لا توجد منتجات مطابقة") : tt("لا توجد منتجات بعد")}</p>
          ) : (
            <ProductGrid products={shown} inCart={inCart} money={money} onAdd={add} />
          )}
        </section>

        {/* Part 2: cart + checkout */}
        <div className="pos__cart">
          {notice && <div className="pos__notice"><Alert tone={notice.tone}>{notice.text}</Alert></div>}
          <CartPanel
            money={money} pieces={count > 0 ? pieces(count) : null} count={formatQty(count)} lines={lines} customer={customer} orderType={orderType} deliveryAddress={deliveryAddress}
            addressError={addressError} subtotal={subtotal} discount={appliedDiscount} total={total}
            canDiscount={can('sales.discount')}
            onCustomer={() => setDialog('customer')} onClearCustomer={() => setCustomer(null)}
            onOrderType={(t) => { setOrderType(t); setAddressError(undefined); }}
            onAddress={(v) => { setDeliveryAddress(v); setAddressError(undefined); }}
            onQty={setQty} onRemove={removeLine}
            onImei={(id) => setDialog({ imei: id })} onRemoveImei={removeImei}
            onPrice={(id) => setDialog({ price: id })} onWarranty={setLineWarranty} onTerms={setLineTerms} onTier={setLinePrice}
            onBack={() => setView('products')} onHold={hold} onDiscount={() => setDialog('discount')} onPay={openPay}
            method={method} onMethod={(m) => { setMethod(m); setReference(''); }} reference={reference} onReference={setReference} paying={paying}
          />
        </div>
      </div>

      {/* Phones: cart bar under the product grid (the cart has its own way back) */}
      {view === 'products' && (
        <nav className="pos__bar" aria-label={tt("عرض")}>
          <button type="button" className="pos__bar-btn" onClick={() => setView('cart')} aria-label={tt("عرض السلة، {0}، {1}", pieces(count), money.format(total))}>
            <span className="pos__bar-ic" aria-hidden="true">{CartIcon}{count > 0 && <span className="pos__bar-badge">{formatQty(count)}</span>}</span>
            <span className="pos__bar-tx"><b>{tt("عرض السلة")}</b><span>{pieces(count)}</span></span>
            <span className="pos__bar-go"><bdi>{money.format(total)}</bdi>{ChevronIcon}</span>
          </button>
        </nav>
      )}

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
        <CashOpenDialog money={money} onOpened={() => { refreshCash(); setDialog(null); setNotice({ tone: 'success', text: tt("تم فتح الصندوق.") }); }} onClose={() => setDialog(null)} />
      )}
      {priceLine && (
        <PriceDialog money={money} name={priceLine.product.name} listPrice={priceLine.product.price} current={priceLine.price}
          onApply={(v) => { setLinePrice(priceLine.product.id, v); setDialog(null); }} onClose={() => setDialog(null)} />
      )}
      {dialog === 'drawer' && (
        <DrawerDialog onDone={(m) => { setDialog(null); setNotice({ tone: 'success', text: m }); }} onClose={() => setDialog(null)} />
      )}
      {matches && <MatchesDialog code={matches.code} matches={matches.matches} onPick={pickMatch} onClose={() => setMatches(null)} />}
      {overrideAsk && (
        <OverrideDialog money={money} lines={overrideAsk.lines} onApproved={(t) => overrideAsk.resolve(t)} onClose={() => overrideAsk.resolve(null)} />
      )}
      {last?.kind === 'details' && (
        <SaleDetailsDialog row={last.sale} money={money} canPay={can('receipts.create')} canWhatsapp={can('sales.send_whatsapp')}
          canEdit={can('sales.update') && last.sale.status === 'completed'} canVoid={can('sales.void') && last.sale.status === 'completed'}
          onEdit={(sale) => setLast({ kind: 'edit', sale })} onVoid={(sale) => setLast({ kind: 'void', sale })}
          onChanged={() => refreshCash()} onClose={() => setLast(null)} />
      )}
      {last?.kind === 'edit' && <EditSaleDialog sale={last.sale} money={money} onClose={() => setLast(null)} onDone={() => { setLast(null); setReload((n) => n + 1); setNotice({ tone: 'success', text: tt("تم تعديل الفاتورة {0}.", last.sale.number) }); }} />}
      {last?.kind === 'void' && <VoidDialog sale={last.sale} money={money} onClose={() => setLast(null)} onDone={() => { setLast(null); setReload((n) => n + 1); refreshCash(); setNotice({ tone: 'success', text: tt("تم إلغاء الفاتورة {0}.", last.sale.number) }); }} />}
      {imeiProduct && (
        <ImeiDialog productId={imeiProduct.id} productName={imeiProduct.name} taken={lines.find((l) => l.product.id === imeiProduct.id)?.imeis ?? []}
          onAdd={(im) => addImei(imeiProduct.id, im)} onClose={() => setDialog(null)} />
      )}
      {dialog === 'pay' && (
        <PaymentDialog money={money} total={total} initial={method} customer={customer} canCredit={can('sales.credit')} cashOpen={!!cash}
          onOpenCash={() => setDialog('cash')} onSubmit={checkout} onClose={() => setDialog(null)}
          onPaid={paid} />
      )}
      {receipt && (
        <ReceiptDialog money={money} result={receipt} canWhatsapp={can('sales.send_whatsapp')}
          onClose={() => { setReceipt(null); setNotice(null); setView('products'); }} />
      )}
    </div>
  );
}
