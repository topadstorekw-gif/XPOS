import { useCallback, useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import type { ApiError } from '../api/client';
import { customersApi } from '../api/customers';
import { useMoney, type Money } from '../auth/company';
import { can } from '../auth/RequireAuth';
import { getSession } from '../auth/session';
import { CollectDialog } from '../components/customers/CollectDialog';
import { CustomerFormDialog } from '../components/customers/CustomerFormDialog';
import { AppHeader } from '../components/layout/AppHeader';
import { InvoicePreviewDialog } from '../components/sales/InvoicePreviewDialog';
import { SOURCE_LABELS, StatusBadge } from '../components/sales/StatusBadge';
import { WhatsappDialog } from '../components/sales/WhatsappDialog';
import { Alert } from '../components/ui/Alert';
import type { CustomerDevice, CustomerInvoice, CustomerProduct, CustomerProfile, CustomerRecord, CustomerReturn, Statement } from '../types/customers';
import type { InvoiceFormat } from '../types/pos';
import type { Page, SaleRow } from '../types/sales';
import { isoDate, printHtml } from '../utils/print';
import { serialOnly } from '../lib/deviceCodes';
import { waLink } from '../utils/phone';
import { fmtDay } from './CustomersPage';
import { tt } from '../i18n';

type Section = 'invoices' | 'products' | 'returns' | 'statement';
const fmtDT = (s: string | null) => (s ? new Date(s).toLocaleString('en-GB', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false }) : '—');

const LEDGER: Record<string, string> = {
  sale: tt("فاتورة بيع"), sale_payment: tt("دفعة مع الفاتورة"), receipt: tt("سند قبض"), sale_void: tt("مرتجع / إلغاء فاتورة"), sale_edit: tt("تعديل فاتورة"),
};

function asSaleRow(i: CustomerInvoice, c: CustomerRecord): SaleRow {
  return { ...i, order_type: 'in_store', customer: { id: c.id, name: c.name, phone: c.phone } };
}

export function CustomerProfilePage() {
  const id = Number(useParams().id);
  const money = useMoney();
  const [profile, setProfile] = useState<CustomerProfile | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [section, setSection] = useState<Section>('invoices');
  const [modal, setModal] = useState<'edit' | 'collect' | null>(null);
  const [tick, setTick] = useState(0);

  const load = useCallback(() => {
    customersApi.profile(id).then(setProfile).catch((e) => setError((e as ApiError).message));
  }, [id]);
  useEffect(load, [load, tick]);

  const c = profile?.customer;
  const st = profile?.stats;
  const reminder = c && st ? tt("مرحباً {0}، نود تذكيركم بأن الرصيد المستحق على حسابكم هو {1}. شكراً لتعاملكم معنا.", c.name, money.format(st.balance).replace(/[\u2066\u2069]/g, '')) : '';

  return (
    <div className="app">
      <AppHeader title={tt("ملف العميل")} back={<Link to="/customers" className="appbar__back" aria-label={tt("رجوع للعملاء")}>→</Link>} />
      <main className="sales">
        {error && <Alert tone="error">{error}</Alert>}
        {notice && <Alert tone="success">{notice}</Alert>}
        {!c || !st ? (!error && <p className="preview__loading">{tt("جارٍ تحميل ملف العميل…")}</p>) : (
          <>
            <section className="pcard2">
              <div className="pcard2__head">
                <div>
                  <h1 className="pcard2__name">{c.name}</h1>
                  <p className="muted">{tt("مسجل في:")} {c.branch?.name ?? '—'} {tt("· منذ")} <span dir="ltr">{fmtDay(c.created_at)}</span></p>
                </div>
                <div className="pcard2__acts">
                  {c.phone && <a className="btn btn--secondary btn--sm" href={`tel:${c.phone}`}>{tt("اتصال")}</a>}
                  {c.phone && <a className="btn btn--secondary btn--sm sact__wa" href={waLink(c.phone, st.balance > 0 ? reminder : undefined)} target="_blank" rel="noreferrer">
                    {st.balance > 0 ? tt("تذكير بالمستحق (واتساب)") : tt("واتساب")}</a>}
                  {can('customers.manage') && <button type="button" className="btn btn--secondary btn--sm" onClick={() => setModal('edit')}>{tt("تعديل البيانات")}</button>}
                </div>
              </div>

              <div className="pcard2__grid">
                <dl className="pinfo">
                  <div><dt>{tt("الجوال")}</dt><dd dir="ltr">{c.phone ?? '—'}</dd></div>
                  <div><dt>{tt("الهاتف")}</dt><dd dir="ltr">{c.phone_alt ?? '—'}</dd></div>
                  <div><dt>{tt("البريد الإلكتروني")}</dt><dd dir="ltr">{c.email ?? '—'}</dd></div>
                  <div><dt>{tt("العنوان")}</dt><dd>{c.address ?? '—'}</dd></div>
                  <div><dt>{tt("الحد الائتماني")}</dt><dd>{c.credit_limit != null ? money.format(c.credit_limit) : tt("بدون حد")}</dd></div>
                  <div><dt>{tt("آخر شراء")}</dt><dd dir="ltr">{fmtDay(st.last_purchase_at)}</dd></div>
                </dl>

                <div className="pdue">
                  <span>{tt("المبلغ المستحق الحالي")}</span>
                  <b className={st.balance > 0 ? 'due' : ''}>{money.format(st.balance)}</b>
                  {st.overdue && <span className="badge badge--unpaid">{tt("متأخر")}</span>}
                  {can('receipts.create') && (
                    <button type="button" className="btn btn--primary btn--lg" disabled={st.balance <= 0} onClick={() => setModal('collect')}>{tt("تسجيل دفعة / تحصيل")}</button>
                  )}
                </div>
              </div>

              <div className="pstats">
                <div><span>{tt("إجمالي المشتريات")}</span><b>{money.format(st.total_purchases)}</b><small>{st.invoices} {tt("فاتورة")}</small></div>
                <div><span>{tt("إجمالي المدفوع")}</span><b>{money.format(st.total_paid)}</b><small>{tt("منها تحصيلات")} {money.format(st.receipts_total)}</small></div>
                <div><span>{tt("إجمالي المرتجعات")}</span><b>{money.format(st.total_returns)}</b><small>{st.returns} {tt("مرتجع")}</small></div>
                <div><span>{tt("فواتير مفتوحة")}</span><b>{st.open_invoices}</b><small>{st.devices} {tt("جهاز IMEI")}</small></div>
              </div>

              {c.notes && (
                <div className="pnotes"><b>{tt("ملاحظات داخلية")}</b><p>{c.notes}</p></div>
              )}
            </section>

            <nav className="ptabs" role="tablist" aria-label={tt("أقسام ملف العميل")}>
              {([['invoices', tt("سجل المشتريات")], ['products', tt("المنتجات والأجهزة")], ['returns', tt("المرتجعات")], ...(can('customers.statement') ? [['statement', tt("كشف الحساب")]] : [])] as [Section, string][]).map(([k, l]) => (
                <button key={k} type="button" role="tab" aria-selected={section === k} className="ptab" onClick={() => setSection(k)}>{l}</button>
              ))}
            </nav>

            {section === 'invoices' && <InvoicesSection customer={c} money={money} key={`i${tick}`} />}
            {section === 'products' && <ProductsSection id={c.id} money={money} />}
            {section === 'returns' && <ReturnsSection id={c.id} money={money} />}
            {section === 'statement' && <StatementSection customer={c} money={money} key={`s${tick}`} />}
          </>
        )}
      </main>

      {modal === 'edit' && c && <CustomerFormDialog customer={c} onClose={() => setModal(null)} onSaved={() => { setModal(null); setNotice(tt("تم حفظ بيانات العميل.")); setTick((t) => t + 1); }} />}
      {modal === 'collect' && c && st && (
        <CollectDialog customerId={c.id} name={c.name} balance={st.balance} money={money} onClose={() => setModal(null)}
          onDone={(m) => { setModal(null); setNotice(m); setTick((t) => t + 1); }} />
      )}
    </div>
  );
}

/* ------------------------------------------------------------------ purchases */
function InvoicesSection({ customer, money }: { customer: CustomerRecord; money: Money }) {
  const [page, setPage] = useState(1);
  const [data, setData] = useState<Page<CustomerInvoice> | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [modal, setModal] = useState<{ kind: 'view'; row: SaleRow; format: InvoiceFormat } | { kind: 'wa'; row: SaleRow } | null>(null);
  const me = getSession();
  const isCashier = me?.role.slug === 'cashier';
  const canWa = can('sales.send_whatsapp');

  useEffect(() => { customersApi.invoices(customer.id, page).then(setData).catch((e) => setError((e as ApiError).message)); }, [customer.id, page]);

  const acts = (i: CustomerInvoice) => {
    if (isCashier && i.user_id !== me?.user.id) return <span className="muted">—</span>;
    const row = asSaleRow(i, customer);
    return (
      <div className="sact">
        {canWa && <button type="button" className="btn btn--secondary btn--sm sact__wa" onClick={() => setModal({ kind: 'wa', row })}>{tt("واتساب")}</button>}
        <button type="button" className="btn btn--secondary btn--sm" onClick={() => setModal({ kind: 'view', row, format: '80mm' })}>{tt("طباعة 80mm")}</button>
        <button type="button" className="btn btn--secondary btn--sm" onClick={() => setModal({ kind: 'view', row, format: 'a4' })}>{tt("طباعة A4")}</button>
      </div>
    );
  };

  if (error) return <Alert tone="error">{error}</Alert>;
  if (!data) return <p className="preview__loading">{tt("جارٍ التحميل…")}</p>;
  if (!data.data.length) return <p className="slist__empty">{tt("لا توجد مشتريات لهذا العميل بعد.")}</p>;

  return (
    <section aria-label={tt("سجل المشتريات")}>
      <table className="stable">
        <thead><tr><th>{tt("رقم الفاتورة")}</th><th>{tt("التاريخ والوقت")}</th><th>{tt("الفرع")}</th><th>{tt("المصدر")}</th><th className="num">{tt("الإجمالي")}</th><th className="num">{tt("المدفوع")}</th><th className="num">{tt("المتبقي")}</th><th>{tt("الحالة")}</th><th>{tt("إجراءات")}</th></tr></thead>
        <tbody>
          {data.data.map((i) => (
            <tr key={i.id} className={i.status === 'voided' ? 'is-voided' : undefined}>
              <td className="mono" dir="ltr">{i.number}</td>
              <td className="mono" dir="ltr">{fmtDT(i.created_at)}</td>
              <td>{i.branch?.name ?? '—'}</td>
              <td>{SOURCE_LABELS[i.source] ?? i.source}</td>
              <td className="num">{money.format(i.total)}</td>
              <td className="num">{money.format(i.paid_amount)}</td>
              <td className={`num${i.due_amount > 0 ? ' due' : ''}`}>{money.format(i.due_amount)}</td>
              <td><StatusBadge sale={i} /></td>
              <td>{acts(i)}</td>
            </tr>
          ))}
        </tbody>
      </table>
      <ul className="scards">
        {data.data.map((i) => (
          <li key={i.id} className={`scard${i.status === 'voided' ? ' is-voided' : ''}`}>
            <div className="scard__top"><span className="mono" dir="ltr">{i.number}</span><StatusBadge sale={i} /></div>
            <div className="scard__meta"><span dir="ltr">{fmtDT(i.created_at)}</span><span>{i.branch?.name ?? '—'} · {SOURCE_LABELS[i.source] ?? i.source}</span></div>
            <dl className="scard__money">
              <div><dt>{tt("الإجمالي")}</dt><dd>{money.format(i.total)}</dd></div>
              <div><dt>{tt("المدفوع")}</dt><dd>{money.format(i.paid_amount)}</dd></div>
              <div><dt>{tt("المتبقي")}</dt><dd className={i.due_amount > 0 ? 'due' : ''}>{money.format(i.due_amount)}</dd></div>
            </dl>
            {acts(i)}
          </li>
        ))}
      </ul>
      {data.meta.last_page > 1 && (
        <nav className="spager" aria-label={tt("الصفحات")}>
          <button type="button" className="btn btn--secondary btn--sm" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>{tt("السابق")}</button>
          <span>{tt("صفحة")} {data.meta.current_page} {tt("من")} {data.meta.last_page}</span>
          <button type="button" className="btn btn--secondary btn--sm" disabled={page >= data.meta.last_page} onClick={() => setPage((p) => p + 1)}>{tt("التالي")}</button>
        </nav>
      )}
      {modal?.kind === 'view' && <InvoicePreviewDialog sale={modal.row} initial={modal.format} canWhatsapp={canWa} onWhatsapp={() => setModal({ kind: 'wa', row: modal.row })} onClose={() => setModal(null)} />}
      {modal?.kind === 'wa' && <WhatsappDialog sale={modal.row} onClose={() => setModal(null)} />}
    </section>
  );
}

/* ------------------------------------------------------------------ products + devices */
const DEVICE_STATUS: Record<string, [string, string]> = {
  sold: [tt("مباع"), 'badge--paid'], returned: [tt("مرتجع"), 'badge--voided'], defective: [tt("معطوب"), 'badge--unpaid'], in_stock: [tt("في المخزون"), 'badge--partial'],
  returned_inspect: [tt("مرتجع تحت الفحص"), 'badge--voided'], returned_supplier: [tt("مرتجع للمورد"), 'badge--unpaid'],
  lost: [tt("مفقود في الجرد"), 'badge--unpaid'],
};

function ProductsSection({ id, money }: { id: number; money: Money }) {
  const [products, setProducts] = useState<CustomerProduct[] | null>(null);
  const [devices, setDevices] = useState<CustomerDevice[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => {
    Promise.all([customersApi.products(id), customersApi.devices(id)]).then(([p, d]) => { setProducts(p); setDevices(d); }).catch((e) => setError((e as ApiError).message));
  }, [id]);
  if (error) return <Alert tone="error">{error}</Alert>;
  if (!products || !devices) return <p className="preview__loading">{tt("جارٍ التحميل…")}</p>;

  return (
    <div className="psections">
      <section className="pbox" aria-label={tt("الأجهزة والسيريالات")}>
        <h2 className="pbox__title">{tt("الأجهزة وأرقام IMEI / السيريال")} <span>{devices.length}</span></h2>
        {!devices.length ? <p className="muted pbox__empty">{tt("لا توجد أجهزة بأرقام IMEI لهذا العميل.")}</p> : (
          <ul className="devs">
            {devices.map((d) => {
              const [label, cls] = DEVICE_STATUS[d.status] ?? [d.status, 'badge--voided'];
              return (
                <li key={d.id} className="dev">
                  <div className="dev__top"><b>{d.product}</b><span className={`badge ${cls}`}>{label}</span></div>
                  <div className="dev__imei" dir="ltr">{serialOnly(d) ? `S/N ${d.serial}` : `IMEI ${d.imei ?? d.serial ?? '—'}`}{d.imei2 && <span> · {d.imei2}</span>}</div>
                  <div className="dev__meta">
                    <span>{tt("فاتورة")} <span dir="ltr" className="mono">{d.invoice.number}</span></span>
                    <span>{tt("تاريخ الشراء")} <span dir="ltr">{fmtDay(d.sold_at)}</span></span>
                    {d.returned_at && <span>{tt("أُرجع")} <span dir="ltr">{fmtDay(d.returned_at)}</span></span>}
                    {d.serial && d.imei && !serialOnly(d) && <span>{tt("سيريال")} <span dir="ltr">{d.serial}</span></span>}
                  </div>
                </li>
              );
            })}
          </ul>
        )}
      </section>

      <section className="pbox" aria-label={tt("المنتجات المشتراة")}>
        <h2 className="pbox__title">{tt("المنتجات المشتراة")} <span>{products.length}</span></h2>
        {!products.length ? <p className="muted pbox__empty">{tt("لا توجد منتجات.")}</p> : (
          <table className="ptable">
            <thead><tr><th>{tt("المنتج")}</th><th className="num">{tt("الكمية")}</th><th className="num">{tt("الإجمالي")}</th><th>{tt("آخر شراء")}</th></tr></thead>
            <tbody>
              {products.map((p) => (
                <tr key={p.product_id}>
                  <td>{p.name}<small>{p.invoices} {tt("فاتورة")}</small></td>
                  <td className="num">{p.quantity}</td>
                  <td className="num">{money.format(p.total)}</td>
                  <td dir="ltr" className="mono">{fmtDay(p.last_bought_at)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>
    </div>
  );
}

/* ------------------------------------------------------------------ returns */
function ReturnsSection({ id, money }: { id: number; money: Money }) {
  const [rows, setRows] = useState<CustomerReturn[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => { customersApi.returns(id).then(setRows).catch((e) => setError((e as ApiError).message)); }, [id]);
  if (error) return <Alert tone="error">{error}</Alert>;
  if (!rows) return <p className="preview__loading">{tt("جارٍ التحميل…")}</p>;
  if (!rows.length) return <p className="slist__empty">{tt("لا توجد مرتجعات لهذا العميل.")}</p>;

  return (
    <ul className="rets">
      {rows.map((r) => (
        <li key={r.id} className="ret">
          <div className="ret__head">
            <div>
              <b className="mono" dir="ltr">{r.return_number}</b>
              <span className="muted">{tt("الفاتورة الأصلية")} <span dir="ltr" className="mono">{r.number}</span> · {r.branch ?? '—'}</span>
            </div>
            <span className="mono muted" dir="ltr">{fmtDT(r.returned_at)}</span>
          </div>
          <ul className="ret__items">
            {r.items.map((i, k) => (
              <li key={k}><span>{i.product} × {i.quantity}{i.imei && <span className="imeis__chip" dir="ltr">{serialOnly(i) ? `S/N ${i.serial}` : `IMEI ${i.imei}`}</span>}</span><span>{money.format(i.line_total)}</span></li>
            ))}
          </ul>
          <dl className="ret__money">
            <div><dt>{tt("قيمة المرتجع")}</dt><dd>{money.format(r.total)}</dd></div>
            <div><dt>{tt("المسترد للعميل")}</dt><dd>{money.format(r.refunded)}</dd></div>
            <div><dt>{tt("مخصوم من الرصيد")}</dt><dd>{money.format(r.debt_cleared)}</dd></div>
          </dl>
          {r.reason && <p className="muted">{tt("السبب:")} {r.reason}{r.by && tt(" — بواسطة {0}", r.by)}</p>}
        </li>
      ))}
    </ul>
  );
}

/* ------------------------------------------------------------------ statement */
function StatementSection({ customer, money }: { customer: CustomerRecord; money: Money }) {
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [data, setData] = useState<Statement | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [printing, setPrinting] = useState(false);

  useEffect(() => {
    setData(null);
    customersApi.statement(customer.id, from, to).then(setData).catch((e) => setError((e as ApiError).message));
  }, [customer.id, from, to]);

  async function print() {
    setPrinting(true);
    try { printHtml(await customersApi.statementHtml(customer.id, from, to)); } catch (e) { setError((e as ApiError).message); } finally { setPrinting(false); }
  }

  return (
    <section className="pbox" aria-label={tt("كشف الحساب")}>
      <div className="stmt__bar">
        <label className="field"><span className="field__label">{tt("من")}</span><input className="input input--ltr" type="date" value={from} max={to || undefined} onChange={(e) => setFrom(e.target.value)} /></label>
        <label className="field"><span className="field__label">{tt("إلى")}</span><input className="input input--ltr" type="date" value={to} min={from || undefined} onChange={(e) => setTo(e.target.value)} /></label>
        <div className="chips">
          <button type="button" className="chip" onClick={() => { const d = new Date(); setFrom(isoDate(new Date(d.getFullYear(), d.getMonth(), 1))); setTo(isoDate(d)); }}>{tt("هذا الشهر")}</button>
          <button type="button" className="chip" onClick={() => { setFrom(''); setTo(''); }}>{tt("كل الفترات")}</button>
        </div>
        <button type="button" className="btn btn--primary stmt__print" onClick={print} disabled={printing}>{printing ? tt("جارٍ التجهيز…") : tt("طباعة / PDF (A4)")}</button>
      </div>
      {error && <Alert tone="error">{error}</Alert>}
      {!data ? <p className="preview__loading">{tt("جارٍ التحميل…")}</p> : (
        <>
          <div className="stmt__sum">
            <div><span>{tt("رصيد افتتاحي")}</span><b>{money.format(data.opening_balance)}</b></div>
            <div><span>{tt("مدين")}</span><b>{money.format(data.total_debit)}</b></div>
            <div><span>{tt("دائن")}</span><b>{money.format(data.total_credit)}</b></div>
            <div className="stmt__close"><span>{tt("الرصيد الختامي")}</span><b>{money.format(data.closing_balance)}</b></div>
          </div>
          {!data.entries.length ? <p className="muted pbox__empty">{tt("لا توجد حركات في هذه الفترة.")}</p> : (
            <div className="stmt__wrap">
              <table className="ptable stmt__table">
                <thead><tr><th>{tt("التاريخ")}</th><th>{tt("البيان")}</th><th>{tt("المرجع")}</th><th className="num">{tt("مدين")}</th><th className="num">{tt("دائن")}</th><th className="num">{tt("الرصيد")}</th></tr></thead>
                <tbody>
                  {data.entries.map((e) => (
                    <tr key={e.id}>
                      <td dir="ltr" className="mono">{fmtDT(e.created_at)}</td>
                      <td>{LEDGER[e.type] ?? e.type}{e.notes && e.notes !== e.reference?.number && <small>{e.notes}</small>}</td>
                      <td dir="ltr" className="mono">{e.reference?.number ?? '—'}</td>
                      <td className="num">{e.debit > 0 ? money.format(e.debit) : ''}</td>
                      <td className="num">{e.credit > 0 ? money.format(e.credit) : ''}</td>
                      <td className="num"><b>{money.format(e.balance_after)}</b></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </>
      )}
    </section>
  );
}
