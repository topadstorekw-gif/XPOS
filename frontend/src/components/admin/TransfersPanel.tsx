import { useEffect, useState } from 'react';
import type { ApiError } from '../../api/client';
import { transfersApi } from '../../api/admin';
import { can } from '../../auth/RequireAuth';
import type { TransferDetail, TransferRow } from '../../types/admin';
import type { Page } from '../../types/sales';
import { IMEI_STATUS } from '../products/ImeiTrace';
import { Alert } from '../ui/Alert';
import { Dialog } from '../ui/Dialog';

export const TRANSFER_STATUS: Record<string, [string, string]> = {
  pending: ['قيد الإرسال', 'badge--partial'], received: ['تم الاستلام', 'badge--paid'], rejected: ['مرفوض', 'badge--unpaid'],
};
const fmtDT = (s: string | null | undefined) => (s ? new Date(s).toLocaleString('en-GB', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false }) : '—');

/** Transfer history of one branch (or all) with receive / reject for the destination branch. */
export function TransfersPanel({ branchId, title, tick, onChanged }: { branchId?: number; title: string; tick: number; onChanged: (msg: string) => void }) {
  const [dir, setDir] = useState('');
  const [status, setStatus] = useState('');
  const [page, setPage] = useState(1);
  const [data, setData] = useState<Page<TransferRow> | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [open, setOpen] = useState<TransferDetail | null>(null);
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const canProcess = can('transfers.process');

  useEffect(() => setPage(1), [dir, status, branchId]);
  useEffect(() => {
    transfersApi.list({ branch_id: branchId, direction: dir || undefined, status: status || undefined }, page).then(setData).catch((e) => setError((e as ApiError).message));
  }, [branchId, dir, status, page, tick]);

  const show = (id: number) => { setReason(''); transfersApi.show(id).then(setOpen).catch((e) => setError((e as ApiError).message)); };
  async function act(kind: 'receive' | 'reject') {
    if (!open) return;
    if (kind === 'reject' && !reason.trim()) return setError('اكتب سبب الرفض');
    setBusy(true);
    try {
      if (kind === 'receive') await transfersApi.receive(open.id); else await transfersApi.reject(open.id, reason.trim());
      setOpen(null);
      onChanged(kind === 'receive' ? `تم استلام النقل ${open.number} وإضافته لمخزون ${open.to_branch.name}` : `تم رفض النقل ${open.number} وإرجاع المخزون إلى ${open.from_branch.name}`);
    } catch (e) {
      setError((e as ApiError).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <section className="pbox" aria-label={title}>
      <div className="tp__head">
        <h2 className="pbox__title">{title} <span>{data?.meta.total ?? 0}</span></h2>
        <div className="tp__filters">
          {branchId && (
            <select className="input" value={dir} onChange={(e) => setDir(e.target.value)} aria-label="الاتجاه">
              <option value="">وارد وصادر</option><option value="incoming">وارد للفرع</option><option value="outgoing">صادر من الفرع</option>
            </select>
          )}
          <select className="input" value={status} onChange={(e) => setStatus(e.target.value)} aria-label="الحالة">
            <option value="">كل الحالات</option><option value="pending">قيد الإرسال</option><option value="received">تم الاستلام</option><option value="rejected">مرفوض</option>
          </select>
        </div>
      </div>
      {error && <Alert tone="error">{error}</Alert>}
      {!data ? <p className="preview__loading">جارٍ التحميل…</p> : !data.data.length ? <p className="muted pbox__empty">لا توجد حركات نقل.</p> : (
        <ul className="tlist">
          {data.data.map((t) => (
            <li key={t.id}>
              <button type="button" className="trow" onClick={() => show(t.id)}>
                <span className="trow__num mono" dir="ltr">{t.number}</span>
                <span className="trow__route"><b>{t.from_branch.name}</b> ← <b>{t.to_branch.name}</b></span>
                <span className={`badge ${TRANSFER_STATUS[t.status][1]}`}>{TRANSFER_STATUS[t.status][0]}</span>
                <span className="muted">{t.items_count} صنف · <span dir="ltr">{fmtDT(t.created_at)}</span></span>
              </button>
            </li>
          ))}
        </ul>
      )}
      {data && data.meta.last_page > 1 && (
        <nav className="spager">
          <button type="button" className="btn btn--secondary btn--sm" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>السابق</button>
          <span>صفحة {data.meta.current_page} من {data.meta.last_page}</span>
          <button type="button" className="btn btn--secondary btn--sm" disabled={page >= data.meta.last_page} onClick={() => setPage((p) => p + 1)}>التالي</button>
        </nav>
      )}

      {open && (
        <Dialog title={`أمر نقل ${open.number}`} onClose={() => setOpen(null)} wide>
          <div className="pdet">
            <dl className="pinfo">
              <div><dt>من</dt><dd>{open.from_branch.name}</dd></div>
              <div><dt>إلى</dt><dd>{open.to_branch.name}</dd></div>
              <div><dt>الحالة</dt><dd><span className={`badge ${TRANSFER_STATUS[open.status][1]}`}>{TRANSFER_STATUS[open.status][0]}</span></dd></div>
              <div><dt>أرسله</dt><dd>{open.creator?.name ?? '—'} · <span dir="ltr">{fmtDT(open.created_at)}</span></dd></div>
              <div><dt>{open.status === 'rejected' ? 'رفضه' : 'استلمه'}</dt><dd>{open.processor?.name ?? '—'} {open.processed_at && <span dir="ltr">· {fmtDT(open.processed_at)}</span>}</dd></div>
              {open.reject_reason && <div><dt>سبب الرفض</dt><dd>{open.reject_reason}</dd></div>}
            </dl>
            <table className="ptable">
              <thead><tr><th>المنتج</th><th className="num">الكمية</th></tr></thead>
              <tbody>{open.items.map((it) => (
                <tr key={it.id}><td><b>{it.product?.name}</b>
                  {it.imeis.length > 0 && <ul className="imeilist">{it.imeis.map((m) => <li key={m.id}><span className="mono" dir="ltr">{m.imei}</span><small>{IMEI_STATUS[m.status]?.[0] ?? m.status}</small></li>)}</ul>}
                </td><td className="num">{it.quantity}</td></tr>
              ))}</tbody>
            </table>
            {open.notes && <div className="pnotes"><b>ملاحظات</b><p>{open.notes}</p></div>}
            {open.status === 'pending' && canProcess && (
              <div className="pbox">
                <div className="sact">
                  <button type="button" className="btn btn--primary" disabled={busy} onClick={() => act('receive')}>تأكيد الاستلام</button>
                  <input className="input" style={{ flex: 1, minWidth: 180 }} placeholder="سبب الرفض" value={reason} onChange={(e) => setReason(e.target.value)} aria-label="سبب الرفض" />
                  <button type="button" className="btn btn--danger" disabled={busy} onClick={() => act('reject')}>رفض وإرجاع</button>
                </div>
                <small className="muted">الاستلام/الرفض يتم من الفرع المستلم فقط.</small>
              </div>
            )}
          </div>
        </Dialog>
      )}
    </section>
  );
}
