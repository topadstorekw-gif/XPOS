import { useEffect, useState, type ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { newKey, type ApiError } from '../../api/client';
import { stocktakesApi } from '../../api/stocktakes';
import type { Money } from '../../auth/company';
import { can } from '../../auth/RequireAuth';
import { localName, tt } from '../../i18n';
import type { Page } from '../../types/sales';
import type { Stocktake, StocktakeDevice, StocktakeItem } from '../../types/stocktake';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { ConfirmDialog } from '../ui/ConfirmDialog';
import { DeviceList } from './DeviceList';
import { DeviceTraceDialog } from './DeviceTraceDialog';
import { fmtDiff, fmtQty } from './labels';
import { ListState } from './ListState';
import { usePaged } from './usePaged';

type Tab = 'diff' | 'missing' | 'unexpected' | 'uncounted';

/** Exactly what the approval will do, read from the server right before asking. */
interface Plan {
  data: Stocktake;
  items: number; plus: number; minus: number;
  devices: number;
  /** with «count the uncounted as zero» */
  zeroItems: number; zeroDevices: number;
  key: string;
}

async function every<T>(load: (page: number) => Promise<Page<T>>): Promise<T[]> {
  const out: T[] = [];
  for (let page = 1; ; page++) {
    const r = await load(page);
    out.push(...r.data);
    if (page >= r.meta.last_page || !r.data.length) return out;
  }
}

async function readPlan(id: number, zero: boolean): Promise<Plan> {
  const data = await stocktakesApi.show(id);
  const [diff, missing, uncounted] = await Promise.all([
    every((p) => stocktakesApi.items(id, { filter: 'diff' }, p, undefined, 200)),
    stocktakesApi.devices(id, { filter: 'missing' }, 1, undefined, 1),
    zero ? every((p) => stocktakesApi.items(id, { filter: 'uncounted' }, p, undefined, 200)) : Promise.resolve([] as StocktakeItem[]),
  ]);
  const fix = diff.filter((i) => !i.tracks_imei && i.difference);
  const gone = uncounted.filter((i) => i.expected_qty);
  const sum = (sign: 1 | -1) => fix.reduce((s, i) => s + Math.max(0, (i.difference ?? 0) * sign), 0);
  return {
    data, items: fix.length, plus: sum(1), minus: sum(-1),
    devices: Math.max(0, missing.meta.total - (data.totals?.reserved_missing ?? 0)),
    zeroItems: gone.filter((i) => !i.tracks_imei).length,
    zeroDevices: gone.filter((i) => i.tracks_imei).reduce((s, i) => s + (i.expected_qty ?? 0), 0),
    key: newKey(),
  };
}

/** Shortages and surpluses, for approvers: live while counting, to approve once sent, read-only after the approval. */
export function ReviewPanel({ data, money, rev, onChanged, onRecount }: {
  data: Stocktake; money: Money; rev: number;
  onChanged: (d: Stocktake | null, notice: string) => void; onRecount?: (item: StocktakeItem) => void;
}) {
  const [tab, setTab] = useState<Tab>('diff');
  const [input, setInput] = useState('');
  const [search, setSearch] = useState('');
  const [zero, setZero] = useState(false);
  const [notes, setNotes] = useState('');
  const [plan, setPlan] = useState<Plan | null>(null);
  const [planning, setPlanning] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [trace, setTrace] = useState<StocktakeDevice | null>(null);
  const [totals, setTotals] = useState<{ diff?: number; missing?: number }>({});
  useEffect(() => {
    const t = setTimeout(() => setSearch(input.trim()), 300);
    return () => clearTimeout(t);
  }, [input]);
  useEffect(() => {
    const ac = new AbortController();
    Promise.all([stocktakesApi.items(data.id, { filter: 'diff' }, 1, ac.signal, 1), stocktakesApi.devices(data.id, { filter: 'missing' }, 1, ac.signal, 1)])
      .then(([d, m]) => setTotals({ diff: d.meta.total, missing: m.meta.total })).catch(() => { /* the tabs show no number */ });
    return () => ac.abort();
  }, [data.id, rev]);

  const t = data.totals;
  const live = data.status === 'counting' || data.status === 'submitted';
  const open = data.status === 'submitted' && can('stocktake.approve');
  const uncounted = t?.uncounted ?? 0;
  const items = usePaged<StocktakeItem>(`${tab === 'uncounted' ? 'uncounted' : 'diff'}|${search}`, rev,
    (page, signal) => stocktakesApi.items(data.id, { filter: tab === 'uncounted' ? 'uncounted' : 'diff', search }, page, signal));

  async function ask() {
    setPlanning(true);
    setError(null);
    try {
      setPlan(await readPlan(data.id, zero && uncounted > 0));
    } catch (e) {
      setError((e as ApiError).message);
    } finally {
      setPlanning(false);
    }
  }

  async function approve(p: Plan) {
    const body = { uncounted_as_zero: zero && uncounted > 0, ...(notes.trim() ? { notes: notes.trim() } : {}) };
    const done = await stocktakesApi.approve(data.id, body, p.key);
    setPlan(null);
    onChanged(done, tt("تم اعتماد الجرد {0} وتعديل المخزون.", data.number));
  }

  const tabs: [Tab, string, number | undefined][] = [
    ['diff', tt("ناقص وزايد"), totals.diff], ['missing', tt("أجهزة مفقودة"), totals.missing],
    ['unexpected', tt("أجهزة غير متوقعة"), data.progress.unexpected], ['uncounted', tt("غير معدود"), t?.uncounted],
  ];

  return (
    <>
      {t && (
        <section className="stk__cards" aria-label={tt("ملخص الجرد")}>
          <Card tone="short" label={tt("ناقص")} value={fmtQty(t.missing_qty)} cost={t.missing_cost != null ? money.format(Math.abs(t.missing_cost)) : undefined} />
          <Card tone="extra" label={tt("زايد")} value={fmtQty(t.extra_qty)} cost={t.extra_cost != null ? money.format(Math.abs(t.extra_cost)) : undefined} />
          <Card label={tt("منتجات لم تُعدّ")} value={fmtQty(t.uncounted)} />
          {t.net_cost != null && <Card label={tt("صافي القيمة")} value={money.format(t.net_cost)} money />}
        </section>
      )}
      {!!t?.moved && live && (
        <Alert tone="warning" title={tt("منتجات تحرّك مخزونها أثناء العدّ: {0}", t.moved)}>{tt("بيع أو نقل أو شراء حصل بين أول وآخر عدّ لها، فقد لا يكون الفرق دقيقاً. أعد عدّها قبل الاعتماد.")}</Alert>
      )}
      {!!t?.reserved_missing && live && (
        <Alert tone="warning">{tt("أجهزة محجوزة لطلبات التطبيق ولم تُمسح: {0}. لن تتغيّر عند الاعتماد.", t.reserved_missing)}</Alert>
      )}

      <div className="stk__tools">
        <div className="chips" role="tablist" aria-label={tt("نتيجة الجرد")}>
          {tabs.map(([k, l, n]) => (
            <button key={k} type="button" role="tab" aria-selected={tab === k} className={`chip${tab === k ? ' is-on' : ''}`} onClick={() => setTab(k)}><bdi>{l}{n !== undefined ? ` (${n})` : ''}</bdi></button>
          ))}
        </div>
        <input className="input" type="search" value={input} onChange={(e) => setInput(e.target.value)} autoComplete="off" enterKeyHint="search"
          placeholder={tt("ابحث باسم المنتج أو الباركود أو IMEI")} aria-label={tt("بحث في نتيجة الجرد")}
          onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); setSearch(e.currentTarget.value.trim()); } }} />
      </div>

      {tab === 'missing' ? (
        <DeviceList id={data.id} filter="missing" search={search} rev={rev} money={money} empty={tt("لا توجد أجهزة مفقودة.")} />
      ) : tab === 'unexpected' ? (
        <>
          {data.progress.unexpected > 0 && live && <p className="muted">{tt("لا يغيّر الاعتماد هذه الأجهزة: عالج كل جهاز بعملية شراء أو مرتجع أو نقل.")}</p>}
          <DeviceList id={data.id} filter="unexpected" search={search} rev={rev} money={money} empty={tt("لا توجد أجهزة غير متوقعة.")}
            actions={(d) => <DeviceActions device={d} onTrace={() => setTrace(d)} />} />
        </>
      ) : (
        <ListState list={items} empty={search ? tt("لا توجد منتجات مطابقة.") : tab === 'uncounted' ? tt("كل المنتجات معدودة.") : tt("لا يوجد ناقص ولا زايد.")}>
          {(rows) => (
            <ul className="stk__rows">
              {rows.map((i) => (tab === 'uncounted'
                ? <ItemLine key={i.id} item={i} side={<span className="stk__calc"><small>{tt("في النظام")}</small><b>{fmtQty(i.expected_qty)}</b></span>} />
                : <DiffLine key={i.id} item={i} money={money} onRecount={onRecount && live ? () => onRecount(i) : undefined} />))}
            </ul>
          )}
        </ListState>
      )}

      {open && (
        <section className="stk__approve" aria-label={tt("اعتماد الجرد")}>
          <h2>{tt("اعتماد الجرد")}</h2>
          {uncounted > 0 && (
            <label className={`stk__zero${zero ? ' is-on' : ''}`}>
              <input type="checkbox" checked={zero} onChange={(e) => setZero(e.target.checked)} />
              <span><b>{tt("اعتبر غير المعدود صفراً")}</b>
                <small>{zero ? tt("انتبه: {0} منتج لم يُعدّ ستصبح كميته صفراً وتُسجَّل أجهزته مفقودة.", uncounted) : tt("{0} منتج لم يُعدّ: يبقى مخزونه كما هو.", uncounted)}</small></span>
            </label>
          )}
          <div className="field">
            <label className="field__label" htmlFor="stk_notes">{tt("ملاحظات الاعتماد")}<span className="field__opt">{tt("(اختياري)")}</span></label>
            <input id="stk_notes" className="input" value={notes} maxLength={500} onChange={(e) => setNotes(e.target.value)} autoComplete="off" />
          </div>
          {error && <Alert tone="error">{error}</Alert>}
          <Button block className="btn--lg" loading={planning} loadingText={tt("جارٍ حساب الفروقات…")} onClick={() => void ask()}>{tt("اعتماد وتعديل المخزون")}</Button>
        </section>
      )}

      {plan && (
        <ConfirmDialog title={tt("اعتماد الجرد {0}", data.number)} message={<PlanText plan={plan} zero={zero && uncounted > 0} />}
          confirmLabel={tt("نعم، اعتمد الجرد")} busyLabel={tt("جارٍ الاعتماد…")} onConfirm={() => approve(plan)}
          onCancel={() => { setPlan(null); onChanged(null, ''); }} />
      )}
      {trace && <DeviceTraceDialog code={trace.imei || trace.code} stocktake={data.number} onClose={() => setTrace(null)}
        onRestored={() => { setTrace(null); onChanged(null, tt("أُعيد الجهاز {0} للمخزون.", trace.imei || trace.code)); }} />}
    </>
  );
}

function Card({ label, value, cost, tone, money }: { label: string; value: string; cost?: string; tone?: 'short' | 'extra'; money?: boolean }) {
  return <div className={`stk__card${tone ? ` stk__card--${tone}` : ''}${money ? ' stk__card--money' : ''}`}><span>{label}</span><b>{value}</b>{cost && <small>{cost}</small>}</div>;
}

function ItemLine({ item, side, children }: { item: StocktakeItem; side: ReactNode; children?: ReactNode }) {
  const name = localName(item.product);
  return (
    <li className="stk__row">
      <span className="stk__img" aria-hidden="true">{item.product.image ? <img src={item.product.image} alt="" loading="lazy" /> : name.slice(0, 1)}</span>
      <div className="stk__info">
        <b><bdi>{name}</bdi></b>
        {(item.product.barcode || item.product.sku) && <small className="mono"><bdi dir="ltr">{item.product.barcode || item.product.sku}</bdi></small>}
        {children}
      </div>
      {side}
    </li>
  );
}

function DiffLine({ item, money, onRecount }: { item: StocktakeItem; money: Money; onRecount?: () => void }) {
  const diff = item.difference ?? 0;
  return (
    <ItemLine item={item} side={(
      <span className={`stk__diff ${diff < 0 ? 'is-short' : diff > 0 ? 'is-extra' : ''}`}><b>{fmtDiff(diff)}</b>
        {item.value != null && <small>{money.format(Math.abs(item.value))}</small>}</span>
    )}>
      <small>{item.tracks_imei ? tt("الأجهزة: ممسوح {0} · مفقود {1}", fmtQty(item.scanned_devices), fmtQty(Math.abs(diff)))
        : tt("في النظام {0} · المعدود {1}", fmtQty(item.system_qty ?? item.expected_qty), fmtQty(item.counted_qty))}</small>
      {item.moved && (
        <div className="stk__moved">
          <span className="badge badge--wait">{tt("تحرّك مخزونه أثناء العدّ")}</span>
          {onRecount && <button type="button" className="link-btn" onClick={onRecount}>{tt("إعادة العدّ")}</button>}
        </div>
      )}
    </ItemLine>
  );
}

/** What to do about a device the system does not expect here (only the pages this user may open). */
function DeviceActions({ device, onTrace }: { device: StocktakeDevice; onTrace: () => void }) {
  const go = (to: string, label: string) => <Link key={to} to={to} className="btn btn--secondary btn--sm">{label}</Link>;
  const links: ReactNode[] = [];
  if (device.reason === 'unknown') {
    if (can('purchases.create')) links.push(go('/purchases/new', tt("فاتورة شراء")));
    if (can('used.create') && can('used.view')) links.push(go('/used', tt("شراء مستعمل")));
  }
  if (device.reason === 'sold' && can('returns.sales') && can('returns.view')) links.push(go('/returns', tt("مرتجع مبيعات")));
  if (device.reason === 'other_branch' && can('transfers.create') && can('branches.view')) links.push(go('/branches', tt("نقل مخزون")));
  if (device.reason !== 'unknown' && can('imei.view')) links.push(<button key="trace" type="button" className="btn btn--secondary btn--sm" onClick={onTrace}>{tt("حركة الجهاز")}</button>);
  return links.length ? <>{links}</> : null;
}

function PlanText({ plan, zero }: { plan: Plan; zero: boolean }) {
  const { data, items, plus, minus, devices, zeroItems, zeroDevices } = plan;
  const t = data.totals;
  const nothing = !items && !devices && !(zero && (zeroItems || zeroDevices));
  return (
    <div className="stk__plan">
      {nothing ? <p>{tt("لا توجد فروقات: يُغلق الجرد بدون أي تغيير على المخزون.")}</p> : (
        <>
          <p>{tt("سيتغيّر المخزون الآن في {0}:", data.branch.name)}</p>
          <ul>
            {items > 0 && <li><b>{tt("{0} منتج تُصحَّح كميته", fmtQty(items))}</b> <bdi dir="ltr">({[plus && fmtDiff(plus), minus && fmtDiff(-minus)].filter(Boolean).join(' / ')})</bdi></li>}
            {devices > 0 && <li><b>{tt("{0} جهاز يُسجَّل «مفقود في الجرد» ويُخصم من المخزون", fmtQty(devices))}</b></li>}
            {zero && zeroItems > 0 && <li className="is-danger"><b>{tt("{0} منتج غير معدود تصبح كميته صفراً", fmtQty(zeroItems))}</b></li>}
            {zero && zeroDevices > 0 && <li className="is-danger"><b>{tt("حتى {0} جهاز من منتجات لم يُمسح منها شيء تُسجَّل مفقودة (المحجوز منها لا يتغيّر)", fmtQty(zeroDevices))}</b></li>}
          </ul>
        </>
      )}
      {(!!t?.uncounted && !zero || !!t?.reserved_missing || data.progress.unexpected > 0) && (
        <>
          <p>{tt("لن يتغيّر:")}</p>
          <ul>
            {!!t?.uncounted && !zero && <li>{tt("{0} منتج غير معدود", fmtQty(t.uncounted))}</li>}
            {!!t?.reserved_missing && <li>{tt("{0} جهاز محجوز لطلب تطبيق", fmtQty(t.reserved_missing))}</li>}
            {data.progress.unexpected > 0 && <li>{tt("{0} جهاز غير متوقع (عالجه بشراء أو مرتجع أو نقل)", fmtQty(data.progress.unexpected))}</li>}
          </ul>
        </>
      )}
      {!!t?.moved && <p className="stk__warn">{tt("{0} منتج تحرّك مخزونه أثناء العدّ: الأفضل إعادة عدّه أولاً.", fmtQty(t.moved))}</p>}
    </div>
  );
}
