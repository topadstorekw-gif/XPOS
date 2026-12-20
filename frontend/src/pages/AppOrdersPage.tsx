import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import type { ApiError } from '../api/client';
import { appOrdersApi } from '../api/ops';
import { useMoney } from '../auth/company';
import { AppHeader } from '../components/layout/AppHeader';
import { Alert } from '../components/ui/Alert';
import { Button } from '../components/ui/Button';
import { Dialog } from '../components/ui/Dialog';
import type { AppOrderRow } from '../types/ops';
import { tt } from '../i18n';

type Status = 'pending' | 'accepted' | 'rejected';
const LABEL: Record<Status, string> = { pending: tt("بانتظار القرار"), accepted: tt("مقبولة"), rejected: tt("مرفوضة") };
const fmt = (s?: string | null) => (s ? new Date(s).toLocaleString('en-GB', { dateStyle: 'short', timeStyle: 'short' }) : '—');

export function AppOrdersPage() {
  const money = useMoney();
  const [status, setStatus] = useState<Status>('pending');
  const [res, setRes] = useState<Awaited<ReturnType<typeof appOrdersApi.list>> | null>(null);
  const [msg, setMsg] = useState<{ tone: 'success' | 'error'; text: string } | null>(null);
  const [accepting, setAccepting] = useState<AppOrderRow | null>(null);
  const [rejecting, setRejecting] = useState<AppOrderRow | null>(null);
  const load = useCallback(() => appOrdersApi.list({ status }).then(setRes).catch((e) => setMsg({ tone: 'error', text: (e as ApiError).message })), [status]);
  useEffect(() => { load(); const t = setInterval(load, 30000); return () => clearInterval(t); }, [load]);

  return (
    <div className="app">
      <AppHeader title={tt("طلبات التطبيق")} back={<Link to="/apps" className="appbar__back" aria-label={tt("رجوع للتطبيقات")}>→</Link>} />
      <main className="sales">
        <nav className="stabs" role="tablist">
          {(Object.keys(LABEL) as Status[]).map((s) => (
            <button key={s} type="button" role="tab" className="stab" aria-selected={status === s} onClick={() => setStatus(s)}>
              {LABEL[s]} <span className="pill">{res?.extra.counts[s] ?? 0}</span>
            </button>
          ))}
        </nav>
        {msg && <Alert tone={msg.tone}>{msg.text}</Alert>}
        {res && !res.data.length && <p className="muted">{tt("لا توجد طلبات.")}</p>}
        <div className="ocards">
          {res?.data.map((o) => (
            <article key={o.id} className={`ocard ocard--${o.status}`}>
              <header className="ocard__head">
                <b className="mono" dir="ltr">{o.number}</b>
                <span className={`badge badge--${o.status === 'accepted' ? 'paid' : o.status === 'rejected' ? 'voided' : 'partial'}`}>{LABEL[o.status]}</span>
              </header>
              <p><b>{o.customer?.name ?? o.customer_name ?? tt("عميل")}</b> <span dir="ltr">{o.customer?.phone ?? o.customer_phone ?? ''}</span></p>
              <p className="muted">{o.order_type === 'delivery' ? tt("توصيل: {0}", o.delivery_address ?? '') : tt("استلام من الفرع")} · {o.branch?.name} · {fmt(o.created_at)}</p>
              <ul className="ocard__items">{o.items.map((i) => (
                <li key={i.product_id}><span>{i.name} × {i.quantity}</span><b>{money.format(i.unit_price * i.quantity)}</b>
                  {i.imeis.length > 0 && <small className="mono" dir="ltr">{i.imeis.join(' · ')}</small>}</li>
              ))}</ul>
              <p className="ocard__total"><span>{tt("الإجمالي")}</span><b>{money.format(o.total)}</b></p>
              {o.status === 'pending' && (
                <div className="ocard__actions">
                  <button type="button" className="btn btn--primary" onClick={() => setAccepting(o)}>{tt("قبول وإصدار فاتورة")}</button>
                  <button type="button" className="btn btn--danger" onClick={() => setRejecting(o)}>{tt("رفض")}</button>
                </div>
              )}
              {o.status === 'accepted' && <p className="muted">{tt("الفاتورة")} <b className="mono" dir="ltr">{o.invoice?.number}</b> · {o.decider?.name}</p>}
              {o.status === 'rejected' && <p className="muted">{tt("السبب:")} {o.reject_reason} · {o.decider?.name}</p>}
            </article>
          ))}
        </div>
        {accepting && <AcceptDialog order={accepting} onClose={() => setAccepting(null)} onDone={(t) => { setAccepting(null); setMsg({ tone: 'success', text: t }); load(); }} />}
        {rejecting && <RejectDialog order={rejecting} onClose={() => setRejecting(null)} onDone={(t) => { setRejecting(null); setMsg({ tone: 'success', text: t }); load(); }} />}
      </main>
    </div>
  );
}

function AcceptDialog({ order, onClose, onDone }: { order: AppOrderRow; onClose: () => void; onDone: (t: string) => void }) {
  const money = useMoney();
  const [method, setMethod] = useState<'cash' | 'knet' | 'later'>('knet');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  async function go() {
    setBusy(true); setErr(null);
    try {
      const r = await appOrdersApi.accept(order.id, method === 'later' ? [] : [{ method, amount: order.total }]);
      onDone(tt("تم قبول {0} وإصدار الفاتورة {1}", order.number, r.invoice?.number ?? ''));
    } catch (e) { setErr((e as ApiError).message); } finally { setBusy(false); }
  }
  return (
    <Dialog title={tt("قبول {0}", order.number)} onClose={onClose} footer={<Button onClick={go} loading={busy}>{tt("تأكيد القبول")}</Button>}>
      {err && <Alert tone="error">{err}</Alert>}
      <p>{tt("الإجمالي")} <b>{money.format(order.total)}</b>{tt(". القبول يحوّل الحجز إلى فاتورة بيع فعلية.")}</p>
      <div className="seg" role="radiogroup" aria-label={tt("الدفع")}>
        {([['knet', tt("كي نت")], ['cash', tt("كاش")], ['later', tt("آجل (يتطلب عميل)")]] as const).map(([k, l]) => (
          <button key={k} type="button" role="radio" aria-checked={method === k} className="seg__btn" onClick={() => setMethod(k)}>{l}</button>
        ))}
      </div>
    </Dialog>
  );
}

function RejectDialog({ order, onClose, onDone }: { order: AppOrderRow; onClose: () => void; onDone: (t: string) => void }) {
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  async function go() {
    setBusy(true);
    try { await appOrdersApi.reject(order.id, reason.trim()); onDone(tt("تم رفض {0} وفك حجز الكميات والأجهزة", order.number)); }
    catch (e) { setErr((e as ApiError).message); } finally { setBusy(false); }
  }
  return (
    <Dialog title={tt("رفض {0}", order.number)} onClose={onClose} footer={<Button onClick={go} loading={busy} disabled={!reason.trim()}>{tt("رفض الطلب")}</Button>}>
      {err && <Alert tone="error">{err}</Alert>}
      <div className="field"><label className="field__label" htmlFor="rj_r">{tt("سبب الرفض")}<span className="field__req">*</span></label>
        <input id="rj_r" className="input" value={reason} onChange={(e) => setReason(e.target.value)} placeholder={tt("غير متوفر / لم يتم التواصل")} /></div>
    </Dialog>
  );
}
