import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import type { ApiError } from '../api/client';
import { shiftsApi } from '../api/ops';
import { useMoney, type Money } from '../auth/company';
import { can } from '../auth/RequireAuth';
import { getSession } from '../auth/session';
import { AppHeader } from '../components/layout/AppHeader';
import { Alert } from '../components/ui/Alert';
import { Button } from '../components/ui/Button';
import { Dialog } from '../components/ui/Dialog';
import type { ShiftRow, ShiftSummary } from '../types/ops';
import { printHtml } from '../utils/print';
import { a4Report, escHtml } from '../utils/report';

const fmt = (s?: string | null) => (s ? new Date(s).toLocaleString('en-GB', { dateStyle: 'short', timeStyle: 'short' }) : '—');
const plain = (m: Money, n: number) => m.format(n).replace(/[\u2066\u2069]/g, '');

export function ShiftsPage() {
  const money = useMoney();
  const me = getSession();
  const [current, setCurrent] = useState<ShiftSummary | null | undefined>(undefined);
  const [opening, setOpening] = useState('');
  const [counted, setCounted] = useState('');
  const [notes, setNotes] = useState('');
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<{ tone: 'success' | 'error' | 'warning'; text: string } | null>(null);
  const [filter, setFilter] = useState<'' | 'pending' | 'diff'>('');
  const [list, setList] = useState<{ data: ShiftRow[]; meta: { last_page: number; total: number } } | null>(null);
  const [p, setP] = useState(1);
  const [detail, setDetail] = useState<ShiftSummary | null>(null);

  const loadCurrent = useCallback(() => shiftsApi.current(me?.branch?.id).then(setCurrent).catch(() => setCurrent(null)), [me?.branch?.id]);
  const loadList = useCallback(() => shiftsApi.list({ review: filter || undefined }, p).then(setList).catch(() => {}), [filter, p]);
  useEffect(() => { loadCurrent(); }, [loadCurrent]);
  useEffect(() => { loadList(); }, [loadList]);

  async function open() {
    setBusy(true); setMsg(null);
    try { await shiftsApi.open(Number(opening) || 0, me?.branch?.id); setOpening(''); await loadCurrent(); loadList(); setMsg({ tone: 'success', text: 'تم فتح الوردية' }); }
    catch (e) { setMsg({ tone: 'error', text: (e as ApiError).message }); } finally { setBusy(false); }
  }
  async function close() {
    if (!current || counted === '') return;
    setBusy(true); setMsg(null);
    try {
      const s = await shiftsApi.close(current.session.id, Number(counted), notes || undefined);
      const d = s.difference ?? 0;
      setMsg({ tone: Math.abs(d) < 0.0005 ? 'success' : 'warning', text: Math.abs(d) < 0.0005 ? 'تم إغلاق الوردية — الصندوق مطابق' : `تم إغلاق الوردية — ${d < 0 ? 'عجز' : 'زيادة'} ${money.format(Math.abs(d))}` });
      setCounted(''); setNotes(''); await loadCurrent(); loadList();
    } catch (e) { setMsg({ tone: 'error', text: (e as ApiError).message }); } finally { setBusy(false); }
  }

  const live = current ? Number(counted || 0) - current.expected_cash : 0;

  return (
    <div className="app">
      <AppHeader title="الورديات والصندوق" back={<Link to="/apps" className="appbar__back" aria-label="رجوع للتطبيقات">→</Link>} />
      <main className="sales">
        {msg && <Alert tone={msg.tone}>{msg.text}</Alert>}
        {can('cash.open_close') && current === null && (
          <section className="pbox shift-open">
            <h2>لا توجد وردية مفتوحة</h2>
            <div className="rbar">
              <div className="field"><label className="field__label" htmlFor="sh_o">الرصيد الافتتاحي (كاش بالدرج)</label>
                <input id="sh_o" className="input" type="text" min={0} step="0.001" inputMode="decimal" value={opening} onChange={(e) => setOpening(e.target.value)} /></div>
              <Button onClick={open} loading={busy}>فتح وردية</Button>
            </div>
          </section>
        )}
        {current && (
          <section className="pbox">
            <div className="pbox__head">
              <h2>ورديتي المفتوحة · {current.session.branch?.name}</h2>
              <span className="muted">فُتحت {fmt(current.session.opened_at)}</span>
            </div>
            <Breakdown s={current} money={money} />
            <div className="shift-close">
              <div className="field"><label className="field__label" htmlFor="sh_c">الكاش المعدود فعلياً<span className="field__req">*</span></label>
                <input id="sh_c" className="input input--big" type="text" min={0} step="0.001" inputMode="decimal" value={counted} onChange={(e) => setCounted(e.target.value)} /></div>
              {counted !== '' && (
                <p className={`shift-diff ${Math.abs(live) < 0.0005 ? 'shift-diff--ok' : live < 0 ? 'shift-diff--short' : 'shift-diff--over'}`}>
                  {Math.abs(live) < 0.0005 ? 'مطابق ✓' : `${live < 0 ? 'عجز' : 'زيادة'} ${money.format(Math.abs(live))}`}
                </p>
              )}
              <div className="field"><label className="field__label" htmlFor="sh_n">ملاحظات</label>
                <input id="sh_n" className="input" value={notes} onChange={(e) => setNotes(e.target.value)} /></div>
              <Button onClick={close} loading={busy} disabled={counted === ''}>إغلاق الوردية</Button>
            </div>
          </section>
        )}

        <section className="pbox">
          <div className="pbox__head">
            <h2>سجل الورديات {list && <span className="pill">{list.meta.total}</span>}</h2>
            {can('cash.view_all') && (
              <div className="seg" role="radiogroup" aria-label="تصفية">
                {([['', 'الكل'], ['pending', 'بانتظار المراجعة'], ['diff', 'فيها فرق']] as const).map(([k, l]) => (
                  <button key={k} type="button" role="radio" aria-checked={filter === k} className="seg__btn" onClick={() => { setFilter(k); setP(1); }}>{l}</button>
                ))}
              </div>
            )}
          </div>
          <div className="tscroll"><table className="stable stable--always">
            <thead><tr><th>#</th><th>الكاشير</th><th>الفرع</th><th>الفتح</th><th>الإغلاق</th><th className="num">افتتاحي</th><th className="num">المتوقع</th><th className="num">المعدود</th><th className="num">الفرق</th><th>المراجعة</th><th></th></tr></thead>
            <tbody>{list?.data.map((s) => (
              <tr key={s.id}>
                <td>{s.id}</td><td>{s.user?.name}</td><td>{s.branch?.name}</td><td>{fmt(s.opened_at)}</td><td>{s.status === 'open' ? <span className="badge badge--partial">مفتوحة</span> : fmt(s.closed_at)}</td>
                <td className="num">{money.format(s.opening_cash)}</td><td className="num">{s.expected_cash != null ? money.format(s.expected_cash) : '—'}</td>
                <td className="num">{s.counted_cash != null ? money.format(s.counted_cash) : '—'}</td>
                <td className={`num ${(s.difference ?? 0) < 0 ? 'neg' : (s.difference ?? 0) > 0 ? 'amt-pos' : ''}`}><b>{s.difference != null ? money.format(s.difference) : '—'}</b></td>
                <td>{s.reviewed_at ? <span className="badge badge--paid" title={s.review_notes ?? ''}>راجعها {s.reviewer?.name}</span> : s.status === 'closed' ? <span className="badge badge--unpaid">بانتظار</span> : '—'}</td>
                <td><button type="button" className="btn btn--secondary btn--sm" onClick={() => shiftsApi.show(s.id).then(setDetail)}>التفاصيل</button></td>
              </tr>
            ))}</tbody>
          </table></div>
          {list && list.meta.last_page > 1 && (
            <nav className="spager"><button type="button" className="btn btn--secondary btn--sm" disabled={p <= 1} onClick={() => setP(p - 1)}>السابق</button>
              <span>صفحة {p} من {list.meta.last_page}</span><button type="button" className="btn btn--secondary btn--sm" disabled={p >= list.meta.last_page} onClick={() => setP(p + 1)}>التالي</button></nav>
          )}
        </section>
        {detail && <ShiftDialog s={detail} money={money} onClose={() => setDetail(null)} onReviewed={() => { setDetail(null); loadList(); }} />}
      </main>
    </div>
  );
}

function Breakdown({ s, money }: { s: ShiftSummary; money: Money }) {
  const b = s.breakdown;
  const rows: [string, number, string?][] = [
    ['الرصيد الافتتاحي', s.session.opening_cash],
    ['مبيعات كاش', b.sales_cash], ['مبيعات كي نت', b.sales_knet, 'knet'], ['مبيعات آجل', b.sales_credit, 'info'],
    ['تحصيلات كاش', b.receipts_cash], ['تحصيلات كي نت', b.receipts_knet, 'knet'],
    ['مرتجعات كاش', b.returns_cash], ['مرتجعات كي نت', b.returns_knet, 'knet'],
    ['إلغاء فواتير (استرداد)', b.voids], ['مصاريف الوردية', b.expenses], ['دفعات موردين', b.supplier_payments],
    ['شراء أجهزة مستعملة', b.used_purchases ?? 0],
  ];
  return (
    <>
      <section className="rcards">
        <div className="rcard"><span>الفواتير</span><b>{b.invoices}</b><small>{money.format(b.sales_total)}</small></div>
        <div className="rcard"><span>المرتجعات</span><b>{money.format(b.returns_total)}</b></div>
        <div className="rcard rcard--main"><span>الكاش المتوقع بالدرج</span><b>{money.format(s.expected_cash)}</b></div>
        {!!b.drawer_opens && <div className="rcard"><span>فتح الدرج بدون بيع</span><b>{b.drawer_opens}</b><small>مسجّل بالسبب في سجل الرقابة</small></div>}
      </section>
      <div className="kv">
        {rows.filter(([, v], i) => i === 0 || Math.abs(v) > 0.0005).map(([l, v, kind]) => (
          <div key={l} className={kind ? `shift-lines--${kind}` : ''}><span>{l}{kind === 'knet' ? ' (لا يدخل الدرج)' : kind === 'info' ? ' (ذمم)' : ''}</span><b className={v < 0 ? 'neg' : ''}>{money.format(v)}</b></div>
        ))}
        <div className="kv__grand"><span>المتوقع كاش</span><b>{money.format(s.expected_cash)}</b></div>
      </div>
    </>
  );
}

function ShiftDialog({ s, money, onClose, onReviewed }: { s: ShiftSummary; money: Money; onClose: () => void; onReviewed: () => void }) {
  const [notes, setNotes] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  const r = s.session;
  async function review() {
    setBusy(true);
    try { await shiftsApi.review(r.id, notes || undefined); onReviewed(); } catch (e) { setErr((e as ApiError).message); } finally { setBusy(false); }
  }
  function print() {
    const b = s.breakdown;
    printHtml(a4Report(`تقرير وردية #${r.id}`, `${escHtml(r.user?.name ?? '')} · ${escHtml(r.branch?.name ?? '')} · ${fmt(r.opened_at)} ← ${fmt(r.closed_at)}`,
      `<table><tbody>${([['الافتتاحي', r.opening_cash], ['مبيعات كاش', b.sales_cash], ['مبيعات كي نت', b.sales_knet], ['آجل', b.sales_credit], ['تحصيلات كاش', b.receipts_cash],
        ['مرتجعات كاش', b.returns_cash], ['مصاريف', b.expenses], ['المتوقع', s.expected_cash], ['المعدود', r.counted_cash ?? 0], ['الفرق', r.difference ?? 0]] as [string, number][])
        .map(([l, v]) => `<tr><td>${l}</td><td class="n">${plain(money, v)}</td></tr>`).join('')}</tbody></table>`));
  }
  return (
    <Dialog title={`وردية #${r.id} · ${r.user?.name ?? ''}`} onClose={onClose} wide
      footer={<>
        <button type="button" className="btn btn--secondary" onClick={print}>طباعة A4</button>
        {can('cash.review') && r.status === 'closed' && !r.reviewed_at && <Button onClick={review} loading={busy}>اعتماد المراجعة</Button>}
      </>}>
      {err && <Alert tone="error">{err}</Alert>}
      <Breakdown s={s} money={money} />
      {r.status === 'closed' && (
        <dl className="pinfo">
          <div><dt>المعدود</dt><dd>{money.format(r.counted_cash ?? 0)}</dd></div>
          <div><dt>الفرق</dt><dd className={(r.difference ?? 0) < 0 ? 'neg' : ''}><b>{money.format(r.difference ?? 0)}</b></dd></div>
          <div><dt>ملاحظات الكاشير</dt><dd>{r.notes ?? '—'}</dd></div>
          <div><dt>المراجعة</dt><dd>{r.reviewed_at ? `${r.reviewer?.name} · ${fmt(r.reviewed_at)} · ${r.review_notes ?? ''}` : 'لم تُراجع'}</dd></div>
        </dl>
      )}
      {can('cash.review') && r.status === 'closed' && !r.reviewed_at && (
        <div className="field"><label className="field__label" htmlFor="rv_n">ملاحظة المدير</label>
          <input id="rv_n" className="input" value={notes} onChange={(e) => setNotes(e.target.value)} placeholder="سبب العجز / الإجراء المتخذ" /></div>
      )}
    </Dialog>
  );
}
