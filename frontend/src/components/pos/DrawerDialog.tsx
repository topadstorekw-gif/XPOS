import { useState, type FormEvent } from 'react';
import type { ApiError } from '../../api/client';
import { posApi } from '../../api/pos';
import { printHtml } from '../../utils/print';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { dir, lang, tt } from '../../i18n';

const REASONS = [tt("صرف فكة"), tt("إيداع / سحب للخزنة"), tt("تصحيح خطأ"), tt("فحص الدرج")];
const esc = (s: string) => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]!);

/** "No Sale": open the cash drawer without an invoice — reason required, logged in the shift and the audit trail. */
export function DrawerDialog({ onDone, onClose }: { onDone: (msg: string) => void; onClose: () => void }) {
  const [reason, setReason] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function submit(e: FormEvent) {
    e.preventDefault();
    if (reason.trim().length < 3) return setError(tt("سبب فتح الدرج إلزامي"));
    setBusy(true);
    setError(null);
    try {
      const r = await posApi.drawerOpen(reason.trim());
      // a short slip on the receipt printer (the printer kicks the drawer open)
      const at = new Date(r.created_at).toLocaleString('en-GB', { hour12: false });
      printHtml(`<!DOCTYPE html><html lang="${lang}" dir="${dir}"><head><meta charset="utf-8"><title>No Sale</title><style>@page{size:80mm auto;margin:0}body{margin:0;padding:4mm;width:72mm;font:13px system-ui,sans-serif;color:#000}h1{font-size:16px;margin:0 0 6px;text-align:center}p{margin:3px 0}</style></head><body><h1>${tt('فتح الدرج — بدون بيع')}</h1><p>${tt('السبب: {0}', esc(r.reason))}</p><p>${tt('المستخدم: {0}', esc(r.user?.name ?? ''))}</p><p>${tt('الفرع: {0}', esc(r.branch?.name ?? ''))}</p><p dir="ltr" style="text-align:end">${esc(at)}</p></body></html>`);
      onDone(tt("تم تسجيل فتح الدرج مع السبب."));
    } catch (err) {
      setError((err as ApiError).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={tt("فتح الدرج بدون بيع")} onClose={onClose}>
      <form className="form" onSubmit={submit} noValidate>
        {error && <Alert tone="error">{error}</Alert>}
        <div className="chips" role="group" aria-label={tt("أسباب سريعة")}>
          {REASONS.map((r) => <button key={r} type="button" className={`chip${reason === r ? ' is-on' : ''}`} onClick={() => setReason(r)}>{r}</button>)}
        </div>
        <div className="field">
          <label className="field__label" htmlFor="drawer_reason">{tt("السبب")}<span className="field__req" aria-hidden="true">*</span></label>
          <input id="drawer_reason" className="input" value={reason} onChange={(e) => { setReason(e.target.value); setError(null); }} required />
          <small className="muted">{tt("كل فتح للدرج يُسجَّل في الوردية وسجل الرقابة.")}</small>
        </div>
        <Button type="submit" block loading={busy}>{tt("تسجيل وفتح الدرج")}</Button>
      </form>
    </Dialog>
  );
}
