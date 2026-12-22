import { useEffect, useState } from 'react';
import type { ApiError } from '../../api/client';
import { reportsApi } from '../../api/admin';
import { repairsApi } from '../../api/repairs';
import type { Money } from '../../auth/company';
import { tt } from '../../i18n';
import type { CashierOption } from '../../types/admin';
import type { RepairMeta, RepairReport } from '../../types/repairs';
import { isoDate, printHtml } from '../../utils/print';
import { a4Report, escHtml } from '../../utils/report';
import { Alert } from '../ui/Alert';
import { STATUS } from './labels';

const plain = (money: Money, n: number) => money.format(n).replace(/[\u2066\u2069]/g, '');

/** التقارير ← الصيانة: delivered tickets (labor, parts, cost, net profit), by technician, direct spare-part sales, scrap, open tickets. */
export function RepairsReport({ money, branchId, branchName, branchSel }: { money: Money; branchId: string; branchName: string; branchSel: React.ReactNode }) {
  const today = new Date();
  const [from, setFrom] = useState(isoDate(new Date(today.getFullYear(), today.getMonth(), 1)));
  const [to, setTo] = useState(isoDate(today));
  const [cashiers, setCashiers] = useState<CashierOption[] | null>(null);
  const [meta, setMeta] = useState<RepairMeta | null>(null);
  const [userId, setUserId] = useState('');
  const [techId, setTechId] = useState('');
  const [data, setData] = useState<RepairReport | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => { repairsApi.meta().then(setMeta).catch(() => setMeta(null)); }, []);
  useEffect(() => {
    let alive = true;
    setCashiers(null);
    setUserId('');
    reportsApi.cashiers(branchId).then((c) => alive && setCashiers(c)).catch(() => alive && setCashiers([]));
    return () => { alive = false; };
  }, [branchId]);
  useEffect(() => {
    let alive = true;
    setError(null);
    setData(null);
    repairsApi.report({ from, to, branch_id: branchId ? Number(branchId) : '', user_id: userId ? Number(userId) : '', technician_id: techId ? Number(techId) : '' })
      .then((r) => alive && setData(r)).catch((e) => alive && setError((e as ApiError).message));
    return () => { alive = false; };
  }, [from, to, branchId, userId, techId]);

  const cashier = cashiers?.find((c) => String(c.id) === userId)?.name;
  const tech = meta?.technicians.find((x) => String(x.id) === techId)?.name;
  const who = [cashier && tt("الكاشير: {0}", cashier), tech && tt("الفني: {0}", tech)].filter(Boolean).join(' · ') || tt("الكل");
  const t = data?.tickets;
  const net = t && data ? t.profit + data.parts_sales.profit : 0;

  function print() {
    if (!data || !t) return;
    const row = (a: string, b: string) => `<tr><td>${escHtml(a)}</td><td class="n">${escHtml(b)}</td></tr>`;
    const body = `<h2>${escHtml(tt("تذاكر الصيانة المسلّمة"))}</h2><table><tbody>${[
      row(tt("عدد التذاكر"), String(t.tickets)), row(tt("الإيراد"), plain(money, t.revenue)), row(tt("أجور الصيانة"), plain(money, t.labor)),
      row(tt("قطع على التذاكر"), plain(money, t.parts_sales)), row(tt("الخصومات"), plain(money, t.discounts)), row(tt("تكلفة القطع والتالف"), plain(money, t.cost)),
      row(tt("صافي ربح الصيانة"), plain(money, t.profit)),
    ].join('')}</tbody></table>`
      + (data.by_technician.length ? `<h2>${escHtml(tt("حسب الفني"))}</h2><table><thead><tr><th>${escHtml(tt("الفني"))}</th><th class="n">${escHtml(tt("التذاكر"))}</th><th class="n">${escHtml(tt("الإيراد"))}</th><th class="n">${escHtml(tt("الربح"))}</th></tr></thead><tbody>${
        data.by_technician.map((r) => `<tr><td>${escHtml(r.name ?? tt("بدون فني"))}</td><td class="n">${r.tickets}</td><td class="n">${plain(money, r.revenue)}</td><td class="n">${plain(money, r.profit)}</td></tr>`).join('')}</tbody></table>` : '')
      + `<h2>${escHtml(tt("بيع قطع الغيار المباشر"))}</h2><table><tbody>${[row(tt("الكمية"), String(data.parts_sales.quantity)), row(tt("المبيعات"), plain(money, data.parts_sales.sales)), row(tt("الربح"), plain(money, data.parts_sales.profit))].join('')}</tbody></table>`
      + `<h2>${escHtml(tt("التالف"))}</h2><table><tbody>${[row(tt("عدد السجلات"), String(data.scraps.count)), row(tt("التكلفة"), plain(money, data.scraps.cost))].join('')}</tbody></table>`;
    printHtml(a4Report(tt("تقرير الصيانة وقطع الغيار"), `${from} → ${to} · ${branchName} · ${who}`, body));
  }

  const shortcut = (k: 'today' | 'week' | 'month') => {
    const d = new Date();
    const start = k === 'today' ? d : k === 'week' ? new Date(d.getFullYear(), d.getMonth(), d.getDate() - ((d.getDay() + 1) % 7)) : new Date(d.getFullYear(), d.getMonth(), 1);
    setFrom(isoDate(start)); setTo(isoDate(d));
  };

  return (
    <>
      <div className="rbar">
        <div className="field"><label className="field__label" htmlFor="rr_from">{tt("من تاريخ")}</label><input id="rr_from" type="date" className="input" value={from} max={to} onChange={(e) => setFrom(e.target.value)} /></div>
        <div className="field"><label className="field__label" htmlFor="rr_to">{tt("إلى تاريخ")}</label><input id="rr_to" type="date" className="input" value={to} min={from} onChange={(e) => setTo(e.target.value)} /></div>
        <div className="rbar__who">
          {branchSel}
          <div className="field">
            <label className="field__label" htmlFor="rr_cashier">{tt("الكاشير")}</label>
            <select id="rr_cashier" className="input" value={userId} disabled={!cashiers} onChange={(e) => setUserId(e.target.value)}>
              <option value="">{cashiers ? tt("جميع الكاشيرية") : tt("جارٍ التحميل…")}</option>
              {cashiers?.map((c) => <option key={c.id} value={c.id}>{c.name}{c.role ? ` — ${c.role}` : ''}</option>)}
            </select>
          </div>
          <div className="field">
            <label className="field__label" htmlFor="rr_tech">{tt("الفني")}</label>
            <select id="rr_tech" className="input" value={techId} onChange={(e) => setTechId(e.target.value)}>
              <option value="">{tt("جميع الفنيين")}</option>
              {meta?.technicians.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
            </select>
          </div>
        </div>
        <div className="chips rbar__chips">
          <button type="button" className="chip" onClick={() => shortcut('today')}>{tt("اليوم")}</button>
          <button type="button" className="chip" onClick={() => shortcut('week')}>{tt("هذا الأسبوع")}</button>
          <button type="button" className="chip" onClick={() => shortcut('month')}>{tt("هذا الشهر")}</button>
        </div>
        <button type="button" className="btn btn--secondary" onClick={print} disabled={!data}>{tt("طباعة A4 / PDF")}</button>
      </div>
      {error && <Alert tone="error">{error}</Alert>}

      <h2 className="rwho">{tt("الصيانة")} · {who} <small>{branchName}</small></h2>
      <section className="rcards rcards--five">
        <div className="rcard"><span>{tt("التذاكر المسلّمة")}</span><b>{t ? t.tickets : '—'}</b><small>{t ? tt("متوسط التذكرة {0}", money.format(t.avg_ticket)) : ''}</small></div>
        <div className="rcard"><span>{tt("إيراد الصيانة")}</span><b>{t ? money.format(t.revenue) : '—'}</b><small>{t ? tt("أجور {0} · قطع {1}", money.format(t.labor), money.format(t.parts_sales)) : ''}</small></div>
        <div className="rcard"><span>{tt("تكلفة القطع والتالف")}</span><b>{t ? money.format(t.cost) : '—'}</b><small>{t && t.discounts > 0 ? tt("خصومات {0}", money.format(t.discounts)) : ''}</small></div>
        <div className={`rcard rcard--profit${t && t.profit < 0 ? ' is-neg' : ''}`}><span>{tt("صافي ربح الصيانة")}</span><b>{t ? money.format(t.profit) : '—'}</b><small>{tt("(الأجور + القطع − الخصم) − (التكلفة + التالف)")}</small></div>
        <div className={`rcard rcard--net${net < 0 ? ' is-neg' : ''}`}><span>{tt("الصيانة + بيع القطع")}</span><b>{data ? money.format(net) : '—'}</b><small>{data ? tt("بيع قطع مباشر: ربح {0}", money.format(data.parts_sales.profit)) : ''}</small></div>
      </section>

      {data && (
        <>
          <section className="pbox">
            <h2 className="pbox__title">{tt("حسب الفني")} <span>{data.by_technician.length}</span></h2>
            {!data.by_technician.length ? <p className="muted pbox__empty">{tt("لا توجد تذاكر مسلّمة في هذه الفترة.")}</p> : (
              <div className="tscroll"><table className="stable stable--always">
                <thead><tr><th>{tt("الفني")}</th><th className="num">{tt("التذاكر")}</th><th className="num">{tt("الأجور")}</th><th className="num">{tt("القطع")}</th><th className="num">{tt("الإيراد")}</th><th className="num">{tt("الربح")}</th></tr></thead>
                <tbody>{data.by_technician.map((r) => (
                  <tr key={r.technician_id ?? 0}>
                    <td><b>{r.name ?? tt("بدون فني")}</b></td><td className="num">{r.tickets}</td><td className="num">{money.format(r.labor)}</td>
                    <td className="num">{money.format(r.parts_sales)}</td><td className="num">{money.format(r.revenue)}</td>
                    <td className={`num${r.profit < 0 ? ' due' : ' rsold__profit'}`}>{money.format(r.profit)}</td>
                  </tr>
                ))}</tbody>
              </table></div>
            )}
          </section>

          <section className="pbox">
            <h2 className="pbox__title">{tt("بيع قطع الغيار المباشر")} <span>{money.format(data.parts_sales.sales)}</span></h2>
            <p className="muted">{tt("الكمية {0} · التكلفة {1} · الربح {2}", data.parts_sales.quantity, money.format(data.parts_sales.cost), money.format(data.parts_sales.profit))}</p>
            {data.top_parts.length > 0 && (
              <div className="tscroll"><table className="stable stable--always">
                <thead><tr><th>{tt("القطعة")}</th><th className="num">{tt("الكمية")}</th><th className="num">{tt("المبيعات")}</th><th className="num">{tt("الربح")}</th></tr></thead>
                <tbody>{data.top_parts.map((p) => (
                  <tr key={p.product_id}><td><bdi>{p.name}</bdi></td><td className="num">{p.quantity}</td><td className="num">{money.format(p.sales)}</td><td className="num">{money.format(p.profit)}</td></tr>
                ))}</tbody>
              </table></div>
            )}
          </section>

          <section className="pbox">
            <h2 className="pbox__title">{tt("التالف المعتمد")} <span>{money.format(data.scraps.cost)}</span></h2>
            <p className="muted">{tt("{0} سجل · {1} قطعة", data.scraps.count, data.scraps.quantity)}</p>
            {data.scraps.by_technician.length > 0 && (
              <ul className="rsold-list">
                {data.scraps.by_technician.map((s, i) => <li key={i}><b>{s.name ?? tt("بدون فني")}</b><b className="rsold-list__sales">{money.format(s.cost)}</b><small>{tt("{0} سجل", s.count)}</small></li>)}
              </ul>
            )}
          </section>

          <section className="pbox">
            <h2 className="pbox__title">{tt("التذاكر المفتوحة الآن")}</h2>
            <div className="rtc__flags">
              {(Object.keys(data.open) as (keyof RepairReport['open'])[]).map((k) => <span key={k} className={`badge ${STATUS[k][1]}`}>{STATUS[k][0]}: {data.open[k]}</span>)}
              <span className="badge badge--ret">{tt("ملغاة في الفترة: {0}", data.cancelled)}</span>
            </div>
          </section>
        </>
      )}
    </>
  );
}
