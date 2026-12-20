import { useEffect, useState } from 'react';
import type { ApiError } from '../../api/client';
import { usedApi } from '../../api/used';
import type { Money } from '../../auth/company';
import type { UsedDevice } from '../../types/used';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { MediaButton } from '../media/MediaButton';
import type { MediaPick } from '../../types/media';
import { tt } from '../../i18n';

const SOURCES = [tt("عميل (زبون)"), tt("محل آخر"), tt("أونلاين"), tt("تبديل جهاز")];
const MAX_PHOTOS = 6;

/**
 * إضافة شراء مستعمل: photos, name, purchase price, IMEI1 / IMEI2 / serial, sale price, RAM, source, seller.
 * The device goes into the branch stock (capital) as "قسم المستعمل" and its cost leaves the drawer (Idempotency-Key).
 */
export function UsedFormDialog({ money, cashOpen, onSaved, onClose }: { money: Money; cashOpen: boolean | null; onSaved: (d: UsedDevice) => void; onClose: () => void }) {
  const [photos, setPhotos] = useState<File[]>([]);
  const [library, setLibrary] = useState<MediaPick[]>([]); // pictures picked from the media library
  const room = MAX_PHOTOS - photos.length - library.length;
  const [previews, setPreviews] = useState<string[]>([]);
  const [f, setF] = useState({ name: '', cost: '', sale_price: '', imei: '', imei2: '', serial: '', ram: '', source: '', seller_name: '', seller_phone: '', inspection_notes: '' });
  const [method, setMethod] = useState<'cash' | 'knet'>('cash');
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [apiError, setApiError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    const urls = photos.map((p) => URL.createObjectURL(p));
    setPreviews(urls);
    return () => urls.forEach((u) => URL.revokeObjectURL(u));
  }, [photos]);

  const set = (k: keyof typeof f) => (v: string) => { setF((x) => ({ ...x, [k]: v })); setErrors((e) => ({ ...e, [k]: '' })); };
  const cost = Number(f.cost || 0);
  const price = Number(f.sale_price || 0);

  async function submit(e?: { preventDefault(): void }) {
    e?.preventDefault();
    const errs: Record<string, string> = {};
    if (!f.name.trim()) errs.name = tt("اسم الجهاز مطلوب");
    if (!(cost > 0)) errs.cost = tt("أدخل سعر الشراء");
    if (f.sale_price === '' || !(price >= 0)) errs.sale_price = tt("أدخل سعر البيع");
    if (!f.imei.trim() && !f.serial.trim()) errs.imei = tt("أدخل IMEI1 أو السيريال");
    if (f.imei2.trim() && !f.imei.trim()) errs.imei2 = tt("أدخل IMEI1 أولاً");
    if (f.imei2.trim() && f.imei2.trim().toUpperCase() === f.imei.trim().toUpperCase()) errs.imei2 = tt("IMEI2 مكرر مع IMEI1");
    if (!f.seller_name.trim()) errs.seller_name = tt("اسم العميل الذي اشترينا منه مطلوب");
    if (method === 'cash' && cashOpen === false) errs.method = tt("افتح الوردية للصرف نقداً، أو اختر كي نت / تحويل");
    setErrors(errs);
    if (Object.values(errs).some(Boolean)) return;

    const form = new FormData();
    Object.entries(f).forEach(([k, v]) => { if (v.trim() !== '') form.append(k, v.trim()); });
    form.append('payment_method', method);
    photos.forEach((p) => form.append('photos[]', p));
    library.forEach((m) => form.append('media_ids[]', String(m.id)));
    setBusy(true);
    setApiError(null);
    try {
      onSaved(await usedApi.create(form));
    } catch (err) {
      const a = err as ApiError;
      setApiError(a.message);
      if (Object.keys(a.fieldErrors).length) setErrors(a.fieldErrors);
    } finally {
      setBusy(false);
    }
  }

  const field = (k: keyof typeof f, label: string, opts: { ltr?: boolean; required?: boolean; mode?: 'decimal' | 'numeric' | 'tel' | 'text'; hint?: string } = {}) => (
    <div className="field">
      <label className="field__label" htmlFor={`u_${k}`}>{label}{opts.required && <span className="field__req" aria-hidden="true">*</span>}</label>
      <input id={`u_${k}`} className={`input${opts.ltr ? ' input--ltr' : ''}`} value={f[k]} onChange={(e) => set(k)(e.target.value)} inputMode={opts.mode}
        aria-invalid={!!errors[k]} autoComplete="off" />
      {opts.hint && !errors[k] && <small className="muted">{opts.hint}</small>}
      {errors[k] && <span className="field__error">{errors[k]}</span>}
    </div>
  );

  return (
    <Dialog title={tt("إضافة شراء مستعمل")} onClose={onClose} xl
      footer={<Button block className="btn--lg" loading={busy} loadingText={tt("جارٍ الحفظ…")} onClick={submit}>{tt("حفظ الشراء")}{cost > 0 ? tt(" · صرف {0}", money.format(cost)) : ''}</Button>}>
      <form className="uform" onSubmit={submit} noValidate>
        {apiError && <Alert tone="error">{apiError}</Alert>}

        <section className="uform__sec">
          <h3>{tt("صور الجهاز")}</h3>
          <div className="uform__photos">
            {library.map((m, i) => (
              <figure key={`m${m.id}`}><img src={m.url ?? ''} alt={tt("صورة {0}", i + 1)} /><button type="button" aria-label={tt("حذف الصورة")} onClick={() => setLibrary((l) => l.filter((x) => x.id !== m.id))}>✕</button></figure>
            ))}
            {previews.map((u, i) => (
              <figure key={u}><img src={u} alt={tt("صورة {0}", library.length + i + 1)} /><button type="button" aria-label={tt("حذف الصورة")} onClick={() => setPhotos((p) => p.filter((_, j) => j !== i))}>✕</button></figure>
            ))}
            {room > 0 && (
              <label className="uform__add" aria-label={tt("إضافة صورة من الجهاز")}>＋
                <input type="file" accept="image/jpeg,image/png,image/webp" multiple
                  onChange={(e) => { const list = Array.from(e.target.files ?? []); setPhotos((p) => [...p, ...list].slice(0, MAX_PHOTOS - library.length)); e.target.value = ''; }} />
              </label>
            )}
          </div>
          {room > 0 && (
            <div className="mfield">
              <MediaButton accept="image" multiple max={room} onPick={(l) => setLibrary((x) => [...x, ...l.filter((m) => !x.some((y) => y.id === m.id))].slice(0, MAX_PHOTOS - photos.length))} />
              <small className="muted">{tt("حتى")} {MAX_PHOTOS} {tt("صور — من الجهاز (＋) أو من المجلدات")}</small>
            </div>
          )}
        </section>

        <section className="uform__sec">
          <h3>{tt("الجهاز")}</h3>
          <div className="uform__grid">
            {field('name', tt("اسم الجهاز"), { required: true, hint: tt("مثال: iPhone 13 Pro 256GB أزرق") })}
            {field('ram', tt("سعة الرام (RAM)"), { hint: tt("مثال: 8GB") })}
            {field('imei', 'IMEI1', { ltr: true, mode: 'numeric' })}
            {field('imei2', tt("IMEI2 (شريحتين)"), { ltr: true, mode: 'numeric' })}
            {field('serial', tt("السيريال"), { ltr: true })}
          </div>
        </section>

        <section className="uform__sec">
          <h3>{tt("السعر")}</h3>
          <div className="uform__grid">
            {field('cost', tt("سعر الشراء — بكم شريناه ({0})", money.currency), { ltr: true, required: true, mode: 'decimal' })}
            {field('sale_price', tt("سعر البيع ({0})", money.currency), { ltr: true, required: true, mode: 'decimal', hint: cost > 0 && price > 0 ? tt("الربح المتوقع {0}", money.format(price - cost)) : undefined })}
          </div>
          <div className="seg" role="radiogroup" aria-label={tt("طريقة الصرف")}>
            <button type="button" role="radio" aria-checked={method === 'cash'} className="seg__btn" onClick={() => setMethod('cash')}>{tt("كاش من الدرج")}</button>
            <button type="button" role="radio" aria-checked={method === 'knet'} className="seg__btn" onClick={() => setMethod('knet')}>{tt("كي نت / تحويل")}</button>
          </div>
          {errors.method && <span className="field__error">{errors.method}</span>}
        </section>

        <section className="uform__sec">
          <h3>{tt("من وين شريناه")}</h3>
          <div className="chips" role="group" aria-label={tt("مصدر الشراء")}>
            {SOURCES.map((s) => <button key={s} type="button" className={`chip${f.source === s ? ' is-on' : ''}`} onClick={() => set('source')(s)}>{s}</button>)}
          </div>
          <div className="uform__grid">
            {field('source', tt("مصدر الشراء"))}
            {field('seller_name', tt("اسم العميل الذي اشترينا منه"), { required: true })}
            {field('seller_phone', tt("هاتف العميل"), { ltr: true, mode: 'tel' })}
            {field('inspection_notes', tt("ملاحظة الفحص"), { hint: tt("البطارية، الشاشة، الكاميرا…") })}
          </div>
        </section>
      </form>
    </Dialog>
  );
}
