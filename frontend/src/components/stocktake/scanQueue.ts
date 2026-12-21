import { useMemo, useSyncExternalStore } from 'react';
import { ApiError, newKey } from '../../api/client';
import { stocktakesApi } from '../../api/stocktakes';
import { getSession } from '../../auth/session';
import { localName, tt } from '../../i18n';
import type { StocktakeDevice, StocktakeItem, StocktakeProgress, StocktakeScan } from '../../types/stocktake';
import { REASON } from './labels';

/** One step of the count, in the order the clerk did it. */
type Op =
  | { kind: 'scan'; code: string; quantity: number; itemId?: number; name?: string } // itemId: «+» on a row = one more scan of its barcode
  | { kind: 'less'; itemId: number; name: string; find: string; quantity: number; undo?: boolean; value?: number | null } // value: the total it sends, fixed at the first try
  | { kind: 'total'; itemId: number; name: string; value: number | null; relative?: boolean } // relative: «+» written as a total, not a fresh count
  | { kind: 'remove'; deviceId: number; name: string };
type Less = Extract<Op, { kind: 'less' }>;
/** at: when the clerk did it, by the server's clock. A step sent later (no connection) is compared with the stock of that moment. */
export interface QueuedOp { key: string; op: Op; tried: boolean; at?: string }

export interface LastScan {
  id: string;
  tone: 'ok' | 'again' | 'bad' | 'info';
  label: string;
  title: string;
  text: string;
  /** counted product: the strip shows its live total (items[itemId]) */
  itemId?: number;
  added?: number;
  undo?: Op;
}
export interface RejectedScan { key: string; code: string; message: string }

export interface QueueState {
  ops: QueuedOp[];
  sending: boolean;
  /** the first step could not be sent (no connection…): everything after it waits, nothing is lost */
  stuck: string | null;
  last: LastScan | null;
  rejected: RejectedScan[];
  /** newest version of every item seen on this device */
  items: Record<number, StocktakeItem>;
  progress: StocktakeProgress | null;
  /** +1 when a device row was added or taken back */
  devRev: number;
  /** +1 when the server says the count is no longer open (sent / cancelled from another device) */
  conflict: number;
}

const TIMEOUT = 20_000;
const RETRY = [3_000, 6_000, 12_000, 30_000];
/** Not an answer about this scan: the same step (same key) is sent again. */
const temporary = (e: ApiError) => !e.status || e.status >= 500 || [401, 408, 423, 429].includes(e.status) || e.code === 'request_in_progress';

/**
 * Sends the steps of one count strictly one by one, each scan with its own Idempotency-Key, so typing the next code never waits
 * for the previous answer. Steps not sent yet are kept on the device (reload, app closed) and resumed.
 */
class ScanQueue {
  private state: QueueState = { ops: [], sending: false, stuck: null, last: null, rejected: [], items: {}, progress: null, devRev: 0, conflict: 0 };
  private listeners = new Set<() => void>();
  private touched = new Map<number, number>();
  private lastAt = 0;
  private clock = 0; // the server's clock minus this device's: a phone with a wrong time still writes the right one
  private running = false;
  private fails = 0;
  private timer: ReturnType<typeof setTimeout> | undefined;

  constructor(private readonly id: number, private readonly user: number, private readonly store: string) {
    try { this.state.ops = JSON.parse(localStorage.getItem(store) ?? '[]') as QueuedOp[]; } catch { /* nothing kept */ }
    window.addEventListener('online', () => this.retry());
    if (this.state.ops.length) this.timer = setTimeout(() => this.retry(), 0);
  }

  subscribe = (fn: () => void) => { this.listeners.add(fn); return () => { this.listeners.delete(fn); }; };
  snapshot = () => this.state;

  private set(patch: Partial<QueueState>) {
    this.state = { ...this.state, ...patch };
    if (patch.ops) {
      try {
        if (patch.ops.length) localStorage.setItem(this.store, JSON.stringify(patch.ops)); else localStorage.removeItem(this.store);
      } catch { /* private mode: kept in memory only */ }
    }
    this.listeners.forEach((fn) => fn());
  }

  scan(code: string) { this.push({ kind: 'scan', code, quantity: 1 }); }

  /** «+»: the same as scanning its barcode once more, so two clerks counting one product never overwrite each other */
  more(item: StocktakeItem) {
    const code = item.product.barcode || item.product.sku;
    const name = localName(item.product);
    if (!code) return this.push({ kind: 'total', itemId: item.id, name, value: (this.shown(item) ?? 0) + 1, relative: true });
    const tail = this.tail();
    if (tail?.op.kind === 'scan' && tail.op.itemId === item.id) return this.bump(tail, 1);
    this.push({ kind: 'scan', code, quantity: 1, itemId: item.id, name });
  }

  less(item: StocktakeItem) {
    const tail = this.tail();
    if (tail?.op.kind === 'less' && tail.op.itemId === item.id && !tail.op.undo) return this.bump(tail, 1);
    this.push({ kind: 'less', itemId: item.id, name: localName(item.product), find: findOf(item), quantity: 1 });
  }

  total(item: StocktakeItem, value: number | null) { this.push({ kind: 'total', itemId: item.id, name: localName(item.product), value }); }
  remove(d: StocktakeDevice) { this.push({ kind: 'remove', deviceId: d.id, name: d.product?.name ?? d.code }); }

  undo() {
    const op = this.state.last?.undo;
    if (!op) return;
    this.set({ last: { ...this.state.last!, undo: undefined } });
    this.push(op);
  }

  /** What the row shows: the server's figure with the steps still waiting on top of it. */
  shown(item: StocktakeItem): number | null {
    let v = (this.state.items[item.id] ?? item).counted_qty;
    for (const { op } of this.state.ops) {
      if (op.kind === 'remove' || op.itemId !== item.id) continue;
      if (op.kind === 'total') v = op.value;
      else if (op.kind === 'scan') v = (v ?? 0) + op.quantity;
      else v = op.value !== undefined ? op.value : lessOf(v, op.quantity, op.undo);
    }
    return v;
  }

  waitingFor(itemId: number) { return this.state.ops.some(({ op }) => op.kind !== 'remove' && op.itemId === itemId); }

  /** Items of a list answer asked at `since`: a step finished after that is newer than the list. */
  learn(items: StocktakeItem[], since: number) {
    const next = { ...this.state.items };
    for (const i of items) if ((this.touched.get(i.id) ?? 0) <= since) next[i.id] = i;
    this.set({ items: next });
  }

  learnClock(serverTime: string) { const t = Date.parse(serverTime); if (t) this.clock = t - Date.now(); }
  learnProgress(progress: StocktakeProgress, since: number) { if (!this.state.ops.length && this.lastAt <= since) this.set({ progress }); }

  retry = () => { clearTimeout(this.timer); void this.pump(); };
  discard(key: string) {
    if (this.state.sending && this.state.ops[0]?.key === key) return; // already on its way
    this.set({ ops: this.state.ops.filter((o) => o.key !== key) });
    this.retry();
  }
  dismiss(key?: string) { this.set({ rejected: key ? this.state.rejected.filter((r) => r.key !== key) : [] }); }

  private push(op: Op) {
    this.set({ ops: [...this.state.ops, { key: newKey(), op, tried: false, at: new Date(Date.now() + this.clock).toISOString() }] });
    if (!this.state.stuck) void this.pump(); // stuck: its own retry sends it, in order
  }
  /** the last step while it has not been sent: a second tap on + / − joins it */
  private tail() { const t = this.state.ops[this.state.ops.length - 1]; return t && !t.tried ? t : undefined; }
  private bump(t: QueuedOp, by: number) {
    this.set({ ops: this.state.ops.map((o) => (o.key === t.key && (o.op.kind === 'scan' || o.op.kind === 'less') ? { ...o, op: { ...o.op, quantity: o.op.quantity + by } } : o)) });
  }

  private async pump() {
    if (this.running) return;
    this.running = true;
    while (this.state.ops.length && getSession()?.user.id === this.user) { // signed out / another user: kept for its owner
      const cur = { ...this.state.ops[0], tried: true };
      this.set({ ops: [cur, ...this.state.ops.slice(1)], sending: true });
      const ac = new AbortController();
      const limit = setTimeout(() => ac.abort(), TIMEOUT);
      try {
        await this.send(cur, ac.signal);
      } catch (e) {
        const err = e as ApiError;
        if (temporary(err)) {
          const wait = err.status === 429 ? RETRY[3] : RETRY[Math.min(this.fails++, RETRY.length - 1)];
          this.set({ sending: false, stuck: err.name === 'AbortError' ? tt("الاتصال بطيء ولم يصل رد من الخادم") : err.message });
          clearTimeout(this.timer);
          this.timer = setTimeout(this.retry, wait);
          break;
        }
        if (cur.op.kind === 'remove' && (err.status === 404 || err.code === 'stocktake_not_scanned')) this.gone(cur); // taken back already (its answer was lost)
        else this.refuse(cur, err);
      } finally {
        clearTimeout(limit);
      }
      this.fails = 0;
      if (this.state.stuck) this.set({ stuck: null });
    }
    this.running = false;
    this.set(this.state.ops.length ? { sending: false } : { sending: false, stuck: null });
  }

  private rest = () => this.state.ops.slice(1);

  private async send({ key, op, at }: QueuedOp, signal: AbortSignal) {
    if (op.kind === 'scan') {
      const r = await stocktakesApi.scan(this.id, { code: op.code, quantity: op.quantity, counted_at: at }, key, signal);
      const items = r.item ? this.keep(r.item) : this.state.items;
      this.set({ ops: this.rest(), items, progress: r.progress ?? this.state.progress, last: describe(key, op, r),
        devRev: this.state.devRev + (r.device ? 1 : 0) });
      this.lastAt = Date.now();
      return;
    }
    if (op.kind === 'remove') {
      const r = await stocktakesApi.removeDevice(this.id, op.deviceId, signal);
      this.set({
        ops: this.rest(), items: r.item ? this.keep(r.item) : this.state.items, progress: r.progress, devRev: this.state.devRev + 1,
        last: undoneScan(key, op.name),
      });
      this.lastAt = Date.now();
      return;
    }
    const value = op.value !== undefined ? op.value : await this.lowered(key, op as Less, signal);
    const relative = op.kind === 'less' || op.relative; // the running count goes on: the server keeps what it is compared with
    const r = await stocktakesApi.setCount(this.id, op.itemId, { counted_qty: value, relative, counted_at: at }, signal);
    const { last } = this.state;
    this.set({
      ops: this.rest(), items: r.item ? this.keep(r.item) : this.state.items, progress: r.progress,
      // a new total by hand: taking the last scan back would no longer be right
      last: op.kind === 'less' && op.undo ? undoneScan(key, op.name, op.itemId)
        : last?.itemId !== op.itemId ? last : value === null ? null : { ...last, undo: undefined, added: undefined },
    });
    this.lastAt = Date.now();
  }

  /**
   * «−» sends a total, so it starts from the server's figure of this moment (another clerk may have added to it, or the page was
   * reloaded), and keeps that total: sent again after a lost answer, it must not lower the count twice.
   */
  private async lowered(key: string, op: Less, signal: AbortSignal) {
    const { data } = await stocktakesApi.items(this.id, { filter: 'all', search: op.find }, 1, signal, 200);
    const item = data.find((i) => i.id === op.itemId);
    if (!item) throw new ApiError(tt("لا توجد منتجات مطابقة."), 404, 'not_found');
    const value = lessOf(item.counted_qty, op.quantity, op.undo);
    this.set({ ops: this.state.ops.map((o) => (o.key === key ? { ...o, op: { ...op, value } } : o)) });
    return value;
  }

  private keep(item: StocktakeItem) { this.touched.set(item.id, Date.now()); return { ...this.state.items, [item.id]: item }; }

  private gone({ key, op }: QueuedOp) {
    this.set({ ops: this.rest(), last: undoneScan(key, (op as { name: string }).name), devRev: this.state.devRev + 1, conflict: this.state.conflict + 1 });
  }

  private refuse({ key, op }: QueuedOp, err: ApiError) {
    const code = op.kind === 'scan' ? op.code : op.name;
    this.set({
      ops: this.rest(),
      last: { id: key, tone: 'bad', label: tt("لم يُقبل"), title: op.kind === 'scan' ? op.name ?? op.code : op.name, text: err.message },
      rejected: [{ key, code, message: err.message }, ...this.state.rejected].slice(0, 20),
      conflict: this.state.conflict + (err.status === 409 || err.status === 404 ? 1 : 0),
    });
  }
}

const findOf = (item: StocktakeItem) => (item.product.barcode || item.product.sku || item.product.name).slice(0, 100);
const undoneScan = (id: string, title: string, itemId?: number): LastScan => ({ id, tone: 'info', label: tt("تراجعت عن المسح"), title, text: '', itemId });

/** Undoing the only scan of a product puts it back to «not counted»; lowering a count by hand stops at zero. */
function lessOf(v: number | null, by: number, undo?: boolean): number | null {
  const n = Math.round(((v ?? 0) - by) * 1000) / 1000;
  return n > 0 ? n : undo ? null : 0;
}

function describe(key: string, op: Extract<Op, { kind: 'scan' }>, r: StocktakeScan): LastScan {
  const { item, device } = r;
  const title = item ? localName(item.product) : device?.product?.name ?? '';
  const code = device?.code ?? op.code;
  const text = r.message ?? '';
  switch (r.kind) {
    case 'product':
      return { id: key, tone: 'ok', label: tt("تم العدّ"), title, text: '', itemId: item?.id, added: op.quantity,
        undo: item ? { kind: 'less', itemId: item.id, name: title, find: findOf(item), quantity: op.quantity, undo: true } : undefined };
    case 'device':
      return { id: key, tone: 'ok', label: tt("تم العدّ"), title, text: code, itemId: item?.id,
        undo: device ? { kind: 'remove', deviceId: device.id, name: title || code } : undefined };
    case 'already':
      return { id: key, tone: 'again', label: tt("ممسوح من قبل"), title: title || code, text: title ? code : text, itemId: item?.id };
    default:
      return { id: key, tone: 'bad', label: tt("جهاز غير متوقع"), title: title || code,
        text: [device?.reason_label || (device?.reason && REASON[device.reason][0]) || text, title && code].filter(Boolean).join(' · '),
        undo: device ? { kind: 'remove', deviceId: device.id, name: title || code } : undefined };
  }
}

const queues = new Map<string, ScanQueue>();

/** One queue per user and stocktake: leaving the page and coming back finds the same one, still sending. */
export function useScanQueue(id: number): [ScanQueue, QueueState] {
  const queue = useMemo(() => {
    const user = getSession()?.user.id ?? 0;
    const store = `xpos.stocktake.${user}.${id}`;
    if (!queues.has(store)) queues.set(store, new ScanQueue(id, user, store));
    return queues.get(store)!;
  }, [id]);
  return [queue, useSyncExternalStore(queue.subscribe, queue.snapshot)];
}
export type { ScanQueue };
