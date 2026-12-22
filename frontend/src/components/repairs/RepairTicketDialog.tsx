import { useEffect, useState } from 'react';
import type { ApiError } from '../../api/client';
import { repairsApi } from '../../api/repairs';
import { salesApi } from '../../api/sales';
import type { Money } from '../../auth/company';
import { can } from '../../auth/RequireAuth';
import { lang, tt } from '../../i18n';
import { deviceCodesText } from '../../lib/deviceCodes';
import type { OverrideLine } from '../../types/pos';
import type { RepairMeta, RepairPart, RepairStatus, RepairTicket } from '../../types/repairs';
import { openExternal, printHtml } from '../../utils/print';
import { OverrideDialog } from '../pos/OverrideDialog';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { CHECK_VALUES, CHECKS, DEVICE, fmtDate, fmtDateTime, PART, SCRAP, STATUS } from './labels';
import { RepairDeliverDialog } from './RepairDeliverDialog';
import { RepairAskDialog } from './RepairAskDialog';
import { RepairPartDialog } from './RepairPartDialog';
import { Icon } from '../ui/Icon';

const NEXT_LABEL: Partial<Record<RepairStatus, string>> = {
  awaiting_approval: tt("بانتظار موافقة العميل"),
  in_repair: tt("بدء الإصلاح"),
  ready: tt("اكتمل الإصلاح — جاهز للتسليم"),
  received: tt("إرجاع للفحص"),
};

const ACTIONS: Record<string, string> = {
  'repair.created': tt("فتح التذكرة"), 'repair.updated': tt("تعديل التذكرة"), 'repair.status': tt("تغيير الحالة"),
  'repair.quote_sent': tt("إرسال عرض السعر"), 'repair.customer_decision': tt("قرار العميل من الرابط"), 'repair.part_reserved': tt("حجز قطعة"),
  'repair.part_released': tt("إلغاء حجز قطعة"), 'repair.part_price': tt("تعديل سعر قطعة"), 'repair.parts_consumed': tt("خصم القطع من المخزون"),
  'repair.scrap_reported': tt("تسجيل تالف"), 'repair.scrap_approved': tt("اعتماد تالف"), 'repair.scrap_rejected': tt("رفض تالف"),
  'repair.deposit': tt("عربون إضافي"), 'repair.delivered': tt("التسليم والفاتورة"), 'repair.cancelled': tt("إلغاء التذكرة"),
};

/** Ticket screen: device & intake, parts (reserve / price / scrap / remove), quote by WhatsApp, status, deposit, delivery, cancel, audit. */
export function RepairTicketDialog({ id, money, meta, cashOpen, onChanged, onClose }: {
  id: number; money: Money; meta: RepairMeta | null; cashOpen: boolean | null; onChanged: () => void; onClose: () => void;
}) {
  const [t, setT] = useState<RepairTicket | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [adding, setAdding] = useState(false);
  const [delivering, setDelivering] = useState(false);
  const [edit, setEdit] = useState<{ diagnosis: string; technician_id: string; labor: string; discount: string; promised_at: string; notes: string } | null>(null);
  const [ask, setAsk] = useState<{ lines: OverrideLine[]; resolve: (t: string | null) => void } | null>(null);
  const [photo, setPhoto] = useState<string | null>(null);
  const [act, setAct] = useState<{ kind: 'price' | 'scrap'; part: RepairPart } | { kind: 'deposit' | 'cancel' } | null>(null);

  useEffect(() => {
    const ac = new AbortController();
    repairsApi.show(id, ac.signal).then(setT).catch((e) => (e as Error).name !== 'AbortError' && setError((e as ApiError).message));
    return () => ac.abort();
  }, [id]);

  async function run(key: string, fn: () => Promise<RepairTicket | void>, ok?: string) {
    setBusy(key);
    setError(null);
    setNotice(null);
    try {
      const r = await fn();
      if (r) setT(r);
      if (ok) setNotice(ok);
      onChanged();
    } catch (e) {
      setError((e as ApiError).message);
    } finally {
      setBusy(null);
    }
  }

  if (!t) {
    return (
      <Dialog title={tt("تذكرة صيانة")} onClose={onClose} xl>
        {error ? <Alert tone="error">{error}</Alert> : <p className="muted">{tt("جارٍ التحميل…")}</p>}
      </Dialog>
    );
  }

  const open = ['received', 'awaiting_approval', 'in_repair', 'ready'].includes(t.status);
  const editable = ['received', 'awaiting_approval', 'in_repair'].includes(t.status);
  const [label, cls] = STATUS[t.status];
  const tot = t.totals;
  const live = t.parts.filter((p) => p.status === 'reserved' || p.status === 'consumed');
  const old = t.parts.filter((p) => p.status === 'released' || p.status === 'scrapped');

  function startEdit() {
    if (!t) return;
    setEdit({ diagnosis: t.diagnosis ?? '', technician_id: t.technician ? String(t.technician.id) : '', labor: String(t.totals.labor), discount: String(t.totals.discount),
      promised_at: t.promised_at ?? '', notes: t.notes ?? '' });
  }

  function saveEdit() {
    if (!t || !edit) return;
    const body: Record<string, unknown> = { diagnosis: edit.diagnosis.trim() || null, labor: Number(edit.labor || 0), promised_at: edit.promised_at || null, notes: edit.notes.trim() || null,
      technician_id: edit.technician_id ? Number(edit.technician_id) : null };
    if (can('repairs.price')) body.discount = Number(edit.discount || 0);
    void run('edit', async () => { const r = await repairsApi.update(t.id, body); setEdit(null); return r; }, tt("تم الحفظ."));
  }

  async function sendQuote() {
    if (!t) return;
    await run('quote', async () => {
      const q = await repairsApi.quote(t.id, lang);
      if (q.phone) openExternal(q.whatsapp_url);
      else await navigator.clipboard?.writeText(q.url).catch(() => undefined);
      return repairsApi.show(t.id);
    }, tt("تم تجهيز عرض السعر — بانتظار موافقة العميل"));
  }

  /** price change: below cost → the manager approves on this screen, then the same request goes through once */
  async function savePrice(p: RepairPart, price: number) {
    if (!t) return;
    let r: RepairTicket;
    try {
      r = await repairsApi.updatePart(t.id, p.id, price);
    } catch (e) {
      const err = e as ApiError;
      if (err.code !== 'manager_override_required') throw err;
      const token = await new Promise<string | null>((resolve) => setAsk({ lines: (err.context?.lines ?? []) as OverrideLine[], resolve }));
      setAsk(null);
      if (!token) throw err;
      r = await repairsApi.updatePart(t.id, p.id, price, token);
    }
    done(r, tt("تم تعديل السعر."));
  }

  function done(r: RepairTicket, msg: string) {
    setAct(null);
    setT(r);
    setError(null);
    setNotice(msg);
    onChanged();
  }

  function decide(scrapId: number, approve: boolean) {
    if (!t) return;
    void run(`dec${scrapId}`, async () => { await repairsApi.decideScrap(scrapId, approve); return repairsApi.show(t.id); }, approve ? tt("تم اعتماد التالف") : tt("تم رفض التالف وإرجاع القطعة"));
  }

  const printTicket = () => void run('print', async () => printHtml(await repairsApi.print(t.id)));
  const printInvoice = () => t.invoice && void run('inv', async () => printHtml(await salesApi.document(t.invoice!.id, '80mm')));

  return (
    <Dialog title={tt("تذكرة {0}", t.number)} onClose={onClose} xl>
      <div className="rtk">
        {error && <Alert tone="error">{error}</Alert>}
        {notice && <Alert tone="success">{notice}</Alert>}
        {t.customer_decision === 'rejected' && t.status === 'awaiting_approval' && <Alert tone="warning">{tt("رفض العميل عرض السعر من الرابط — ألغِ التذكرة أو أرسل عرضاً جديداً.")}</Alert>}
        {t.customer_decision === 'approved' && t.approved_via === 'link' && <Alert tone="success">{tt("وافق العميل على عرض السعر من الرابط {0}", fmtDateTime(t.customer_decided_at))}</Alert>}
        {t.scraps_pending > 0 && <Alert tone="warning">{tt("يوجد {0} قطعة تالفة بانتظار الاعتماد", t.scraps_pending)}</Alert>}

        <section className="rtk__head">
          <div className="rtk__title">
            <span className={`badge ${cls}`}>{label}</span>
            <b dir="auto">{DEVICE[t.device_type]} · {t.device_model}</b>
          </div>
          <div className="ucard__codes">{deviceCodesText(t)}</div>
          <dl className="rtk__kv">
            <div><dt>{tt("العميل")}</dt><dd>{t.customer_name}{t.customer_phone && <> · <a href={`tel:${t.customer_phone}`} dir="ltr">{t.customer_phone}</a></>}</dd></div>
            <div><dt>{tt("الفني")}</dt><dd>{t.technician?.name ?? '—'}</dd></div>
            <div><dt>{tt("الاستلام")}</dt><dd><bdi>{fmtDateTime(t.created_at)}</bdi> · {t.user}</dd></div>
            {t.promised_at && <div><dt>{tt("موعد التسليم")}</dt><dd><bdi>{fmtDate(t.promised_at)}</bdi></dd></div>}
            {t.passcode && <div><dt>{tt("رمز القفل")}</dt><dd dir="ltr">{t.passcode}</dd></div>}
            {t.accessories && <div><dt>{tt("الملحقات")}</dt><dd>{t.accessories}</dd></div>}
            <div><dt>{tt("الفرع")}</dt><dd>{t.branch?.name}</dd></div>
          </dl>
          <p className="rtk__issue"><b>{tt("العطل:")}</b> {t.issue}</p>
          {Object.keys(t.checklist).length > 0 && (
            <ul className="rtk__checks" aria-label={tt("فحص الاستلام")}>
              {Object.entries(t.checklist).map(([k, v]) => {
                const m = CHECK_VALUES.find(([x]) => x === v);
                return <li key={k} className={`rtk__check rtk__check--${v}`}>{m?.[1]} {CHECKS[k as keyof typeof CHECKS] ?? k}</li>;
              })}
            </ul>
          )}
          {t.photo_urls.length > 0 && (
            <div className="uform__photos">
              {t.photo_urls.map((u, i) => <button type="button" key={u} className="rtk__photo" onClick={() => setPhoto(u)} aria-label={tt("صورة {0}", i + 1)}><img src={u} alt="" loading="lazy" /></button>)}
            </div>
          )}
          {t.diagnosis && <p className="rtk__issue"><b>{tt("نتيجة الفحص:")}</b> {t.diagnosis}</p>}
          {t.notes && <p className="muted">{t.notes}</p>}
        </section>

        <section className="rtk__sec">
          <div className="rtk__sechead">
            <h3>{tt("قطع الغيار")}</h3>
            {editable && can('repairs.parts') && <button type="button" className="btn btn--secondary btn--sm" onClick={() => setAdding(true)}>{tt("＋ إضافة قطعة")}</button>}
          </div>
          {live.length === 0 ? <p className="muted">{tt("لا توجد قطع على هذه التذكرة")}</p> : (
            <ul className="rparts">
              {live.map((p) => {
                const [pl, pc] = PART[p.status];
                return (
                  <li key={p.id}>
                    <div className="rparts__main">
                      <b dir="auto">{p.product.name}</b>
                      <span className={`badge ${pc}`}>{pl}</span>
                    </div>
                    <div className="rparts__money">
                      <bdi>{p.quantity} × {money.format(p.unit_price)}</bdi> = <b>{money.format(p.total)}</b>
                      {p.unit_cost != null && <small className="muted"> · {tt("التكلفة")} {money.format(p.unit_cost)}</small>}
                    </div>
                    {editable && p.status === 'reserved' && (
                      <div className="ucard__act">
                        {can('repairs.price') && <button type="button" className="btn btn--secondary btn--sm" disabled={!!busy} onClick={() => setAct({ kind: 'price', part: p })}>{tt("السعر")}</button>}
                        {can('repairs.scrap') && <button type="button" className="btn btn--secondary btn--sm" disabled={!!busy} onClick={() => setAct({ kind: 'scrap', part: p })}>{tt("تالف")}</button>}
                        {can('repairs.parts') && <button type="button" className="btn btn--secondary btn--sm" disabled={!!busy} onClick={() => void run(`rm${p.id}`, () => repairsApi.removePart(t.id, p.id), tt("أُلغي حجز القطعة ورجعت للمخزون المتاح."))}>{tt("إزالة")}</button>}
                      </div>
                    )}
                  </li>
                );
              })}
            </ul>
          )}
          {old.length > 0 && (
            <details className="rtk__old"><summary>{tt("قطع أُزيلت أو تلفت ({0})", old.length)}</summary>
              <ul className="rparts rparts--old">{old.map((p) => <li key={p.id}><span dir="auto">{p.product.name}</span> · <bdi>{p.quantity}</bdi> · <span className={`badge ${PART[p.status][1]}`}>{PART[p.status][0]}</span></li>)}</ul>
            </details>
          )}
          {t.scraps.length > 0 && (
            <>
              <h4>{tt("سجل التالف")}</h4>
              <ul className="rparts">
                {t.scraps.map((s) => (
                  <li key={s.id}>
                    <div className="rparts__main"><b dir="auto">{s.product}</b><span className={`badge ${SCRAP[s.status][1]}`}>{SCRAP[s.status][0]}</span></div>
                    <div className="ucard__meta"><bdi>{s.quantity}</bdi> · {s.reason} · {s.technician ?? s.user}{s.unit_cost != null && <> · {money.format(s.unit_cost * s.quantity)}</>}{s.decider && <> · {tt("بواسطة")} {s.decider}</>}</div>
                    {s.status === 'pending' && can('repairs.scrap_approve') && (
                      <div className="ucard__act">
                        <button type="button" className="btn btn--primary btn--sm" disabled={!!busy} onClick={() => decide(s.id, true)}>{tt("اعتماد")}</button>
                        <button type="button" className="btn btn--secondary btn--sm" disabled={!!busy} onClick={() => decide(s.id, false)}>{tt("رفض")}</button>
                      </div>
                    )}
                  </li>
                ))}
              </ul>
            </>
          )}
        </section>

        <section className="rtk__sec">
          <h3>{tt("الحساب")}</h3>
          <dl className="rsum">
            <div><dt>{tt("القطع")}</dt><dd>{money.format(tot.parts_total)}</dd></div>
            <div><dt>{tt("أجور الصيانة")}</dt><dd>{money.format(tot.labor)}</dd></div>
            {tot.discount > 0 && <div><dt>{tt("الخصم")}</dt><dd>-{money.format(tot.discount)}</dd></div>}
            <div className="rsum__total"><dt>{tt("الإجمالي")}</dt><dd>{money.format(tot.total)}</dd></div>
            <div><dt>{tt("العربون")}</dt><dd>{money.format(tot.deposit)}</dd></div>
            {open && <div className="rsum__total"><dt>{tt("المتبقي عند التسليم")}</dt><dd>{money.format(tot.remaining)}</dd></div>}
            {tot.profit != null && (
              <>
                <div><dt>{tt("تكلفة القطع")}</dt><dd>{money.format(tot.parts_cost ?? 0)}</dd></div>
                {(tot.scrap_cost ?? 0) > 0 && <div><dt>{tt("تكلفة التالف")}</dt><dd>{money.format(tot.scrap_cost ?? 0)}</dd></div>}
                <div className={`rsum__total${tot.profit < 0 ? ' rsum__loss' : ''}`}><dt>{tt("صافي ربح التذكرة")}</dt><dd>{money.format(tot.profit)}</dd></div>
              </>
            )}
          </dl>
          {t.invoice_full && (
            <p className="ucard__meta">{tt("فاتورة")} <bdi>{t.invoice_full.number}</bdi> · {tt("المدفوع")} {money.format(t.invoice_full.paid_amount)}{t.invoice_full.due_amount > 0 && <> · {tt("آجل")} {money.format(t.invoice_full.due_amount)}</>} · {t.delivered_by}</p>
          )}
          {t.warranty && (
            <p className={`rtk__war${t.warranty.active ? '' : ' is-off'}`}>{tt("ضمان {0} يوم حتى", t.warranty.days)} <bdi>{fmtDate(t.warranty.until)}</bdi>{t.warranty.active ? tt(" · متبقي {0} يوم", t.warranty.days_left) : tt(" · منتهي")}{t.warranty.terms && <><br /><small>{t.warranty.terms}</small></>}</p>
          )}
          {t.cancel_reason && <p className="rtk__war is-off">{tt("سبب الإلغاء:")} {t.cancel_reason} · {t.cancelled_by}</p>}
        </section>

        {edit && (
          <section className="rtk__sec">
            <h3>{tt("تعديل التذكرة")}</h3>
            <div className="uform__grid">
              <div className="field" style={{ gridColumn: '1 / -1' }}>
                <label className="field__label" htmlFor="re_diag">{tt("نتيجة الفحص (تظهر للعميل في عرض السعر)")}</label>
                <textarea id="re_diag" className="input" rows={3} value={edit.diagnosis} onChange={(e) => setEdit({ ...edit, diagnosis: e.target.value })} />
              </div>
              <div className="field">
                <label className="field__label" htmlFor="re_tech">{tt("الفني المسؤول")}</label>
                <select id="re_tech" className="select" value={edit.technician_id} onChange={(e) => setEdit({ ...edit, technician_id: e.target.value })}>
                  <option value="">—</option>
                  {(meta?.technicians ?? []).map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
                </select>
              </div>
              <div className="field">
                <label className="field__label" htmlFor="re_labor">{tt("أجور الصيانة ({0})", money.currency)}</label>
                <input id="re_labor" className="input input--ltr" inputMode="decimal" value={edit.labor} onChange={(e) => setEdit({ ...edit, labor: e.target.value })} />
              </div>
              {can('repairs.price') && (
                <div className="field">
                  <label className="field__label" htmlFor="re_disc">{tt("الخصم ({0})", money.currency)}</label>
                  <input id="re_disc" className="input input--ltr" inputMode="decimal" value={edit.discount} onChange={(e) => setEdit({ ...edit, discount: e.target.value })} />
                </div>
              )}
              <div className="field">
                <label className="field__label" htmlFor="re_prom">{tt("موعد التسليم المتوقع")}</label>
                <input id="re_prom" className="input input--ltr" type="date" value={edit.promised_at} onChange={(e) => setEdit({ ...edit, promised_at: e.target.value })} />
              </div>
              <div className="field">
                <label className="field__label" htmlFor="re_notes">{tt("ملاحظات")}</label>
                <input id="re_notes" className="input" value={edit.notes} onChange={(e) => setEdit({ ...edit, notes: e.target.value })} />
              </div>
            </div>
            <div className="ucard__act">
              <Button loading={busy === 'edit'} onClick={saveEdit}>{tt("حفظ")}</Button>
              <Button variant="secondary" onClick={() => setEdit(null)}>{tt("إلغاء")}</Button>
            </div>
          </section>
        )}

        <section className="rtk__actions">
          {open && can('repairs.manage') && !edit && <button type="button" className="btn btn--secondary" onClick={startEdit}>{tt("تعديل / تشخيص")}</button>}
          {open && can('repairs.manage') && t.next.filter((s) => s !== 'awaiting_approval').map((s) => (
            <Button key={s} variant={s === 'ready' || (s === 'in_repair' && t.status !== 'ready') ? 'primary' : 'secondary'} loading={busy === `st${s}`}
              onClick={() => void run(`st${s}`, () => repairsApi.status(t.id, s), s === 'ready' ? tt("اكتمل الإصلاح: خُصمت القطع من المخزون.") : tt("تم تحديث الحالة."))}>
              {s === 'in_repair' && t.status === 'ready' ? tt("إرجاع لقيد الإصلاح") : NEXT_LABEL[s] ?? STATUS[s][0]}
            </Button>
          ))}
          {editable && can('repairs.manage') && (
            <Button variant="secondary" loading={busy === 'quote'} onClick={() => void sendQuote()}>{tt("إرسال عرض السعر واتساب")}</Button>
          )}
          {open && <button type="button" className="btn btn--secondary" onClick={() => { void navigator.clipboard?.writeText(t.public_url); setNotice(tt("تم نسخ رابط متابعة العميل.")); }}>{tt("نسخ رابط العميل")}</button>}
          {open && can('repairs.create') && <button type="button" className="btn btn--secondary" onClick={() => setAct({ kind: 'deposit' })}><Icon name="plus" size={17} />{tt("عربون")}</button>}
          <Button variant="secondary" loading={busy === 'print'} onClick={printTicket}>{tt("طباعة إيصال الاستلام")}</Button>
          {t.invoice && <Button variant="secondary" loading={busy === 'inv'} onClick={printInvoice}>{tt("طباعة فاتورة الصيانة")}</Button>}
          {t.status === 'ready' && can('repairs.deliver') && <Button onClick={() => setDelivering(true)}>{tt("تسليم وتحصيل")}</Button>}
          {open && can('repairs.cancel') && <button type="button" className="btn btn--secondary btn--danger" onClick={() => setAct({ kind: 'cancel' })}>{tt("إلغاء / رفض")}</button>}
        </section>

        {t.activity.length > 0 && (
          <details className="rtk__log">
            <summary>{tt("سجل التذكرة ({0})", t.activity.length)}</summary>
            <ul>
              {t.activity.map((a, i) => {
                const after = (a.properties?.after ?? null) as Record<string, unknown> | null;
                const st = after && typeof after.status === 'string' ? STATUS[after.status as RepairStatus]?.[0] : null;
                return <li key={i}><bdi>{fmtDateTime(a.at)}</bdi> · {ACTIONS[a.action] ?? a.action}{st ? ` → ${st}` : ''}{typeof a.properties?.product === 'string' ? ` · ${a.properties.product}` : ''} · {a.user ?? tt("العميل")}</li>;
              })}
            </ul>
          </details>
        )}
      </div>

      {adding && <RepairPartDialog money={money} ticket={t} model={t.device_model} onClose={() => setAdding(false)}
        onSaved={(r) => { setAdding(false); setT(r); setNotice(tt("حُجزت القطعة على التذكرة.")); onChanged(); }} />}
      {delivering && <RepairDeliverDialog money={money} ticket={t} cashOpen={cashOpen} onClose={() => setDelivering(false)}
        onDone={(r) => { setDelivering(false); setT(r); setNotice(r.change_due ? tt("تم التسليم. الباقي للعميل {0}", money.format(r.change_due)) : tt("تم التسليم وإصدار فاتورة الصيانة.")); onChanged(); }} />}
      {act?.kind === 'price' && (
        <RepairAskDialog title={tt("سعر {0}", act.part.product.name ?? '')} submit={tt("حفظ")} onClose={() => setAct(null)}
          fields={[{ key: 'price', label: tt("السعر الجديد ({0})", money.currency), type: 'number', initial: String(act.part.unit_price), required: true }]}
          onSubmit={(v) => savePrice(act.part, Number(v.price))} />
      )}
      {act?.kind === 'scrap' && (
        <RepairAskDialog title={tt("تسجيل تالف — {0}", act.part.product.name ?? '')} submit={tt("تسجيل التالف")} danger onClose={() => setAct(null)}
          note={can('repairs.scrap_approve') ? tt("تُخصم القطعة من المخزون وتُحمّل تكلفتها على ربح التذكرة.") : tt("يُرسل للمدير للاعتماد قبل الخصم من المخزون.")}
          fields={[
            { key: 'reason', label: tt("سبب التلف (مثال: انكسرت أثناء التركيب)"), type: 'textarea', required: true },
            ...(act.part.quantity > 1 ? [{ key: 'qty', label: tt("الكمية التالفة (من {0})", act.part.quantity), type: 'number' as const, initial: '1', required: true, max: act.part.quantity }] : []),
          ]}
          onSubmit={async (v) => done(await repairsApi.scrap(t.id, act.part.id, act.part.quantity > 1 ? Number(v.qty) : act.part.quantity, v.reason),
            can('repairs.scrap_approve') ? tt("سُجّلت القطعة في سجل التالف.") : tt("سُجّل التالف وبانتظار اعتماد المدير."))} />
      )}
      {act?.kind === 'deposit' && (
        <RepairAskDialog title={tt("عربون إضافي")} submit={tt("تسجيل العربون")} method={{ cashOpen, reference: true }} onClose={() => setAct(null)}
          fields={[{ key: 'amount', label: tt("المبلغ ({0})", money.currency), type: 'number', required: true }]}
          onSubmit={async (v, m, ref) => {
            if (!(Number(v.amount) > 0)) throw { message: tt("مبلغ غير صحيح") };
            done(await repairsApi.deposit(t.id, Number(v.amount), m, ref), tt("تم تسجيل العربون."));
          }} />
      )}
      {act?.kind === 'cancel' && (
        <RepairAskDialog title={tt("إلغاء / رفض التذكرة {0}", t.number)} submit={tt("إلغاء التذكرة")} danger onClose={() => setAct(null)}
          note={[tt("القطع المحجوزة ترجع للمخزون المتاح."), t.totals.deposit > 0 ? tt("يُرد العربون {0} للعميل (الكاش من الصندوق المفتوح).", money.format(t.totals.deposit)) : ''].filter(Boolean).join(' ')}
          fields={[{ key: 'reason', label: tt("سبب الإلغاء / الرفض"), type: 'textarea', required: true }]}
          onSubmit={async (v) => done(await repairsApi.cancel(t.id, v.reason, true), tt("أُلغيت التذكرة: رجعت القطع للمخزون ورُد العربون."))} />
      )}
      {ask && <OverrideDialog money={money} lines={ask.lines} onApproved={(tok) => ask.resolve(tok)} onClose={() => ask.resolve(null)} />}
      {photo && (
        <Dialog title={tt("صورة الاستلام")} onClose={() => setPhoto(null)} wide>
          <img src={photo} alt="" className="rtk__big" />
        </Dialog>
      )}
    </Dialog>
  );
}
