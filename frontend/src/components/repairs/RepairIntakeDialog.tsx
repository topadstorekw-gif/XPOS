import { useEffect, useState } from 'react';
import type { ApiError } from '../../api/client';
import { repairsApi } from '../../api/repairs';
import type { Money } from '../../auth/company';
import { can } from '../../auth/RequireAuth';
import { CUSTOMER_METHODS, paymentRef, type PaymentMethod } from '../../lib/paymentMethods';
import type { MediaPick } from '../../types/media';
import type { CheckKey, CheckValue, DeviceType, RepairMeta, RepairTicket } from '../../types/repairs';
import { MediaButton } from '../media/MediaButton';
import { MethodPicker, ReferenceField } from '../pos/MethodPicker';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { CHECK_VALUES, CHECKS, DEVICE } from './labels';
import { tt } from '../../i18n';
import { Icon } from '../ui/Icon';

const MAX_PHOTOS = 8;

/**
 * استلام جهاز: customer, device (type, model, IMEI1 / IMEI2 / serial), fault, intake checklist, photos,
 * technician, estimated labor, promised date and the deposit (cash leaves nothing open: the drawer must be open).
 */
export function RepairIntakeDialog({ money, meta, cashOpen, onSaved, onClose }: {
  money: Money; meta: RepairMeta | null; cashOpen: boolean | null; onSaved: (t: RepairTicket) => void; onClose: () => void;
}) {
  const [f, setF] = useState({ customer_name: '', customer_phone: '', device_model: '', imei: '', imei2: '', serial: '', passcode: '', issue: '', accessories: '', labor: '', promised_at: '', deposit: '', notes: '' });
  const [type, setType] = useState<DeviceType>('phone');
  const [checks, setChecks] = useState<Partial<Record<CheckKey, CheckValue>>>({});
  const [tech, setTech] = useState('');
  const [method, setMethod] = useState<PaymentMethod>('cash');
  const [reference, setReference] = useState('');
  const [photos, setPhotos] = useState<File[]>([]);
  const [library, setLibrary] = useState<MediaPick[]>([]);
  const [previews, setPreviews] = useState<string[]>([]);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [apiError, setApiError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const room = MAX_PHOTOS - photos.length - library.length;

  useEffect(() => {
    const urls = photos.map((p) => URL.createObjectURL(p));
    setPreviews(urls);
    return () => urls.forEach((u) => URL.revokeObjectURL(u));
  }, [photos]);

  const set = (k: keyof typeof f) => (v: string) => { setF((x) => ({ ...x, [k]: v })); setErrors((e) => ({ ...e, [k]: '' })); };
  const deposit = Number(f.deposit || 0);
  const canAssign = can('repairs.manage');

  async function submit(e?: { preventDefault(): void }) {
    e?.preventDefault();
    const errs: Record<string, string> = {};
    if (!f.customer_name.trim()) errs.customer_name = tt("اسم العميل مطلوب");
    if (!f.device_model.trim()) errs.device_model = tt("موديل الجهاز مطلوب");
    if (!f.issue.trim()) errs.issue = tt("اكتب وصف العطل");
    if (f.deposit && !(deposit >= 0)) errs.deposit = tt("مبلغ غير صحيح");
    if (deposit > 0 && method === 'cash' && cashOpen === false) errs.deposit = tt("افتح الوردية لاستلام العربون نقداً، أو اختر طريقة غير نقدية");
    setErrors(errs);
    if (Object.values(errs).some(Boolean)) return;

    const form = new FormData();
    Object.entries(f).forEach(([k, v]) => { if (v.trim() !== '') form.append(k, v.trim()); });
    form.append('device_type', type);
    Object.entries(checks).forEach(([k, v]) => v && form.append(`checklist[${k}]`, v));
    if (tech) form.append('technician_id', tech);
    if (deposit > 0) form.append('deposit_method', method);
    const ref = paymentRef(method, reference);
    if (deposit > 0 && ref) form.append('deposit_reference', ref);
    photos.forEach((p) => form.append('photos[]', p));
    library.forEach((m) => form.append('media_ids[]', String(m.id)));
    setBusy(true);
    setApiError(null);
    try {
      onSaved(await repairsApi.create(form));
    } catch (err) {
      const a = err as ApiError;
      setApiError(a.message);
      if (Object.keys(a.fieldErrors).length) setErrors(a.fieldErrors);
    } finally {
      setBusy(false);
    }
  }

  const field = (k: keyof typeof f, label: string, o: { ltr?: boolean; required?: boolean; mode?: 'decimal' | 'numeric' | 'tel' | 'text'; hint?: string; type?: string } = {}) => (
    <div className="field">
      <label className="field__label" htmlFor={`r_${k}`}>{label}{o.required && <span className="field__req" aria-hidden="true">*</span>}</label>
      <input id={`r_${k}`} className={`input${o.ltr ? ' input--ltr' : ''}`} value={f[k]} onChange={(e) => set(k)(e.target.value)} inputMode={o.mode} type={o.type}
        aria-invalid={!!errors[k]} autoComplete="off" />
      {o.hint && !errors[k] && <small className="muted">{o.hint}</small>}
      {errors[k] && <span className="field__error">{errors[k]}</span>}
    </div>
  );

  return (
    <Dialog title={tt("استلام جهاز للصيانة")} onClose={onClose} xl
      footer={<Button block className="btn--lg" loading={busy} loadingText={tt("جارٍ الحفظ…")} onClick={submit}>{tt("فتح التذكرة")}{deposit > 0 ? tt(" · عربون {0}", money.format(deposit)) : ''}</Button>}>
      <form className="uform" onSubmit={submit} noValidate>
        {apiError && <Alert tone="error">{apiError}</Alert>}

        <section className="uform__sec">
          <h3>{tt("العميل")}</h3>
          <div className="uform__grid">
            {field('customer_name', tt("اسم العميل"), { required: true })}
            {field('customer_phone', tt("هاتف العميل"), { ltr: true, mode: 'tel', hint: tt("لإرسال عرض السعر بالواتساب واستعلام الضمان") })}
          </div>
        </section>

        <section className="uform__sec">
          <h3>{tt("الجهاز")}</h3>
          <div className="chips" role="radiogroup" aria-label={tt("نوع الجهاز")}>
            {(meta?.device_types ?? (Object.keys(DEVICE) as DeviceType[])).map((d) => (
              <button key={d} type="button" role="radio" aria-checked={type === d} className={`chip${type === d ? ' is-on' : ''}`} onClick={() => setType(d)}>{DEVICE[d]}</button>
            ))}
          </div>
          <div className="uform__grid">
            {field('device_model', tt("موديل الجهاز"), { required: true, hint: tt("مثال: iPhone 13 Pro") })}
            {field('imei', 'IMEI1', { ltr: true, mode: 'numeric' })}
            {field('imei2', tt("IMEI2 (شريحتين)"), { ltr: true, mode: 'numeric' })}
            {field('serial', tt("السيريال"), { ltr: true })}
            {field('passcode', tt("رمز القفل (اختياري)"), { ltr: true, hint: tt("يظهر للفني فقط") })}
            {field('accessories', tt("الملحقات المستلمة"), { hint: tt("كفر، شاحن، شريحة…") })}
          </div>
          <div className="field">
            <label className="field__label" htmlFor="r_issue">{tt("وصف العطل")}<span className="field__req" aria-hidden="true">*</span></label>
            <textarea id="r_issue" className="input" rows={3} value={f.issue} onChange={(e) => set('issue')(e.target.value)} aria-invalid={!!errors.issue} />
            {errors.issue && <span className="field__error">{errors.issue}</span>}
          </div>
        </section>

        <section className="uform__sec">
          <h3>{tt("فحص الاستلام")}</h3>
          <ul className="rchk">
            {(meta?.checks ?? (Object.keys(CHECKS) as CheckKey[])).map((k) => (
              <li key={k}>
                <span>{CHECKS[k]}</span>
                <div className="rchk__seg" role="radiogroup" aria-label={CHECKS[k]}>
                  {CHECK_VALUES.map(([v, mark, label]) => (
                    <button key={v} type="button" role="radio" aria-checked={checks[k] === v} title={label} aria-label={`${CHECKS[k]}: ${label}`}
                      className={`rchk__btn rchk__btn--${v}`} onClick={() => setChecks((c) => ({ ...c, [k]: c[k] === v ? undefined : v }))}>{mark}</button>
                  ))}
                </div>
              </li>
            ))}
          </ul>
        </section>

        <section className="uform__sec">
          <h3>{tt("صور الاستلام")}</h3>
          <div className="uform__photos">
            {library.map((m, i) => (
              <figure key={`m${m.id}`}><img src={m.url ?? ''} alt={tt("صورة {0}", i + 1)} /><button type="button" aria-label={tt("حذف الصورة")} onClick={() => setLibrary((l) => l.filter((x) => x.id !== m.id))}><Icon name="x" size={18} /></button></figure>
            ))}
            {previews.map((u, i) => (
              <figure key={u}><img src={u} alt={tt("صورة {0}", library.length + i + 1)} /><button type="button" aria-label={tt("حذف الصورة")} onClick={() => setPhotos((p) => p.filter((_, j) => j !== i))}><Icon name="x" size={18} /></button></figure>
            ))}
            {room > 0 && (
              <label className="uform__add" aria-label={tt("إضافة صورة من الجهاز")}>＋
                <input type="file" accept="image/jpeg,image/png,image/webp" multiple capture="environment"
                  onChange={(e) => { const list = Array.from(e.target.files ?? []); setPhotos((p) => [...p, ...list].slice(0, MAX_PHOTOS - library.length)); e.target.value = ''; }} />
              </label>
            )}
          </div>
          {room > 0 && (
            <div className="mfield">
              <MediaButton accept="image" multiple max={room} onPick={(l) => setLibrary((x) => [...x, ...l.filter((m) => !x.some((y) => y.id === m.id))].slice(0, MAX_PHOTOS - photos.length))} />
              <small className="muted">{tt("حتى {0} صور — من الجهاز (＋) أو من المجلدات", MAX_PHOTOS)}</small>
            </div>
          )}
        </section>

        <section className="uform__sec">
          <h3>{tt("الفني والتكلفة")}</h3>
          <div className="uform__grid">
            {canAssign && (
              <div className="field">
                <label className="field__label" htmlFor="r_tech">{tt("الفني المسؤول")}</label>
                <select id="r_tech" className="select" value={tech} onChange={(e) => setTech(e.target.value)}>
                  <option value="">{tt("— لاحقاً —")}</option>
                  {(meta?.technicians ?? []).map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
                </select>
              </div>
            )}
            {field('labor', tt("أجور الصيانة التقديرية ({0})", money.currency), { ltr: true, mode: 'decimal' })}
            {field('promised_at', tt("موعد التسليم المتوقع"), { ltr: true, type: 'date' })}
            {field('notes', tt("ملاحظات"))}
          </div>
        </section>

        <section className="uform__sec">
          <h3>{tt("العربون")}</h3>
          <div className="uform__grid">
            {field('deposit', tt("العربون المدفوع ({0})", money.currency), { ltr: true, mode: 'decimal', hint: tt("يُخصم تلقائياً من فاتورة الصيانة عند التسليم") })}
          </div>
          {deposit > 0 && (
            <>
              <MethodPicker methods={CUSTOMER_METHODS} value={method} onChange={setMethod} />
              <ReferenceField id="r_ref" method={method} value={reference} onChange={setReference} />
            </>
          )}
        </section>
      </form>
    </Dialog>
  );
}
