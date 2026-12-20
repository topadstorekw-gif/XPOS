import { MediaButton } from '../media/MediaButton';
import type { MediaPick } from '../../types/media';
import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import type { ApiError } from '../../api/client';
import { productsApi } from '../../api/products';
import { can } from '../../auth/RequireAuth';
import type { CatalogProduct, Ref, WarrantyType, WarrantyUnit } from '../../types/products';
import { duplicates, generateEan13, parseCodes } from '../../utils/barcode';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { TextField } from '../ui/TextField';

interface Props { product?: CatalogProduct; onSaved: (msg: string) => void; onClose: () => void }

type Errors = Partial<Record<string, string>>;

const W_TYPES: [WarrantyType, string][] = [['agent', 'وكيل'], ['local', 'محلي'], ['store', 'المتجر']];

/** Add / edit product. New stock enters through a purchase invoice so IMEIs keep their origin. */
export function ProductFormDialog({ product, onSaved, onClose }: Props) {
  const edit = !!product;
  const [name, setName] = useState(product?.name ?? '');
  const [cost, setCost] = useState(product?.cost_price != null ? String(product.cost_price) : '');
  const [price, setPrice] = useState(product ? String(product.sale_price) : '');
  const [qty, setQty] = useState(edit ? '' : '');
  const [alertQty, setAlertQty] = useState(product ? String(product.alert_quantity ?? 0) : '');
  const [barcode, setBarcode] = useState(product?.barcode ?? '');
  const [categoryId, setCategoryId] = useState(product?.category_id ? String(product.category_id) : '');
  const [brandId, setBrandId] = useState(product?.brand_id ? String(product.brand_id) : '');
  const [hasWarranty, setHasWarranty] = useState(!!product?.warranty_period);
  const [wPeriod, setWPeriod] = useState(product?.warranty_period ? String(product.warranty_period) : '12');
  const [wUnit, setWUnit] = useState<WarrantyUnit>(product?.warranty_unit ?? 'months');
  const [wType, setWType] = useState<WarrantyType>(product?.warranty_type ?? 'agent');
  const [tracks, setTracks] = useState(product?.tracks_imei ?? false);
  const [imeiText, setImeiText] = useState('');
  const [active, setActive] = useState(product?.is_active ?? true);
  const [image, setImage] = useState<File | null>(null);
  const [mediaId, setMediaId] = useState<number | null>(null); // picture chosen from the media library
  const [preview, setPreview] = useState<string | null>(product?.image_url ?? null);
  const [supplierId, setSupplierId] = useState('');

  const [categories, setCategories] = useState<Ref[]>([]);
  const [brands, setBrands] = useState<Ref[]>([]);
  const [suppliers, setSuppliers] = useState<Ref[]>([]);
  const [quick, setQuick] = useState<{ kind: 'category' | 'brand'; value: string } | null>(null);
  const [errors, setErrors] = useState<Errors>({});
  const [apiError, setApiError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const fileRef = useRef<HTMLInputElement>(null);

  const canCost = can('products.view_cost');
  const canCatalog = can('categories.manage');
  const imeiLocked = edit && product!.tracks_imei !== undefined && product!.quantity !== 0;

  useEffect(() => {
    productsApi.categories().then(setCategories).catch(() => {});
    productsApi.brands().then(setBrands).catch(() => {});
    if (can('suppliers.view')) productsApi.suppliers().then(setSuppliers).catch(() => {});
  }, []);
  useEffect(() => () => { if (image && preview?.startsWith('blob:')) URL.revokeObjectURL(preview); }, [image, preview]);

  /** setter that also clears the field's error */
  const ch = (key: string, setter: (v: string) => void) => (v: string) => { setter(v); setErrors((e) => (e[key] ? { ...e, [key]: undefined } : e)); };

  const codes = useMemo(() => parseCodes(imeiText), [imeiText]);
  const dups = useMemo(() => duplicates(codes), [codes]);
  const stockQty = Number(qty || 0);
  const needImeis = tracks && stockQty > 0;

  function pickImage(f: File | undefined) {
    if (!f) return;
    if (!f.type.startsWith('image/')) return setErrors((e) => ({ ...e, image: 'الملف يجب أن يكون صورة' }));
    if (f.size > 4 * 1024 * 1024) return setErrors((e) => ({ ...e, image: 'حجم الصورة أكبر من 4MB' }));
    setImage(f);
    setMediaId(null);
    setPreview(URL.createObjectURL(f));
    setErrors((e) => ({ ...e, image: undefined }));
  }
  function pickMedia(m: MediaPick | undefined) {
    if (!m) return;
    setImage(null);
    setMediaId(m.id);
    setPreview(m.url);
    setErrors((e) => ({ ...e, image: undefined }));
  }

  async function addQuick() {
    if (!quick || !quick.value.trim()) return;
    try {
      if (quick.kind === 'category') {
        const c = await productsApi.addCategory(quick.value.trim());
        setCategories((l) => [...l, c]); setCategoryId(String(c.id));
      } else {
        const b = await productsApi.addBrand(quick.value.trim());
        setBrands((l) => [...l, b]); setBrandId(String(b.id));
      }
      setQuick(null);
    } catch (e) {
      setErrors((x) => ({ ...x, [quick.kind]: (e as ApiError).fieldErrors?.name ?? (e as ApiError).message }));
    }
  }

  async function submit(e: FormEvent) {
    e.preventDefault();
    const errs: Errors = {};
    if (!name.trim()) errs.name = 'يرجى إدخال اسم المنتج';
    if (canCost && (cost === '' || !(Number(cost) >= 0))) errs.cost_price = 'يرجى إدخال سعر الشراء';
    if (price === '' || !(Number(price) >= 0)) errs.sale_price = 'يرجى إدخال سعر البيع';
    if (!edit && (qty === '' || !(Number(qty) >= 0))) errs.quantity = 'يرجى إدخال الكمية (0 إذا لا يوجد مخزون)';
    if (edit && qty !== '' && !(Number(qty) >= 0)) errs.quantity = 'كمية غير صحيحة';
    if (tracks && stockQty > 0 && !Number.isInteger(stockQty)) errs.quantity = 'منتجات IMEI بالقطعة (عدد صحيح)';
    if (hasWarranty && !(Number(wPeriod) >= 1)) errs.warranty = 'أدخل مدة الكفالة';
    if (needImeis) {
      if (dups.length) errs.imeis = 'أرقام مكررة: ' + dups.join('، ');
      else if (codes.length !== stockQty) errs.imeis = `عدد الأرقام (${codes.length}) لا يطابق الكمية (${stockQty})`;
    }
    setErrors(errs);
    if (Object.keys(errs).length) return;

    const f = new FormData();
    f.append('name', name.trim());
    if (canCost) f.append('cost_price', cost);
    f.append('sale_price', price);
    f.append(edit ? 'add_quantity' : 'quantity', String(stockQty));
    f.append('alert_quantity', alertQty || '0');
    f.append('barcode', barcode.trim());
    f.append('category_id', categoryId);
    f.append('brand_id', brandId);
    if (!imeiLocked) f.append('tracks_imei', tracks ? '1' : '0');
    f.append('warranty_period', hasWarranty ? wPeriod : '');
    f.append('warranty_unit', hasWarranty ? wUnit : '');
    f.append('warranty_type', hasWarranty ? wType : '');
    f.append('is_active', active ? '1' : '0');
    if (supplierId && stockQty > 0) f.append('supplier_id', supplierId);
    if (needImeis) codes.forEach((c) => f.append('imeis[]', c));
    if (image) f.append('image', image);
    else if (mediaId) f.append('media_file_id', String(mediaId));

    setBusy(true);
    setApiError(null);
    try {
      const r = edit ? await productsApi.update(product!.id, f) : await productsApi.create(f);
      onSaved(`${edit ? 'تم حفظ' : 'تمت إضافة'} «${r.product.name}»${r.purchase ? ` — دخل المخزون بفاتورة شراء ${r.purchase.number}` : ''}.`);
    } catch (err) {
      const a = err as ApiError;
      const fe = { ...(a.fieldErrors ?? {}) };
      if (Object.keys(fe).some((k) => k.startsWith('imeis'))) fe.imeis = Object.entries(fe).find(([k]) => k.startsWith('imeis'))![1];
      if (a.code === 'imei_exists' || a.code === 'duplicate_imei' || a.code === 'imei_count_mismatch') fe.imeis = a.message;
      setErrors(fe);
      if (!Object.keys(fe).length) setApiError(a.message);
      else if (!fe.imeis) setApiError('يرجى تصحيح الحقول المحددة');
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={edit ? `تعديل ${product!.name}` : 'إضافة منتج'} onClose={onClose} xl>
      <form className="form pform" onSubmit={submit} noValidate>
        {apiError && <Alert tone="error">{apiError}</Alert>}

        <div className="pform__grid">
          <div className="pform__main">
            <TextField id="p_name" label="اسم المنتج" value={name} onChange={ch('name', setName)} error={errors.name} required autoComplete="off" data-autofocus />

            <div className="row3">
              {canCost && <TextField id="p_cost" label="سعر الشراء" value={cost} onChange={ch('cost_price', setCost)} error={errors.cost_price} required ltr inputMode="decimal" />}
              <TextField id="p_price" label="سعر البيع" value={price} onChange={ch('sale_price', setPrice)} error={errors.sale_price} required ltr inputMode="decimal" />
              <TextField id="p_qty" label={edit ? 'إضافة كمية للمخزون' : 'الكمية'} value={qty} onChange={ch('quantity', setQty)} error={errors.quantity}
                required={!edit} optional={edit} ltr inputMode="numeric" hint={edit ? `المتوفر حالياً: ${product!.quantity}` : undefined} />
            </div>

            <div className="field">
              <label className="field__label" htmlFor="p_barcode">باركود المنتج <span className="field__opt">(اختياري)</span></label>
              <div className="inline">
                <input id="p_barcode" className="input input--ltr" value={barcode} onChange={(e) => ch('barcode', setBarcode)(e.target.value)}
                  placeholder="امسح بالقارئ أو اكتب الرقم" autoComplete="off" aria-invalid={errors.barcode ? true : undefined} />
                <button type="button" className="btn btn--secondary" onClick={() => setBarcode(generateEan13())}>توليد</button>
              </div>
              {errors.barcode && <span className="field__error">{errors.barcode}</span>}
            </div>

            <div className="row2">
              {(['category', 'brand'] as const).map((kind) => {
                const list = kind === 'category' ? categories : brands;
                const value = kind === 'category' ? categoryId : brandId;
                const setValue = kind === 'category' ? setCategoryId : setBrandId;
                const label = kind === 'category' ? 'القسم' : 'الماركة';
                return (
                  <div className="field" key={kind}>
                    <label className="field__label" htmlFor={`p_${kind}`}>{label} <span className="field__opt">(اختياري)</span></label>
                    {quick?.kind === kind ? (
                      <div className="inline">
                        <input className="input" autoFocus value={quick.value} placeholder={`اسم ${label} الجديد`}
                          onChange={(e) => setQuick({ kind, value: e.target.value })}
                          onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); addQuick(); } if (e.key === 'Escape') setQuick(null); }} />
                        <button type="button" className="btn btn--primary" onClick={addQuick}>إضافة</button>
                        <button type="button" className="btn btn--secondary" onClick={() => setQuick(null)}>إلغاء</button>
                      </div>
                    ) : (
                      <div className="inline">
                        <select id={`p_${kind}`} className="select" value={value} onChange={(e) => setValue(e.target.value)}>
                          <option value="">— بدون —</option>
                          {list.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
                        </select>
                        {canCatalog && <button type="button" className="btn btn--secondary" aria-label={`إضافة ${label}`} onClick={() => setQuick({ kind, value: '' })}>+ جديد</button>}
                      </div>
                    )}
                    {errors[kind] && <span className="field__error">{errors[kind]}</span>}
                  </div>
                );
              })}
            </div>

            <TextField id="p_alert" label="حد التنبيه للمخزون المنخفض" value={alertQty} onChange={setAlertQty} optional ltr inputMode="numeric" />
          </div>

          <div className="pform__side">
            <div className="field">
              <span className="field__label">صورة المنتج <span className="field__opt">(اختياري)</span></span>
              <button type="button" className={`pimg${preview ? ' pimg--has' : ''}`} onClick={() => fileRef.current?.click()}
                onDragOver={(e) => e.preventDefault()} onDrop={(e) => { e.preventDefault(); pickImage(e.dataTransfer.files[0]); }}>
                {preview ? <img src={preview} alt="معاينة صورة المنتج" /> : <span>اضغط لرفع صورة<br /><small>JPG / PNG حتى 4MB</small></span>}
              </button>
              <input ref={fileRef} type="file" accept="image/*" hidden onChange={(e) => pickImage(e.target.files?.[0])} />
              <div className="mfield">
                <button type="button" className="btn btn--secondary btn--sm" onClick={() => fileRef.current?.click()}>{preview ? 'تغيير — من الجهاز' : '⬆ من الجهاز'}</button>
                <MediaButton accept="image" onPick={(l) => pickMedia(l[0])} />
              </div>
              {errors.image && <span className="field__error">{errors.image}</span>}
            </div>

            <div className="field">
              <span className="field__label">حالة المنتج</span>
              <div className="seg" role="radiogroup" aria-label="حالة المنتج">
                <button type="button" role="radio" aria-checked={active} className="seg__btn" onClick={() => setActive(true)}>شغال</button>
                <button type="button" role="radio" aria-checked={!active} className="seg__btn" onClick={() => setActive(false)}>موقوف</button>
              </div>
              <span className="field__hint">{active ? 'يظهر في نقطة البيع ويمكن بيعه.' : 'لا يظهر في نقطة البيع ويُمنع بيعه حتى لو الكمية متوفرة. يبقى في القائمة والفواتير القديمة.'}</span>
            </div>
          </div>
        </div>

        <fieldset className="pset">
          <legend>
            <label className="check"><input type="checkbox" checked={hasWarranty} onChange={(e) => setHasWarranty(e.target.checked)} /> عليه كفالة</label>
          </legend>
          {hasWarranty && (
            <div className="pset__body">
              <div className="inline">
                <input className="input input--ltr pset__num" inputMode="numeric" aria-label="مدة الكفالة" value={wPeriod} onChange={(e) => ch('warranty', setWPeriod)(e.target.value)} aria-invalid={errors.warranty ? true : undefined} />
                <div className="seg" role="radiogroup" aria-label="وحدة المدة">
                  <button type="button" role="radio" aria-checked={wUnit === 'months'} className="seg__btn" onClick={() => setWUnit('months')}>شهر</button>
                  <button type="button" role="radio" aria-checked={wUnit === 'days'} className="seg__btn" onClick={() => setWUnit('days')}>يوم</button>
                </div>
              </div>
              <div className="seg" role="radiogroup" aria-label="نوع الكفالة">
                {W_TYPES.map(([k, l]) => <button key={k} type="button" role="radio" aria-checked={wType === k} className="seg__btn" onClick={() => setWType(k)}>كفالة {l}</button>)}
              </div>
              {errors.warranty && <span className="field__error">{errors.warranty}</span>}
            </div>
          )}
        </fieldset>

        <fieldset className="pset">
          <legend>
            <label className="check"><input type="checkbox" checked={tracks} disabled={imeiLocked} onChange={(e) => setTracks(e.target.checked)} /> المنتج يعتمد على IMEI / سيريال</label>
          </legend>
          {imeiLocked && <p className="field__hint">لا يمكن تغيير هذا الخيار لمنتج له مخزون.</p>}
          {tracks && (
            <div className="pset__body">
              {stockQty > 0 ? (
                <>
                  <label className="field__label" htmlFor="p_imeis">أرقام IMEI / السيريال — رقم لكل قطعة (الصق القائمة أو امسحها واحداً تلو الآخر)</label>
                  <textarea id="p_imeis" className="input textarea input--ltr" rows={5} value={imeiText} onChange={(e) => ch('imeis', setImeiText)(e.target.value)}
                    placeholder={'356789012345601\n356789012345602'} aria-invalid={errors.imeis ? true : undefined} />
                  <div className={`imeicount${codes.length === stockQty && !dups.length ? ' is-ok' : ''}`}>
                    {codes.length} / {stockQty} {codes.length === stockQty && !dups.length ? '✓ العدد مطابق' : ''}
                    {dups.length > 0 && <span> · مكرر: {dups.join('، ')}</span>}
                  </div>
                  {errors.imeis && <span className="field__error" role="alert">{errors.imeis}</span>}
                </>
              ) : <p className="field__hint">أدخل الكمية أولاً لإضافة أرقام IMEI. يمكن إضافتها لاحقاً عبر فاتورة شراء.</p>}
            </div>
          )}
        </fieldset>

        {stockQty > 0 && suppliers.length > 0 && (
          <div className="field">
            <label className="field__label" htmlFor="p_supplier">المورد لهذه الكمية <span className="field__opt">(اختياري)</span></label>
            <select id="p_supplier" className="select" value={supplierId} onChange={(e) => setSupplierId(e.target.value)}>
              <option value="">مخزون افتتاحي</option>
              {suppliers.filter((s) => s.name !== 'مخزون افتتاحي').map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
            </select>
            <span className="field__hint">الكمية تدخل المخزون بفاتورة شراء مدفوعة على فرعك، وكل IMEI يرتبط بها.</span>
          </div>
        )}

        <Button type="submit" block loading={busy} loadingText="جارٍ الحفظ…">{edit ? 'حفظ التعديلات' : 'إضافة المنتج'}</Button>
      </form>
    </Dialog>
  );
}
