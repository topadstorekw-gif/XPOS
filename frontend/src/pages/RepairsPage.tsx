import { useEffect, useState } from 'react';
import type { ApiError } from '../api/client';
import { posApi } from '../api/pos';
import { repairsApi, type RepairListFilter } from '../api/repairs';
import { useMoney } from '../auth/company';
import { can } from '../auth/RequireAuth';
import { getSession } from '../auth/session';
import { AppHeader, BackLink } from '../components/layout/AppHeader';
import { DEVICE, fmtDate, fmtDateTime, SCRAP, STATUS } from '../components/repairs/labels';
import { RepairIntakeDialog } from '../components/repairs/RepairIntakeDialog';
import { RepairTicketDialog } from '../components/repairs/RepairTicketDialog';
import { Alert } from '../components/ui/Alert';
import type { RepairCounts, RepairMeta, RepairRow, ScrapRow, ScrapStatus } from '../types/repairs';
import type { Page } from '../types/sales';
import { tt } from '../i18n';
import { Icon } from '../components/ui/Icon';
import { AppIcon } from '../components/ui/AppIcon';

type Tab = NonNullable<RepairListFilter['status']>;
const TABS: [Tab, string][] = [
  ['open', tt("المفتوحة")], ['received', tt("مستلم")], ['awaiting_approval', tt("بانتظار الموافقة")], ['in_repair', tt("قيد الإصلاح")],
  ['ready', tt("جاهز للتسليم")], ['delivered', tt("تم التسليم")], ['cancelled', tt("ملغي / مرفوض")], ['', tt("الكل")],
];

/** قسم الصيانة: repair tickets of this branch — intake, status chips, technician view, and the damaged-parts log. */
export function RepairsPage() {
  const money = useMoney();
  const me = getSession()?.user.id;
  const [view, setView] = useState<'tickets' | 'scraps'>('tickets');
  const [status, setStatus] = useState<Tab>('open');
  const [mine, setMine] = useState(false);
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [data, setData] = useState<Page<RepairRow> | null>(null);
  const [counts, setCounts] = useState<RepairCounts | null>(null);
  const [meta, setMeta] = useState<RepairMeta | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [reload, setReload] = useState(0);
  const [adding, setAdding] = useState(false);
  const [openId, setOpenId] = useState<number | null>(null);
  const [cashOpen, setCashOpen] = useState<boolean | null>(null);
  const [scrapState, setScrapState] = useState<ScrapStatus | ''>('pending');
  const [scraps, setScraps] = useState<Page<ScrapRow> | null>(null);
  const [scrapPage, setScrapPage] = useState(1);
  const [busy, setBusy] = useState<number | null>(null);

  useEffect(() => { repairsApi.meta().then(setMeta).catch(() => undefined); }, []);
  useEffect(() => {
    const tech = !!meta && !!me && meta.technicians.some((x) => x.id === me) && !can('repairs.cancel');
    if (tech) setMine(true);
  }, [meta, me]);
  useEffect(() => { setPage(1); }, [status, search, mine]);
  useEffect(() => {
    if (view !== 'tickets') return;
    const ac = new AbortController();
    const t = setTimeout(() => {
      setLoading(true);
      repairsApi.list({ status, search: search.trim(), mine }, page, ac.signal)
        .then((d) => { setData(d); setCounts(d.counts); setError(null); })
        .catch((e) => (e as Error).name !== 'AbortError' && setError((e as ApiError).message))
        .finally(() => setLoading(false));
    }, search ? 250 : 0);
    return () => { clearTimeout(t); ac.abort(); };
  }, [view, status, search, mine, page, reload]);
  useEffect(() => { setScrapPage(1); }, [scrapState]);
  useEffect(() => {
    if (view !== 'scraps') return;
    const ac = new AbortController();
    setLoading(true);
    repairsApi.scraps(scrapState, scrapPage, ac.signal)
      .then((d) => { setScraps(d); setError(null); })
      .catch((e) => (e as Error).name !== 'AbortError' && setError((e as ApiError).message))
      .finally(() => setLoading(false));
    return () => ac.abort();
  }, [view, scrapState, scrapPage, reload]);

  function checkCash() {
    if (can('cash.open_close')) posApi.cashSession().then((s) => setCashOpen(!!s)).catch(() => setCashOpen(null));
  }
  function openAdd() { setNotice(null); checkCash(); setAdding(true); }
  function openTicket(id: number) { setNotice(null); checkCash(); setOpenId(id); }

  async function decide(s: ScrapRow, approve: boolean) {
    setBusy(s.id);
    setError(null);
    try {
      await repairsApi.decideScrap(s.id, approve);
      setNotice(approve ? tt("تم اعتماد التالف") : tt("تم رفض التالف وإرجاع القطعة"));
      setReload((n) => n + 1);
    } catch (e) {
      setError((e as ApiError).message);
    } finally {
      setBusy(null);
    }
  }

  const pending = counts?.scraps_pending ?? 0;

  return (
    <div className="app">
      <AppHeader title={tt("قسم الصيانة")} back={<BackLink to="/apps" label={tt("رجوع للتطبيقات")} />} />
      <main className="sales used repairs">
        <div className="seg rep__view" role="radiogroup" aria-label={tt("العرض")}>
          <button type="button" role="radio" aria-checked={view === 'tickets'} className="seg__btn" onClick={() => setView('tickets')}>{tt("التذاكر")}</button>
          <button type="button" role="radio" aria-checked={view === 'scraps'} className="seg__btn" onClick={() => setView('scraps')}>
            {tt("سجل التالف")}{pending > 0 && <span className="rep__dot">{pending}</span>}
          </button>
        </div>

        {notice && <Alert tone="success">{notice}</Alert>}
        {error && <Alert tone="error">{error}</Alert>}

        {view === 'tickets' ? (
          <>
            <div className="used__bar">
              <input className="input" type="search" value={search} onChange={(e) => setSearch(e.target.value)} dir="auto"
                placeholder={tt("ابحث برقم التذكرة أو الجوال أو IMEI أو الموديل")} aria-label={tt("بحث في تذاكر الصيانة")} />
              {can('repairs.create') && <button type="button" className="btn btn--primary" onClick={openAdd}><Icon name="plus" size={18} />{tt("استلام جهاز")}</button>}
            </div>
            <div className="chips" role="tablist" aria-label={tt("الحالة")}>
              {TABS.map(([k, l]) => (
                <button key={k || 'all'} type="button" role="tab" aria-selected={status === k} className={`chip${status === k ? ' is-on' : ''}`} onClick={() => setStatus(k)}>
                  {l}{counts ? ` (${k ? counts[k] : counts.all})` : ''}
                </button>
              ))}
              <button type="button" aria-pressed={mine} className={`chip${mine ? ' is-on' : ''}`} onClick={() => setMine((m) => !m)}>{tt("تذاكري")}</button>
            </div>
            {loading && !data ? <p className="muted">{tt("جارٍ التحميل…")}</p> : data && data.data.length === 0 ? (
              <p className="muted">{search ? tt("لا توجد تذاكر مطابقة.") : tt("لا توجد تذاكر في هذه الحالة.")}</p>
            ) : data && (
              <ul className="used__list">
                {data.data.map((r) => {
                  const [label, cls] = STATUS[r.status];
                  const late = r.promised_at && ['received', 'awaiting_approval', 'in_repair'].includes(r.status) && r.promised_at < new Date().toISOString().slice(0, 10);
                  return (
                    <li key={r.id} className="ucard rtc">
                      <button type="button" className="rtc__btn" onClick={() => openTicket(r.id)} aria-label={tt("فتح التذكرة {0}", r.number)}>
                        <span className="ucard__img rtc__ic" aria-hidden="true">{r.photo_urls[0] ? <img src={r.photo_urls[0]} alt="" loading="lazy" /> : <AppIcon id="repairs" size={56} />}</span>
                        <div className="ucard__body">
                          <div className="ucard__top"><b dir="auto">{DEVICE[r.device_type]} · {r.device_model}</b><span className={`badge ${cls}`}>{label}</span></div>
                          <div className="ucard__meta"><bdi>{r.number}</bdi> · {r.customer_name}{r.customer_phone && <> · <bdi>{r.customer_phone}</bdi></>}</div>
                          <div className="rtc__issue" dir="auto">{r.issue}</div>
                          <div className="ucard__money">
                            <span>{tt("الإجمالي")} <b>{money.format(r.totals.total)}</b></span>
                            {r.totals.deposit > 0 && <span>{tt("العربون")} <b>{money.format(r.totals.deposit)}</b></span>}
                            {r.totals.profit != null && r.status === 'delivered' && <span>{tt("الربح")} <b>{money.format(r.totals.profit)}</b></span>}
                          </div>
                          <div className="ucard__meta">
                            {r.technician ? tt("الفني: {0}", r.technician.name) : tt("بدون فني")}
                            {r.parts_count > 0 && <> · {tt("{0} قطعة", r.parts_count)}</>}
                            {' · '}<bdi>{fmtDateTime(r.created_at)}</bdi>
                            {r.promised_at && <> · <span className={late ? 'rtc__late' : ''}>{tt("التسليم")} <bdi>{fmtDate(r.promised_at)}</bdi></span></>}
                          </div>
                          {(r.customer_decision || r.scraps_pending > 0 || r.warranty) && (
                            <div className="rtc__flags">
                              {r.customer_decision === 'approved' && <span className="badge badge--avail">{tt("وافق العميل")}</span>}
                              {r.customer_decision === 'rejected' && <span className="badge badge--ret">{tt("رفض العميل")}</span>}
                              {r.scraps_pending > 0 && <span className="badge badge--wait">{tt("تالف بانتظار الاعتماد")}</span>}
                              {r.warranty && <span className={`badge ${r.warranty.active ? 'badge--avail' : 'badge--sold'}`}>{r.warranty.active ? tt("ضمان حتى {0}", fmtDate(r.warranty.until)) : tt("الضمان منتهي")}</span>}
                            </div>
                          )}
                        </div>
                      </button>
                    </li>
                  );
                })}
              </ul>
            )}
            {data && data.meta.last_page > 1 && (
              <nav className="spager" aria-label={tt("الصفحات")}>
                <button type="button" className="btn btn--secondary btn--sm" disabled={page <= 1 || loading} onClick={() => setPage((p) => p - 1)}>{tt("السابق")}</button>
                <span>{tt("صفحة")} {data.meta.current_page} {tt("من")} {data.meta.last_page} · {tt("{0} تذكرة", data.meta.total)}</span>
                <button type="button" className="btn btn--secondary btn--sm" disabled={page >= data.meta.last_page || loading} onClick={() => setPage((p) => p + 1)}>{tt("التالي")}</button>
              </nav>
            )}
          </>
        ) : (
          <>
            <div className="chips" role="tablist" aria-label={tt("الحالة")}>
              {([['pending', tt("بانتظار الاعتماد")], ['approved', tt("معتمد")], ['rejected', tt("مرفوض")], ['', tt("الكل")]] as [ScrapStatus | '', string][]).map(([k, l]) => (
                <button key={k || 'all'} type="button" role="tab" aria-selected={scrapState === k} className={`chip${scrapState === k ? ' is-on' : ''}`} onClick={() => setScrapState(k)}>{l}</button>
              ))}
            </div>
            <p className="muted">{tt("القطع التي تلفت أثناء التركيب: تُخصم من المخزون بعد الاعتماد، وتُحمّل تكلفتها على ربح التذكرة وتُسجل باسم الفني.")}</p>
            {loading && !scraps ? <p className="muted">{tt("جارٍ التحميل…")}</p> : scraps && scraps.data.length === 0 ? (
              <p className="muted">{tt("لا يوجد تالف.")}</p>
            ) : scraps && (
              <ul className="used__list">
                {scraps.data.map((s) => (
                  <li key={s.id} className="ucard">
                    <span className="ucard__img" aria-hidden="true"><Icon name="alert" size={30} /></span>
                    <div className="ucard__body">
                      <div className="ucard__top"><b dir="auto">{s.product.name}</b><span className={`badge ${SCRAP[s.status][1]}`}>{SCRAP[s.status][0]}</span></div>
                      <div className="ucard__meta">
                        {tt("الكمية")} <bdi>{s.quantity}</bdi>{s.total_cost != null && <> · {tt("التكلفة")} <b>{money.format(s.total_cost)}</b></>} · {s.reason}
                      </div>
                      <div className="ucard__meta">
                        {s.ticket && <button type="button" className="link-btn" onClick={() => openTicket(s.ticket!.id)}><bdi>{s.ticket.number}</bdi> · {s.ticket.device_model}</button>}
                        {' · '}{tt("الفني: {0}", s.technician?.name ?? s.user ?? '—')} · <bdi>{fmtDateTime(s.created_at)}</bdi>{s.branch && ` · ${s.branch}`}
                      </div>
                      {s.decider && <div className="ucard__meta">{tt("القرار بواسطة {0}", s.decider)} · <bdi>{fmtDateTime(s.decided_at)}</bdi>{s.decision_notes && ` · ${s.decision_notes}`}</div>}
                      {s.status === 'pending' && can('repairs.scrap_approve') && (
                        <div className="ucard__act">
                          <button type="button" className="btn btn--primary btn--sm" disabled={busy !== null} onClick={() => void decide(s, true)}>{tt("اعتماد")}</button>
                          <button type="button" className="btn btn--secondary btn--sm" disabled={busy !== null} onClick={() => void decide(s, false)}>{tt("رفض")}</button>
                        </div>
                      )}
                    </div>
                  </li>
                ))}
              </ul>
            )}
            {scraps && scraps.meta.last_page > 1 && (
              <nav className="spager" aria-label={tt("الصفحات")}>
                <button type="button" className="btn btn--secondary btn--sm" disabled={scrapPage <= 1 || loading} onClick={() => setScrapPage((p) => p - 1)}>{tt("السابق")}</button>
                <span>{tt("صفحة")} {scraps.meta.current_page} {tt("من")} {scraps.meta.last_page}</span>
                <button type="button" className="btn btn--secondary btn--sm" disabled={scrapPage >= scraps.meta.last_page || loading} onClick={() => setScrapPage((p) => p + 1)}>{tt("التالي")}</button>
              </nav>
            )}
          </>
        )}
      </main>
      {adding && (
        <RepairIntakeDialog money={money} meta={meta} cashOpen={cashOpen} onClose={() => setAdding(false)}
          onSaved={(t) => { setAdding(false); setNotice(tt("تم استلام الجهاز — تذكرة {0}.", t.number)); setStatus('open'); setReload((n) => n + 1); setOpenId(t.id); }} />
      )}
      {openId !== null && (
        <RepairTicketDialog id={openId} money={money} meta={meta} cashOpen={cashOpen} onClose={() => setOpenId(null)} onChanged={() => setReload((n) => n + 1)} />
      )}
    </div>
  );
}
