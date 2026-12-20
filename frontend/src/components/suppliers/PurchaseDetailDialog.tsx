import { useEffect, useState } from 'react';
import type { ApiError } from '../../api/client';
import { purchasesApi } from '../../api/suppliers';
import type { Money } from '../../auth/company';
import { can } from '../../auth/RequireAuth';
import type { PurchaseDetail } from '../../types/suppliers';
import { IMEI_STATUS } from '../products/ImeiTrace';
import { ImeiLabelButton } from '../products/ImeiLabelButton';
import { Alert } from '../ui/Alert';
import { Dialog } from '../ui/Dialog';
import { PAY_METHOD, PurchaseBadge } from './PurchaseBadge';
import { tt } from '../../i18n';
import { serialOnly } from '../../lib/deviceCodes';

/** Purchase invoice: lines, linked IMEIs, uploaded supplier invoice (view / download), cancel. */
export function PurchaseDetailDialog({ id, money, onClose, onChanged }: { id: number; money: Money; onClose: () => void; onChanged?: () => void }) {
  const [p, setP] = useState<PurchaseDetail | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [file, setFile] = useState<{ url: string; type: string } | null>(null);
  const [cancelling, setCancelling] = useState(false);
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);

  useEffect(() => { purchasesApi.show(id).then(setP).catch((e) => setError((e as ApiError).message)); }, [id]);
  useEffect(() => () => { if (file) URL.revokeObjectURL(file.url); }, [file]);

  async function openFile(download = false) {
    try {
      const blob = file ? null : await purchasesApi.attachment(id);
      const f = file ?? { url: URL.createObjectURL(blob!), type: blob!.type };
      setFile(f);
      if (download) {
        const a = document.createElement('a');
        a.href = f.url;
        a.download = p?.attachment_name || `${p?.number}.pdf`;
        a.click();
      }
    } catch (e) {
      setError((e as ApiError).message);
    }
  }

  async function cancel() {
    if (!reason.trim()) return setError(tt("اكتب سبب الإلغاء"));
    setBusy(true);
    try {
      await purchasesApi.cancel(id, reason.trim());
      setP(await purchasesApi.show(id));
      setCancelling(false);
      onChanged?.();
    } catch (e) {
      setError((e as ApiError).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={p ? tt("فاتورة مشتريات {0}", p.number) : tt("فاتورة مشتريات")} onClose={onClose} xl>
      {error && <Alert tone="error">{error}</Alert>}
      {!p ? (!error && <p className="preview__loading">{tt("جارٍ التحميل…")}</p>) : (
        <div className="pdet">
          <dl className="pinfo">
            <div><dt>{tt("المورد")}</dt><dd>{p.supplier?.name ?? '—'}</dd></div>
            <div><dt>{tt("الفرع")}</dt><dd>{p.branch?.name ?? '—'}</dd></div>
            <div><dt>{tt("تاريخ الفاتورة")}</dt><dd dir="ltr">{p.invoice_date}</dd></div>
            <div><dt>{tt("تاريخ الاستحقاق")}</dt><dd dir="ltr">{p.due_date ?? '—'}</dd></div>
            <div><dt>{tt("رقم فاتورة المورد")}</dt><dd dir="ltr">{p.supplier_reference ?? '—'}</dd></div>
            <div><dt>{tt("الحالة")}</dt><dd><PurchaseBadge p={p} /></dd></div>
          </dl>

          <table className="ptable">
            <thead><tr><th>{tt("المنتج")}</th><th className="num">{tt("الكمية")}</th><th className="num">{tt("سعر الشراء")}</th><th className="num">{tt("الإجمالي")}</th></tr></thead>
            <tbody>
              {p.items.map((it) => (
                <tr key={it.id}>
                  <td>
                    <b>{it.product?.name ?? '—'}</b>
                    {it.product?.barcode && <small dir="ltr" className="mono">{it.product.barcode}</small>}
                    {it.imeis.length > 0 && (
                      <ul className="imeilist">
                        {it.imeis.map((m) => (
                          <li key={m.id}>
                            <span className="mono" dir="ltr">{serialOnly(m) && <><small>S/N</small> </>}{m.imei}{m.imei2 && <> · <small>IMEI2</small> {m.imei2}</>}{m.serial && !serialOnly(m) && <> · <small>S/N</small> {m.serial}</>}</span>
                            <small>{IMEI_STATUS[m.status]?.[0] ?? m.status}</small>
                          </li>
                        ))}
                      </ul>
                    )}
                  </td>
                  <td className="num">{it.quantity}</td>
                  <td className="num">{money.format(it.unit_cost)}</td>
                  <td className="num">{money.format(it.line_total)}</td>
                </tr>
              ))}
            </tbody>
          </table>

          {p.items.some((it) => it.imeis.length > 0) && (
            <div className="sact"><ImeiLabelButton by={{ purchase_id: p.id }} label={tt("طباعة ملصقات الكراتين")} onError={setError} /></div>
          )}

          <dl className="totals">
            <dt>{tt("المجموع")}</dt><dd>{money.format(p.subtotal)}</dd>
            {p.discount > 0 && <><dt>{tt("الخصم")}</dt><dd>− {money.format(p.discount)}</dd></>}
            <dt className="totals__grand">{tt("الإجمالي")}</dt><dd className="totals__grand">{money.format(p.total)}</dd>
            <dt>{tt("المدفوع")}{p.payment_method ? ` (${PAY_METHOD[p.payment_method]})` : ''}</dt><dd>{money.format(p.paid_amount)}</dd>
            <dt>{tt("المتبقي")}</dt><dd className={p.due_amount > 0 ? 'due' : ''}>{money.format(p.due_amount)}</dd>
          </dl>

          <section className="pbox">
            <h3 className="pbox__title">{tt("صورة / ملف فاتورة المورد")}</h3>
            {p.has_attachment ? (
              <>
                <div className="sact">
                  <button type="button" className="btn btn--secondary btn--sm" onClick={() => openFile()}>{tt("عرض الملف")}</button>
                  <button type="button" className="btn btn--secondary btn--sm" onClick={() => openFile(true)}>{tt("تحميل")}</button>
                  <span className="muted">{p.attachment_name}</span>
                </div>
                {file && (file.type.startsWith('image/')
                  ? <img className="attach__img" src={file.url} alt={tt("فاتورة المورد {0}", p.number)} />
                  : <iframe className="attach__pdf" src={file.url} title={tt("فاتورة المورد {0}", p.number)} />)}
              </>
            ) : <p className="muted pbox__empty">{tt("لا يوجد ملف مرفق.")}</p>}
          </section>

          {p.notes && <div className="pnotes"><b>{tt("ملاحظات")}</b><p>{p.notes}</p></div>}

          {p.status === 'posted' && can('purchases.cancel') && (
            cancelling ? (
              <div className="pbox">
                <label className="field__label" htmlFor="pc_reason">{tt("سبب الإلغاء / الإرجاع للمورد")}</label>
                <input id="pc_reason" className="input" value={reason} onChange={(e) => setReason(e.target.value)} />
                <div className="sact">
                  <button type="button" className="btn btn--danger" disabled={busy} onClick={cancel}>{tt("تأكيد الإلغاء")}</button>
                  <button type="button" className="btn btn--secondary" onClick={() => setCancelling(false)}>{tt("تراجع")}</button>
                </div>
                <small className="muted">{tt("يُخصم المخزون وأرقام IMEI ويُعدّل رصيد المورد. لا يمكن الإلغاء إذا بيع أو نُقل أي جهاز.")}</small>
              </div>
            ) : <button type="button" className="btn btn--danger" onClick={() => setCancelling(true)}>{tt("إلغاء الفاتورة (إرجاع للمورد)")}</button>
          )}
        </div>
      )}
    </Dialog>
  );
}
