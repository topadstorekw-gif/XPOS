import { useCallback, useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import type { ApiError } from '../api/client';
import { suppliersApi } from '../api/suppliers';
import { useMoney, type Money } from '../auth/company';
import { can } from '../auth/RequireAuth';
import { AppHeader, BackLink } from '../components/layout/AppHeader';
import { IMEI_STATUS } from '../components/products/ImeiTrace';
import { PurchaseBadge } from '../components/suppliers/PurchaseBadge';
import { PurchaseDetailDialog } from '../components/suppliers/PurchaseDetailDialog';
import { SupplierFormDialog } from '../components/suppliers/SupplierFormDialog';
import { balanceText, VoucherDialog } from '../components/suppliers/VoucherDialog';
import { Alert } from '../components/ui/Alert';
import type { Page } from '../types/sales';
import type { PurchaseRow, SupplierDevice, SupplierProductRow, SupplierProfile, SupplierStatement } from '../types/suppliers';
import { isoDate } from '../utils/print';
import { waLink } from '../utils/phone';
import { tt } from '../i18n';
import { Icon } from '../components/ui/Icon';

type Section = 'statement' | 'invoices' | 'products';
const fmtDT = (s: string) => new Date(s.replace(' ', 'T')).toLocaleString('en-GB', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false });

export function SupplierProfilePage() {
  const id = Number(useParams().id);
  const money = useMoney();
  const [s, setS] = useState<SupplierProfile | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [section, setSection] = useState<Section>('statement');
  const [modal, setModal] = useState<'edit' | 'pay' | 'receive' | null>(null);
  const [invoice, setInvoice] = useState<number | null>(null);
  const [tick, setTick] = useState(0);
  const canPay = can('suppliers.payments');

  const load = useCallback(() => { suppliersApi.show(id).then(setS).catch((e) => setError((e as ApiError).message)); }, [id]);
  useEffect(load, [load, tick]);
  const refresh = () => setTick((t) => t + 1);

  return (
    <div className="app">
      <AppHeader title={tt("ملف المورد")} back={<BackLink to="/suppliers" label={tt("رجوع للموردين")} />} />
      <main className="sales">
        {error && <Alert tone="error">{error}</Alert>}
        {notice && <Alert tone="success">{notice}</Alert>}
        {!s ? (!error && <p className="preview__loading">{tt("جارٍ تحميل ملف المورد…")}</p>) : (
          <>
            <section className="pcard2">
              <div className="pcard2__head">
                <div>
                  <h1 className="pcard2__name">{s.name} {!s.is_active && <span className="badge badge--voided">{tt("موقوف")}</span>}</h1>
                  <p className="muted">{s.branch?.name ?? tt("كل الفروع")} {tt("· آخر شراء:")} <span dir="ltr">{s.stats.last_purchase ?? '—'}</span></p>
                </div>
                <div className="pcard2__acts">
                  {s.phone && <a className="btn btn--secondary btn--sm" href={`tel:${s.phone}`}>{tt("اتصال")}</a>}
                  {s.phone && <a className="btn btn--secondary btn--sm sact__wa" href={waLink(s.phone)} target="_blank" rel="noreferrer">{tt("واتساب")}</a>}
                  {can('purchases.create') && s.is_active && <Link className="btn btn--secondary btn--sm" to={`/purchases/new?supplier=${s.id}`}><Icon name="plus" size={18} />{tt("فاتورة مشتريات")}</Link>}
                  {can('suppliers.manage') && <button type="button" className="btn btn--secondary btn--sm" onClick={() => setModal('edit')}>{tt("تعديل البيانات")}</button>}
                </div>
              </div>

              <div className="sbal">
                <div className="sbal__box sbal__box--pay">
                  <span>{tt("المبلغ الذي يريده منا")}</span><b>{money.format(s.payable)}</b>
                  {canPay && <button type="button" className="btn btn--primary" disabled={s.payable <= 0} onClick={() => setModal('pay')}>{tt("سند صرف (دفع للمورد)")}</button>}
                </div>
                <div className="sbal__box sbal__box--recv">
                  <span>{tt("المبلغ الذي نريده منه")}</span><b>{money.format(s.receivable)}</b>
                  {canPay && <button type="button" className="btn btn--secondary" disabled={s.receivable <= 0} onClick={() => setModal('receive')}>{tt("سند قبض (استرداد)")}</button>}
                </div>
              </div>

              <div className="pstats">
                <div><span>{tt("إجمالي المشتريات")}</span><b>{money.format(s.stats.total_purchases)}</b><small>{s.stats.invoices} {tt("فاتورة")}</small></div>
                <div><span>{tt("إجمالي المدفوع")}</span><b>{money.format(s.stats.total_paid)}</b></div>
                <div><span>{tt("المرتجعات / الإلغاءات")}</span><b>{money.format(s.stats.returns)}</b></div>
                <div><span>{tt("أجهزة IMEI مشتراة")}</span><b>{s.stats.devices}</b></div>
              </div>

              <dl className="pinfo">
                <div><dt>{tt("الجوال")}</dt><dd dir="ltr">{s.phone ?? '—'}</dd></div>
                <div><dt>{tt("الهاتف")}</dt><dd dir="ltr">{s.phone_alt ?? '—'}</dd></div>
                <div><dt>{tt("الرصيد الافتتاحي")}</dt><dd>{balanceText(s.opening_balance, money)}</dd></div>
              </dl>
              {s.notes && <div className="pnotes"><b>{tt("ملاحظات")}</b><p>{s.notes}</p></div>}
            </section>

            <nav className="ptabs" role="tablist" aria-label={tt("أقسام ملف المورد")}>
              {([['statement', tt("كشف الحساب")], ['invoices', tt("فواتير المشتريات")], ['products', tt("المنتجات والأجهزة")]] as [Section, string][]).map(([k, l]) => (
                <button key={k} type="button" role="tab" aria-selected={section === k} className="ptab" onClick={() => setSection(k)}>{l}</button>
              ))}
            </nav>

            {section === 'statement' && <StatementSection id={s.id} money={money} onOpen={setInvoice} key={`s${tick}`} />}
            {section === 'invoices' && <InvoicesSection id={s.id} money={money} onOpen={setInvoice} key={`i${tick}`} />}
            {section === 'products' && <ProductsSection id={s.id} money={money} onOpen={setInvoice} />}
          </>
        )}
      </main>

      {modal === 'edit' && s && <SupplierFormDialog supplier={s} onClose={() => setModal(null)} onSaved={() => { setModal(null); setNotice(tt("تم حفظ بيانات المورد.")); refresh(); }} />}
      {(modal === 'pay' || modal === 'receive') && s && (
        <VoucherDialog supplier={s} direction={modal} money={money} onClose={() => setModal(null)} onDone={(m) => { setModal(null); setNotice(m); refresh(); }} />
      )}
      {invoice && <PurchaseDetailDialog id={invoice} money={money} onClose={() => setInvoice(null)} onChanged={refresh} />}
    </div>
  );
}

function StatementSection({ id, money, onOpen }: { id: number; money: Money; onOpen: (id: number) => void }) {
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [data, setData] = useState<SupplierStatement | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => { suppliersApi.statement(id, from, to).then(setData).catch((e) => setError((e as ApiError).message)); }, [id, from, to]);
  const month = () => { const d = new Date(); setFrom(isoDate(new Date(d.getFullYear(), d.getMonth(), 1))); setTo(isoDate(d)); };

  return (
    <section className="pbox" aria-label={tt("كشف الحساب")}>
      <div className="stmt__bar">
        <div className="field"><label className="field__label" htmlFor="st_from">{tt("من")}</label><input id="st_from" type="date" className="input" value={from} onChange={(e) => setFrom(e.target.value)} /></div>
        <div className="field"><label className="field__label" htmlFor="st_to">{tt("إلى")}</label><input id="st_to" type="date" className="input" value={to} onChange={(e) => setTo(e.target.value)} /></div>
        <div className="chips">
          <button type="button" className="chip" onClick={month}>{tt("هذا الشهر")}</button>
          <button type="button" className="chip" onClick={() => { setFrom(''); setTo(''); }}>{tt("كامل الكشف")}</button>
        </div>
      </div>
      {error && <Alert tone="error">{error}</Alert>}
      {data && (
        <>
          <div className="stmt__sum">
            <div><span>{tt("الرصيد الافتتاحي")}</span><b>{balanceText(data.opening_balance, money)}</b></div>
            <div><span>{tt("مشتريات (له)")}</span><b>{money.format(data.total_credit)}</b></div>
            <div><span>{tt("مدفوعات ومرتجعات (عليه)")}</span><b>{money.format(data.total_debit)}</b></div>
            <div className="stmt__close"><span>{tt("الرصيد الختامي")}</span><b>{balanceText(data.closing_balance, money)}</b></div>
          </div>
          {!data.entries.length ? <p className="slist__empty">{tt("لا توجد حركات في هذه الفترة.")}</p> : (
            <div className="tscroll">
              <table className="ptable">
                <thead><tr><th>{tt("التاريخ")}</th><th>{tt("البيان")}</th><th>{tt("المرجع")}</th><th className="num">{tt("له (دائن)")}</th><th className="num">{tt("عليه (مدين)")}</th><th className="num">{tt("الرصيد")}</th></tr></thead>
                <tbody>
                  {data.entries.map((e) => (
                    <tr key={e.id}>
                      <td className="mono" dir="ltr">{fmtDT(e.date)}</td>
                      <td>{e.label}{e.notes && e.notes !== e.reference_number && <small>{e.notes}</small>}</td>
                      <td>{e.kind === 'purchase' && e.reference_id
                        ? <button type="button" className="link-btn mono" dir="ltr" onClick={() => onOpen(e.reference_id!)}>{e.reference_number}</button>
                        : <span className="mono" dir="ltr">{e.reference_number ?? '—'}</span>}</td>
                      <td className="num">{e.credit ? money.format(e.credit) : '—'}</td>
                      <td className="num">{e.debit ? money.format(e.debit) : '—'}</td>
                      <td className="num"><b>{balanceText(e.balance_after, money)}</b></td>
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

function InvoicesSection({ id, money, onOpen }: { id: number; money: Money; onOpen: (id: number) => void }) {
  const [page, setPage] = useState(1);
  const [data, setData] = useState<Page<PurchaseRow> | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => { suppliersApi.invoices(id, page).then(setData).catch((e) => setError((e as ApiError).message)); }, [id, page]);

  if (error) return <Alert tone="error">{error}</Alert>;
  if (!data) return <p className="preview__loading">{tt("جارٍ التحميل…")}</p>;
  if (!data.data.length) return <p className="slist__empty">{tt("لا توجد فواتير مشتريات لهذا المورد.")}</p>;
  return (
    <section aria-label={tt("فواتير المشتريات")}>
      <table className="stable">
        <thead><tr><th>{tt("رقم الفاتورة")}</th><th>{tt("التاريخ")}</th><th>{tt("الاستحقاق")}</th><th>{tt("الفرع")}</th><th className="num">{tt("الإجمالي")}</th><th className="num">{tt("المدفوع")}</th><th className="num">{tt("المتبقي")}</th><th>{tt("الحالة")}</th><th></th></tr></thead>
        <tbody>
          {data.data.map((p) => (
            <tr key={p.id} className={`is-click${p.status === 'cancelled' ? ' is-voided' : ''}`} onClick={() => onOpen(p.id)}>
              <td className="mono" dir="ltr">{p.number}{p.has_attachment && <small><Icon name="attach" size={18} />{tt("مرفق")}</small>}</td>
              <td className="mono" dir="ltr">{p.invoice_date}</td>
              <td className="mono" dir="ltr">{p.due_date ?? '—'}</td>
              <td>{p.branch?.name ?? '—'}</td>
              <td className="num">{money.format(p.total)}</td>
              <td className="num">{money.format(p.paid_amount)}</td>
              <td className={`num${p.due_amount > 0 ? ' due' : ''}`}>{money.format(p.due_amount)}</td>
              <td><PurchaseBadge p={p} /></td>
              <td><button type="button" className="btn btn--secondary btn--sm">{tt("عرض")}</button></td>
            </tr>
          ))}
        </tbody>
      </table>
      <ul className="scards">
        {data.data.map((p) => (
          <li key={p.id} className={`scard${p.status === 'cancelled' ? ' is-voided' : ''}`}>
            <div className="scard__top"><span className="mono" dir="ltr">{p.number}</span><PurchaseBadge p={p} /></div>
            <div className="scard__meta"><span dir="ltr">{p.invoice_date}</span><span>{tt("استحقاق:")} <span dir="ltr">{p.due_date ?? '—'}</span></span></div>
            <dl className="scard__money">
              <div><dt>{tt("الإجمالي")}</dt><dd>{money.format(p.total)}</dd></div>
              <div><dt>{tt("المدفوع")}</dt><dd>{money.format(p.paid_amount)}</dd></div>
              <div><dt>{tt("المتبقي")}</dt><dd className={p.due_amount > 0 ? 'due' : ''}>{money.format(p.due_amount)}</dd></div>
            </dl>
            <button type="button" className="btn btn--secondary btn--sm" onClick={() => onOpen(p.id)}>{tt("عرض الفاتورة")}</button>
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
    </section>
  );
}

function ProductsSection({ id, money, onOpen }: { id: number; money: Money; onOpen: (id: number) => void }) {
  const [input, setInput] = useState('');
  const [q, setQ] = useState('');
  const [products, setProducts] = useState<SupplierProductRow[] | null>(null);
  const [devices, setDevices] = useState<Page<SupplierDevice> | null>(null);
  useEffect(() => { const t = setTimeout(() => setQ(input.trim()), 300); return () => clearTimeout(t); }, [input]);
  useEffect(() => {
    suppliersApi.products(id, /^\d{6,}$/.test(q) ? '' : q).then(setProducts).catch(() => setProducts([]));
    suppliersApi.devices(id, q, 1).then(setDevices).catch(() => setDevices(null));
  }, [id, q]);

  return (
    <div className="psections">
      <label className="cust__search" style={{ gridColumn: '1 / -1' }}>
        <span className="visually-hidden">{tt("بحث في المنتجات والأجهزة")}</span>
        <input className="input" type="search" value={input} onChange={(e) => setInput(e.target.value)} placeholder={tt("ابحث باسم المنتج أو رقم IMEI / Serial")} autoComplete="off" />
      </label>
      <section className="pbox">
        <h3 className="pbox__title">{tt("المنتجات المشتراة")} <span>{products?.length ?? 0}</span></h3>
        {!products?.length ? <p className="muted pbox__empty">{tt("لا توجد منتجات.")}</p> : (
          <table className="ptable">
            <thead><tr><th>{tt("المنتج")}</th><th className="num">{tt("الكمية")}</th><th className="num">{tt("الإجمالي")}</th><th>{tt("آخر شراء")}</th></tr></thead>
            <tbody>{products.map((p) => (
              <tr key={p.id}><td><b>{p.name}</b>{p.barcode && <small className="mono" dir="ltr">{p.barcode}</small>}</td><td className="num">{p.quantity}</td><td className="num">{money.format(p.total)}</td><td className="mono" dir="ltr">{p.last_date}</td></tr>
            ))}</tbody>
          </table>
        )}
      </section>
      <section className="pbox">
        <h3 className="pbox__title">{tt("الأجهزة (IMEI)")} <span>{devices?.meta.total ?? 0}</span></h3>
        {!devices?.data.length ? <p className="muted pbox__empty">{tt("لا توجد أجهزة مطابقة.")}</p> : (
          <ul className="devs">
            {devices.data.map((d) => (
              <li key={d.id} className="dev">
                <div className="dev__top"><b>{d.product?.name}</b><span className={`badge ${IMEI_STATUS[d.status]?.[1] ?? ''}`}>{IMEI_STATUS[d.status]?.[0] ?? d.status}</span></div>
                <span className="dev__imei" dir="ltr">{d.imei}</span>
                <div className="dev__meta">
                  <span>{tt("الفرع:")} {d.branch?.name ?? '—'}</span>
                  {d.purchase_invoice && <button type="button" className="link-btn" onClick={() => onOpen(d.purchase_invoice!.id)}>{tt("فاتورة")} <span className="mono" dir="ltr">{d.purchase_invoice.number}</span></button>}
                  <span dir="ltr">{d.purchase_invoice?.invoice_date}</span>
                </div>
              </li>
            ))}
          </ul>
        )}
      </section>
    </div>
  );
}
