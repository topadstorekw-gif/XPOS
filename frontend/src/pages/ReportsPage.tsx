import { useEffect, useState, type FormEvent } from 'react';
import type { ApiError } from '../api/client';
import { branchesApi, reportsApi } from '../api/admin';
import { useMoney, type Money } from '../auth/company';
import { can } from '../auth/RequireAuth';
import { getSession } from '../auth/session';
import { AppHeader, BackLink } from '../components/layout/AppHeader';
import { Alert } from '../components/ui/Alert';
import { Button } from '../components/ui/Button';
import { Dialog } from '../components/ui/Dialog';
import { TextField } from '../components/ui/TextField';
import type { BranchRow, CapitalBreakdown, CashierOption, ExpenseRow, ExpenseSummary, PaymentMethodsReport, ProductSalesReport, ProfitReport } from '../types/admin';
import { isoDate, printHtml } from '../utils/print';
import { a4Report, escHtml } from '../utils/report';
import { MediaButton } from '../components/media/MediaButton';
import { AttachmentViewer } from '../components/media/AttachmentViewer';
import { MethodPicker } from '../components/pos/MethodPicker';
import { methodLabel, PAYOUT_METHODS, type PayoutMethod } from '../lib/paymentMethods';
import type { MediaPick } from '../types/media';
import { tt } from '../i18n';
import { RepairsReport } from '../components/repairs/RepairsReport';
import { Icon } from '../components/ui/Icon';

type Tab = 'capital' | 'profit' | 'repairs';
const plain = (money: Money, n: number) => money.format(n).replace(/[\u2066\u2069]/g, '');

export function ReportsPage() {
  const money = useMoney();
  const me = getSession();
  const tabs = ([['capital', tt("رأس المال وتقييم المخزون"), 'reports.capital'], ['profit', tt("الأرباح والمصاريف"), 'reports.profit'], ['repairs', tt("الصيانة وقطع الغيار"), 'reports.profit']] as [Tab, string, string][])
    .filter((t) => can(t[2]) && (t[0] !== 'repairs' || can('repairs.view')));
  const [tab, setTab] = useState<Tab>(tabs[0]?.[0] ?? 'profit');
  const [branches, setBranches] = useState<BranchRow[]>([]);
  const [branchId, setBranchId] = useState(me?.all_branches ? '' : String(me?.branch?.id ?? ''));
  useEffect(() => { if (can('branches.view')) branchesApi.list().then(setBranches).catch(() => {}); }, []);
  const branchName = branchId ? branches.find((b) => String(b.id) === branchId)?.name ?? '' : tt("كل الفروع");

  const branchSel = (branches.length > 1 || me?.all_branches) && (
    <div className="field">
      <label className="field__label" htmlFor="r_branch">{tt("الفرع")}</label>
      <select id="r_branch" className="input" value={branchId} onChange={(e) => setBranchId(e.target.value)}>
        {me?.all_branches && <option value="">{tt("كل الفروع")}</option>}
        {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
      </select>
    </div>
  );

  return (
    <div className="app">
      <AppHeader title={tt("التقارير المالية")} back={<BackLink to="/apps" label={tt("رجوع للتطبيقات")} />} />
      <main className="sales">
        <nav className="ptabs" role="tablist">
          {tabs.map(([k, l]) => <button key={k} type="button" role="tab" className="ptab" aria-selected={tab === k} onClick={() => setTab(k)}>{l}</button>)}
        </nav>
        {tab === 'capital' && <CapitalTab money={money} branchId={branchId} branchName={branchName} branchSel={branchSel} />}
        {tab === 'profit' && <ProfitTab money={money} branchId={branchId} branchName={branchName} branchSel={branchSel} />}
        {tab === 'repairs' && <RepairsReport money={money} branchId={branchId} branchName={branchName} branchSel={branchSel} />}
      </main>
    </div>
  );
}

function CapitalTab({ money, branchId, branchName, branchSel }: { money: Money; branchId: string; branchName: string; branchSel: React.ReactNode }) {
  const [view, setView] = useState<'products' | 'category' | 'brand'>('products');
  const [input, setInput] = useState('');
  const [search, setSearch] = useState('');
  const [data, setData] = useState<CapitalBreakdown | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => { const t = setTimeout(() => setSearch(input.trim()), 300); return () => clearTimeout(t); }, [input]);
  useEffect(() => { setData(null); reportsApi.capital(branchId, search).then(setData).catch((e) => setError((e as ApiError).message)); }, [branchId, search]);

  function print() {
    if (!data) return;
    const rows = (view === 'products' ? data.products.map((p) => [p.name, p.category ?? '—', p.brand ?? '—', p.quantity, plain(money, p.unit_cost), plain(money, p.total)])
      : (view === 'category' ? data.by_category : data.by_brand).map((g) => [g.name, String(g.products), g.quantity, plain(money, g.total)]));
    const head = view === 'products' ? [tt("المنتج"), tt("القسم"), tt("العلامة"), tt("الكمية"), tt("التكلفة"), tt("الإجمالي")] : [view === 'category' ? tt("القسم") : tt("العلامة التجارية"), tt("المنتجات"), tt("الكمية"), tt("الإجمالي")];
    printHtml(a4Report(tt("تقرير رأس المال (تقييم المخزون بالتكلفة)"), `${branchName} · ${isoDate(new Date())}`,
      tt("<div class=\"cards\"><div class=\"card\"><span>رأس المال الكلي</span><b>{0}</b></div><div class=\"card\"><span>عدد القطع</span><b>{1}</b></div><div class=\"card\"><span>عدد المنتجات</span><b>{2}</b></div></div>\n      <table><thead><tr>{3}</tr></thead><tbody>\n      {4}</tbody>\n      <tfoot><tr><td colspan=\"{5}\">الإجمالي</td><td class=\"n\">{6}</td></tr></tfoot></table>", plain(money, data.total), data.quantity, data.products.length, head.map((h, i) => `<th class="${i >= head.length - 3 ? 'n' : ''}">${h}</th>`).join(''), rows.map((r) => `<tr>${r.map((c, i) => `<td class="${i >= r.length - 3 ? 'n' : ''}">${escHtml(String(c))}</td>`).join('')}</tr>`).join(''), head.length - 1, plain(money, data.total))));
  }

  const groups = view === 'category' ? data?.by_category : data?.by_brand;
  return (
    <>
      <div className="rbar">
        {branchSel}
        <div className="field rbar__grow"><label className="field__label" htmlFor="c_s">{tt("بحث في المنتجات")}</label>
          <input id="c_s" className="input" type="search" value={input} onChange={(e) => setInput(e.target.value)} placeholder={tt("اسم المنتج أو الباركود")} /></div>
        <button type="button" className="btn btn--secondary" onClick={print} disabled={!data}>{tt("طباعة A4 / PDF")}</button>
      </div>
      {error && <Alert tone="error">{error}</Alert>}
      <section className="rcards">
        <div className="rcard rcard--main"><span>{tt("رأس المال بالكامل (بالتكلفة)")}</span><b>{data ? money.format(data.total) : '—'}</b><small>{branchName}</small></div>
        <div className="rcard"><span>{tt("عدد القطع")}</span><b>{data?.quantity ?? '—'}</b></div>
        <div className="rcard"><span>{tt("المنتجات المتوفرة")}</span><b>{data?.products.length ?? '—'}</b></div>
      </section>
      <div className="seg rseg" role="radiogroup" aria-label={tt("طريقة العرض")}>
        {([['products', tt("حسب المنتج")], ['category', tt("حسب القسم")], ['brand', tt("حسب العلامة التجارية")]] as const).map(([k, l]) => (
          <button key={k} type="button" role="radio" aria-checked={view === k} className="seg__btn" onClick={() => setView(k)}>{l}</button>
        ))}
      </div>
      {!data ? <p className="preview__loading">{tt("جارٍ التحميل…")}</p> : view === 'products' ? (
        <div className="tscroll"><table className="stable stable--always">
          <thead><tr><th>{tt("المنتج")}</th><th>{tt("القسم")}</th><th>{tt("العلامة")}</th><th className="num">{tt("الكمية")}</th><th className="num">{tt("متوسط التكلفة")}</th><th className="num">{tt("الإجمالي")}</th></tr></thead>
          <tbody>{data.products.map((p) => (
            <tr key={p.id}><td><b>{p.name}</b>{p.barcode && <small className="mono" dir="ltr">{p.barcode}</small>}</td><td>{p.category ?? '—'}</td><td>{p.brand ?? '—'}</td>
              <td className="num">{p.quantity}{p.tracks_imei && <small>IMEI</small>}</td><td className="num">{money.format(p.unit_cost)}</td><td className="num"><b>{money.format(p.total)}</b></td></tr>
          ))}</tbody>
          <tfoot><tr><td colSpan={3}>{tt("الإجمالي")}</td><td className="num">{data.quantity}</td><td></td><td className="num"><b>{money.format(data.total)}</b></td></tr></tfoot>
        </table></div>
      ) : (
        <ul className="rbars">
          {groups!.map((g) => (
            <li key={String(g.id)}>
              <div className="rbars__head"><b>{g.name}</b><span>{g.products} {tt("منتج ·")} {g.quantity} {tt("قطعة")}</span><b>{money.format(g.total)}</b></div>
              <div className="rbars__track"><span style={{ width: `${data.total ? (g.total / data.total) * 100 : 0}%` }} /></div>
              <small className="muted">{data.total ? ((g.total / data.total) * 100).toFixed(1) : 0}{tt("% من رأس المال")}</small>
            </li>
          ))}
        </ul>
      )}
    </>
  );
}

function ProfitTab({ money, branchId, branchName, branchSel }: { money: Money; branchId: string; branchName: string; branchSel: React.ReactNode }) {
  const today = new Date();
  const [from, setFrom] = useState(isoDate(new Date(today.getFullYear(), today.getMonth(), 1)));
  const [to, setTo] = useState(isoDate(today));
  const [profit, setProfit] = useState<ProfitReport | null>(null);
  const [pm, setPm] = useState<PaymentMethodsReport | null>(null);
  const [exp, setExp] = useState<{ data: ExpenseRow[]; summary: ExpenseSummary } | null>(null);
  const [sold, setSold] = useState<ProductSalesReport | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [receipt, setReceipt] = useState<ExpenseRow | null>(null);
  const [adding, setAdding] = useState(false);
  const [tick, setTick] = useState(0);
  const canExp = can('expenses.view');

  // Cashier filter: the cashiers of the chosen branch; a new branch starts again from "all cashiers"
  const [cashiers, setCashiers] = useState<CashierOption[] | null>(null);
  const [pick, setPick] = useState({ branch: branchId, user: '' });
  const userId = pick.branch === branchId ? pick.user : '';
  const cashier = userId ? cashiers?.find((c) => String(c.id) === userId) ?? null : null;
  useEffect(() => {
    let alive = true;
    setCashiers(null);
    reportsApi.cashiers(branchId).then((c) => alive && setCashiers(c)).catch(() => alive && setCashiers([]));
    return () => { alive = false; };
  }, [branchId]);

  useEffect(() => {
    let alive = true;
    setError(null);
    setSold(null);
    reportsApi.profit(from, to, branchId, userId).then((r) => alive && setProfit(r)).catch((e) => alive && setError((e as ApiError).message));
    reportsApi.productSales(from, to, branchId, userId).then((r) => alive && setSold(r)).catch(() => alive && setSold(null));
    if (can('reports.sales')) reportsApi.paymentMethods(from, to, branchId, userId).then((r) => alive && setPm(r)).catch(() => alive && setPm(null));
    if (canExp) reportsApi.expenses(from, to, branchId, 1, userId).then((r) => alive && setExp(r)).catch(() => alive && setExp(null));
    return () => { alive = false; };
  }, [from, to, branchId, userId, tick, canExp]);
  const who = cashier ? tt("الكاشير: {0}", cashier.name) : tt("جميع الكاشيرية");

  const shortcut = (k: 'today' | 'week' | 'month') => {
    const d = new Date();
    const start = k === 'today' ? d : k === 'week' ? new Date(d.getFullYear(), d.getMonth(), d.getDate() - ((d.getDay() + 1) % 7)) : new Date(d.getFullYear(), d.getMonth(), 1);
    setFrom(isoDate(start)); setTo(isoDate(d));
  };
  const t = profit?.totals;
  const deferred = pm ? pm.deferred_sales : 0;
  // cash and KNET always, the other methods once they were used
  const methods = pm ? (pm.methods ?? [{ method: 'cash', total: pm.total_cash }, { method: 'knet', total: pm.total_knet }])
    .filter((m) => m.method === 'cash' || m.method === 'knet' || Math.abs(m.total) > 0.0005).map((m) => ({ key: m.method, label: methodLabel(m.method), total: m.total })) : [];
  const pmRows = [...methods, { key: 'credit', label: tt("آجل"), total: deferred }];
  const pmTotal = pmRows.reduce((s, r) => s + r.total, 0);
  const share = (v: number) => (pmTotal > 0 ? Math.max((v / pmTotal) * 100, 0) : 0);

  async function remove(e: ExpenseRow) {
    try { await reportsApi.deleteExpense(e.id); setNotice(tt("تم حذف المصروف «{0}»", e.title)); setTick((x) => x + 1); } catch (err) { setError((err as ApiError).message); }
  }

  function print() {
    if (!t) return;
    const cards = tt("<div class=\"cards\"><div class=\"card\"><span>إجمالي المبيعات</span><b>{0}</b></div><div class=\"card\"><span>إجمالي التكلفة</span><b>{1}</b></div><div class=\"card\"><span>مجموع الأرباح</span><b>{2}</b></div><div class=\"card\"><span>المصاريف</span><b>{3}</b></div><div class=\"card\"><span>صافي الربح</span><b>{4}</b></div></div>", plain(money, t.net_sales), plain(money, t.cogs), plain(money, t.gross_profit), plain(money, t.expenses), plain(money, t.net_profit));
    const sales = tt("<h2>المبيعات</h2><table><tbody><tr><td>صافي المبيعات</td><td class=\"n\">{0}</td></tr><tr><td>الخصومات</td><td class=\"n\">{1}</td></tr><tr><td>تكلفة البضاعة المباعة</td><td class=\"n\">{2}</td></tr><tr><td>عدد الفواتير</td><td class=\"n\">{3}</td></tr><tr><td>هامش الربح</td><td class=\"n\">{4}%</td></tr></tbody></table>", plain(money, t.net_sales), plain(money, t.discounts), plain(money, t.cogs), t.invoices, t.margin_percent);
    const byMethod = pm ? `<h2>${tt("طرق الدفع")}</h2><table><tbody>${pmRows.map((r) => `<tr><td>${escHtml(r.label)}</td><td class="n">${plain(money, r.total)}</td></tr>`).join('')}</tbody></table>` : '';
    const prods = sold && sold.products.length ? tt("<h2>المنتجات المباعة</h2><table><thead><tr><th>المنتج</th><th class=\"n\">الكمية</th><th class=\"n\">إجمالي البيع</th><th class=\"n\">الربح</th></tr></thead><tbody>{0}</tbody><tfoot><tr><td>الإجمالي</td><td class=\"n\">{1}</td><td class=\"n\">{2}</td><td class=\"n\">{3}</td></tr></tfoot></table>", sold.products.map((r) => `<tr><td>${escHtml(r.product.name)}</td><td class="n">${r.quantity}</td><td class="n">${plain(money, r.sales)}</td><td class="n">${plain(money, r.profit)}</td></tr>`).join(''), sold.totals.quantity, plain(money, sold.totals.sales), plain(money, sold.totals.profit)) : '';
    const ex = exp ? tt("<h2>قائمة المصاريف</h2><table><thead><tr><th>التاريخ</th><th>البيان</th><th>التصنيف</th><th>الطريقة</th><th class=\"n\">المبلغ</th></tr></thead><tbody>{0}</tbody><tfoot><tr><td colspan=\"4\">الإجمالي</td><td class=\"n\">{1}</td></tr></tfoot></table>", exp.data.map((e) => `<tr><td class="n">${e.expense_date}</td><td>${escHtml(e.title)}</td><td>${escHtml(exp.summary.categories[e.category] ?? e.category)}</td><td>${escHtml(methodLabel(e.method))}</td><td class="n">${plain(money, e.amount)}</td></tr>`).join(''), plain(money, exp.summary.total)) : '';
    printHtml(a4Report(tt("تقرير الأرباح والمصاريف"), tt("{0} · {1} · من {2} إلى {3}", branchName, who, from, to), cards + sales + byMethod + prods + ex));
  }

  return (
    <>
      <div className="rbar">
        <div className="field"><label className="field__label" htmlFor="p_from">{tt("من تاريخ")}</label><input id="p_from" type="date" className="input" value={from} max={to} onChange={(e) => setFrom(e.target.value)} /></div>
        <div className="field"><label className="field__label" htmlFor="p_to">{tt("إلى تاريخ")}</label><input id="p_to" type="date" className="input" value={to} min={from} onChange={(e) => setTo(e.target.value)} /></div>
        <div className="rbar__who">
          {branchSel}
          <div className="field">
            <label className="field__label" htmlFor="p_cashier">{tt("الكاشير")}</label>
            <select id="p_cashier" className="input" value={userId} disabled={!cashiers} onChange={(e) => setPick({ branch: branchId, user: e.target.value })}>
              <option value="">{cashiers ? tt("جميع الكاشيرية") : tt("جارٍ التحميل…")}</option>
              {cashiers?.map((c) => <option key={c.id} value={c.id}>{c.name}{c.role ? ` — ${c.role}` : ''}{!branchId && c.branch ? ` · ${c.branch}` : ''}{c.is_active ? '' : tt(" (موقوف)")}</option>)}
            </select>
          </div>
        </div>
        <div className="chips rbar__chips">
          <button type="button" className="chip" onClick={() => shortcut('today')}>{tt("اليوم")}</button>
          <button type="button" className="chip" onClick={() => shortcut('week')}>{tt("هذا الأسبوع")}</button>
          <button type="button" className="chip" onClick={() => shortcut('month')}>{tt("هذا الشهر")}</button>
        </div>
        <button type="button" className="btn btn--secondary" onClick={print} disabled={!t}>{tt("طباعة A4 / PDF")}</button>
      </div>
      {error && <Alert tone="error">{error}</Alert>}
      {notice && <Alert tone="success">{notice}</Alert>}

      <h2 className="rwho">{tt("ملخص")} {cashier ? <>{tt("الكاشير:")} <b>{cashier.name}</b></> : tt("جميع الكاشيرية")} <small>{branchName}</small></h2>
      <section className="rcards rcards--five">
        <div className="rcard"><span>{tt("إجمالي المبيعات")}</span><b>{t ? money.format(t.net_sales) : '—'}</b><small>{t ? tt("{0} فاتورة · بعد الخصم والمرتجعات", t.invoices) : ''}</small></div>
        <div className="rcard"><span>{tt("إجمالي التكلفة")}</span><b>{t ? money.format(t.cogs) : '—'}</b><small>{tt("تكلفة البضاعة المباعة")}</small></div>
        <div className={`rcard rcard--profit${t && t.gross_profit < 0 ? ' is-neg' : ''}`}><span>{tt("صافي الأرباح")}</span><b>{t ? money.format(t.gross_profit) : '—'}</b><small>{tt("المبيعات − التكلفة")}{t ? tt(" · هامش {0}%", t.margin_percent) : ''}</small></div>
        <div className="rcard rcard--exp"><span>{tt("المصاريف")}</span><b>{t ? money.format(t.expenses) : '—'}</b><small>{exp ? tt("{0} مصروف{1}", exp.data.length, cashier ? tt(" مسجل عليه أو على ورديته") : '') : ''}</small></div>
        <div className={`rcard rcard--net${t && t.net_profit < 0 ? ' is-neg' : ''}`}><span>{tt("صافي الربح بعد المصاريف")}</span><b>{t ? money.format(t.net_profit) : '—'}</b><small>{tt("صافي الأرباح − المصاريف")}</small></div>
      </section>

      <section className="pbox">
        <h2 className="pbox__title">{tt("المنتجات المباعة")} <span>{sold?.products.length ?? 0}</span></h2>
        {!sold ? <p className="preview__loading">{tt("جارٍ التحميل…")}</p> : !sold.products.length ? <p className="muted pbox__empty">{tt("لا توجد مبيعات في هذه الفترة.")}</p> : (<>
          <div className="tscroll rsold-wide"><table className="stable stable--always rsold">
            <thead><tr><th>{tt("المنتج")}</th><th className="num">{tt("الكمية")}</th><th className="num">{tt("إجمالي البيع")}</th><th className="num">{tt("الربح")}</th></tr></thead>
            <tbody>{sold.products.map((r) => (
              <tr key={r.product.id}>
                <td><b><bdi>{r.product.name}</bdi></b>{r.product.condition === 'used' && <> <span className="badge badge--used">{tt("مستعمل")}</span></>}{r.returned_quantity > 0 && <small>{tt("مرتجع")} {r.returned_quantity}</small>}</td>
                <td className="num">{r.quantity}</td>
                <td className="num">{money.format(r.sales)}</td>
                <td className={`num${r.profit < 0 ? ' due' : ' rsold__profit'}`}>{money.format(r.profit)}</td>
              </tr>
            ))}</tbody>
            <tfoot><tr><td>{tt("الإجمالي")}</td><td className="num">{sold.totals.quantity}</td><td className="num"><b>{money.format(sold.totals.sales)}</b></td><td className="num"><b>{money.format(sold.totals.profit)}</b></td></tr></tfoot>
          </table></div>
          <ul className="rsold-list">
            {sold.products.map((r) => (
              <li key={r.product.id}>
                <b><bdi>{r.product.name}</bdi>{r.product.condition === 'used' && <> <span className="badge badge--used">{tt("مستعمل")}</span></>}</b>
                <b className="rsold-list__sales">{money.format(r.sales)}</b>
                <small>{tt("الكمية")} <bdi>{r.quantity}</bdi>{r.returned_quantity > 0 && <> {tt("· مرتجع")} <bdi>{r.returned_quantity}</bdi></>}</small>
                <small className={r.profit < 0 ? 'due' : 'rsold__profit'}>{tt("الربح")} {money.format(r.profit)}</small>
              </li>
            ))}
            <li className="rsold-list__total">
              <b>{tt("الإجمالي ·")} <bdi>{sold.totals.quantity}</bdi> {tt("قطعة")}</b>
              <b className="rsold-list__sales">{money.format(sold.totals.sales)}</b>
              <small></small>
              <small className="rsold__profit">{tt("الربح")} {money.format(sold.totals.profit)}</small>
            </li>
          </ul>
          {sold.used && sold.used.count > 0 && (
            <p className="used__cap"><span>{tt("منها")} <b>{tt("قسم المستعمل")}</b>: <bdi>{sold.used.quantity}</bdi> {tt("جهاز · مبيعات")} {money.format(sold.used.sales)}</span><b>{tt("ربح")} {money.format(sold.used.profit)}</b></p>
          )}
        </>)}
      </section>

      <div className="rgrid">
        <section className="pbox">
          <h2 className="pbox__title">{tt("ملخص المبيعات")}</h2>
          {t && (
            <dl className="totals">
              <dt>{tt("صافي المبيعات (")}{t.invoices} {tt("فاتورة)")}</dt><dd>{money.format(t.net_sales)}</dd>
              <dt>{tt("الخصومات")}</dt><dd>{money.format(t.discounts)}</dd>
              <dt>{tt("تكلفة البضاعة المباعة")}</dt><dd>{money.format(t.cogs)}</dd>
              <dt className="totals__grand">{tt("مجموع الأرباح")}</dt><dd className="totals__grand">{money.format(t.gross_profit)}</dd>
              <dt>{tt("هامش الربح")}</dt><dd>{t.margin_percent}%</dd>
            </dl>
          )}
          {pm && (
            <>
              <h3 className="pbox__title">{tt("مقارنة طرق الدفع")}</h3>
              <ul className="rbars">
                {pmRows.map((r) => (
                  <li key={r.key}>
                    <div className="rbars__head"><b>{r.label}</b><span>{share(r.total).toFixed(0)}%</span><b>{money.format(r.total)}</b></div>
                    <div className={`rbars__track rbars__track--${r.key}`}><span style={{ width: `${share(r.total)}%` }} /></div>
                  </li>
                ))}
              </ul>
              <small className="muted">{tt("المبالغ تشمل تحصيلات الذمم. المتبقي آجل حالياً:")} {money.format(pm.deferred_still_due)}</small>
            </>
          )}
        </section>

        {canExp && (
          <section className="pbox">
            <div className="tp__head">
              <h2 className="pbox__title">{tt("قائمة المصاريف")} <span>{exp?.data.length ?? 0}</span></h2>
              {can('expenses.manage') && <button type="button" className="btn btn--primary btn--sm" onClick={() => setAdding(true)}><Icon name="plus" size={18} />{tt("مصروف جديد")}</button>}
            </div>
            {exp && exp.summary.by_category.length > 0 && (
              <div className="echips">{exp.summary.by_category.map((c) => <span key={c.category} className="echip">{c.label}: <b>{money.format(c.total)}</b></span>)}</div>
            )}
            {!exp ? <p className="preview__loading">{tt("جارٍ التحميل…")}</p> : !exp.data.length ? <p className="muted pbox__empty">{tt("لا توجد مصاريف في هذه الفترة.")}</p> : (
              <ul className="elist">
                {exp.data.map((e) => (
                  <li key={e.id} className="eitem">
                    <div><b>{e.title}</b><small>{exp.summary.categories[e.category] ?? e.category} · {methodLabel(e.method)} · {e.branch?.name}{e.user ? ` · ${e.user.name}` : ''} · <span dir="ltr">{e.expense_date}</span></small>{e.notes && <small>{e.notes}</small>}</div>
                    <b className="due">{money.format(e.amount)}</b>
                    {e.has_attachment && <button type="button" className="btn btn--secondary btn--sm" onClick={() => setReceipt(e)} aria-label={tt("إيصال {0}", e.title)}><Icon name="attach" size={18} />{tt("الإيصال")}</button>}
                    {can('expenses.manage') && <button type="button" className="btn btn--secondary btn--sm" onClick={() => remove(e)} aria-label={tt("حذف {0}", e.title)}>{tt("حذف")}</button>}
                  </li>
                ))}
              </ul>
            )}
          </section>
        )}
      </div>
      {receipt && <AttachmentViewer title={tt("إيصال: {0}", receipt.title)} load={() => reportsApi.expenseAttachment(receipt.id)} onClose={() => setReceipt(null)} />}
      {adding && exp && <ExpenseDialog categories={exp.summary.categories} branchId={branchId} onClose={() => setAdding(false)} onSaved={(m) => { setAdding(false); setNotice(m); setTick((x) => x + 1); }} />}
    </>
  );
}

function ExpenseDialog({ categories, branchId, onClose, onSaved }: { categories: Record<string, string>; branchId: string; onClose: () => void; onSaved: (m: string) => void }) {
  const me = getSession();
  const [branches, setBranches] = useState<BranchRow[]>([]);
  const [f, setF] = useState({ title: '', category: 'other', amount: '', expense_date: isoDate(new Date()), method: 'cash', notes: '', branch_id: branchId || String(me?.branch?.id ?? '') });
  const [file, setFile] = useState<File | null>(null); // receipt from the device
  const [libFile, setLibFile] = useState<MediaPick | null>(null); // or from the media library
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [apiError, setApiError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  useEffect(() => { if (can('branches.view')) branchesApi.list().then(setBranches).catch(() => {}); }, []);
  const set = (k: keyof typeof f) => (v: string) => { setF((x) => ({ ...x, [k]: v })); setErrors({}); };

  async function submit(e: FormEvent) {
    e.preventDefault();
    const errs: Record<string, string> = {};
    if (!f.title.trim()) errs.title = tt("أدخل عنوان المصروف");
    if (!(Number(f.amount) > 0)) errs.amount = tt("أدخل مبلغاً صحيحاً");
    if (!f.branch_id) errs.branch_id = tt("اختر الفرع");
    setErrors(errs);
    if (Object.keys(errs).length) return;
    setBusy(true);
    try {
      await reportsApi.addExpense({ title: f.title.trim(), category: f.category, amount: Number(f.amount), expense_date: f.expense_date, method: f.method, branch_id: Number(f.branch_id), notes: f.notes.trim() || undefined,
        attachment_media_id: libFile?.id }, file);
      onSaved(tt("تم تسجيل المصروف «{0}»{1}", f.title.trim(), f.method === 'cash' ? tt(" — خُصم من الوردية المفتوحة إن وُجدت") : ''));
    } catch (err) {
      setApiError((err as ApiError).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={tt("إضافة مصروف")} onClose={onClose}>
      <form className="form" onSubmit={submit} noValidate>
        {apiError && <Alert tone="error">{apiError}</Alert>}
        <TextField id="e_title" label={tt("العنوان")} value={f.title} onChange={set('title')} error={errors.title} required data-autofocus placeholder={tt("مثال: فاتورة الكهرباء")} />
        <div className="row2">
          <TextField id="e_amount" label={tt("المبلغ")} value={f.amount} onChange={set('amount')} error={errors.amount} required ltr inputMode="decimal" />
          <TextField id="e_date" label={tt("التاريخ")} value={f.expense_date} onChange={set('expense_date')} required type="date" />
        </div>
        <div className="row2">
          <div className="field"><label className="field__label" htmlFor="e_cat">{tt("التصنيف")}</label>
            <select id="e_cat" className="input" value={f.category} onChange={(e) => set('category')(e.target.value)}>
              {Object.entries(categories).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
            </select></div>
          <div className="field"><label className="field__label" htmlFor="e_br">{tt("الفرع")}</label>
            <select id="e_br" className="input" value={f.branch_id} onChange={(e) => set('branch_id')(e.target.value)}>
              {!branches.length && me?.branch && <option value={me.branch.id}>{me.branch.name}</option>}
              {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
            {errors.branch_id && <span className="field__error">{errors.branch_id}</span>}</div>
        </div>
        <div className="field"><span className="field__label">{tt("طريقة الدفع")}</span>
          <MethodPicker methods={PAYOUT_METHODS} value={f.method as PayoutMethod} onChange={set('method')} /></div>
        <TextField id="e_notes" label={tt("ملاحظات")} value={f.notes} onChange={set('notes')} optional />
        <div className="field"><span className="field__label">{tt("صورة الإيصال / الفاتورة")} <span className="field__opt">{tt("(اختياري)")}</span></span>
          <div className="mfield">
            <label className="attach">
              <input type="file" accept="image/jpeg,image/png,image/webp,application/pdf" onChange={(e) => { setFile(e.target.files?.[0] ?? null); setLibFile(null); e.target.value = ''; }} />
              <span className="btn btn--secondary btn--sm"><Icon name="upload" size={18} />{tt("من الجهاز")}</span>
            </label>
            <MediaButton accept="any" onPick={(l) => { setLibFile(l[0] ?? null); setFile(null); }} />
          </div>
          {(file || libFile) && <small className="muted"><Icon name="attach" size={15} /> {file?.name ?? libFile?.name} · <button type="button" className="linkbtn" onClick={() => { setFile(null); setLibFile(null); }}>{tt("إزالة")}</button></small>}
        </div>
        <Button type="submit" block loading={busy} loadingText={tt("جارٍ الحفظ…")}>{tt("حفظ المصروف")}</Button>
      </form>
    </Dialog>
  );
}
