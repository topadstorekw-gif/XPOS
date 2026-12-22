import { MediaButton } from '../media/MediaButton';
import type { MediaPick } from '../../types/media';
import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import type { ApiError } from '../../api/client';
import { productsApi } from '../../api/products';
import { can } from '../../auth/RequireAuth';
import type { CatalogProduct, PartGrade, Ref, WarrantyType, WarrantyUnit } from '../../types/products';
import { GRADE } from '../repairs/labels';
import { duplicates, generateEan13, parseCodes } from '../../utils/barcode';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { TextField } from '../ui/TextField';
import { tt, listSep } from '../../i18n';
import { Icon } from '../ui/Icon';

interface Props { product?: CatalogProduct; onSaved: (msg: string) => void; onClose: () => void }

type Errors = Partial<Record<string, string>>;

const W_TYPES: [WarrantyType, string][] = [['agent', tt("وكيل")], ['local', tt("محلي")], ['store', tt("المتجر")]];

/** Add / edit product. New stock enters through a purchase invoice so IMEIs keep their origin. */
export function ProductFormDialog({ product, onSaved, onClose }: Props) {
  const edit = !!product;
  const [name, setName] = useState(product?.name_ar ?? product?.name ?? '');
  const [nameEn, setNameEn] = useState(product?.name_en ?? '');
  const [desc, setDesc] = useState(product?.description_ar ?? product?.description ?? '');
  const [descEn, setDescEn] = useState(product?.description_en ?? '');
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
  const [spare, setSpare] = useState(product?.is_spare_part ?? false);
  const [models, setModels] = useState(product?.compatible_models ?? '');
  const [grade, setGrade] = useState<PartGrade | ''>(product?.part_grade ?? '');
  const [techPrice, setTechPrice] = useState(product?.technician_price != null ? String(product.technician_price) : '');
  const [inPos, setInPos] = useState(product?.sellable_in_pos ?? true);
  const [inRepair, setInRepair] = useState(product?.usable_in_repair ?? true);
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
    if (!f.type.startsWith('image/')) return setErrors((e) => ({ ...e, image: tt("الملف يجب أن يكون صورة") }));
    if (f.size > 4 * 1024 * 1024) return setErrors((e) => ({ ...e, image: tt("حجم الصورة أكبر من 4MB") }));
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
    if (!name.trim()) errs.name = tt("يرجى إدخال اسم المنتج");
    if (canCost && (cost === '' || !(Number(cost) >= 0))) errs.cost_price = tt("يرجى إدخال سعر الشراء");
    if (price === '' || !(Number(price) >= 0)) errs.sale_price = tt("يرجى إدخال سعر البيع");
    if (!edit && (qty === '' || !(Number(qty) >= 0))) errs.quantity = tt("يرجى إدخال الكمية (0 إذا لا يوجد مخزون)");
    if (edit && qty !== '' && !(Number(qty) >= 0)) errs.quantity = tt("كمية غير صحيحة");
    if (tracks && stockQty > 0 && !Number.isInteger(stockQty)) errs.quantity = tt("منتجات IMEI بالقطعة (عدد صحيح)");
    if (hasWarranty && !(Number(wPeriod) >= 1)) errs.warranty = tt("أدخل مدة الكفالة");
    if (spare && tracks) errs.spare = tt("قطع الغيار لا تُتتبع بـ IMEI");
    else if (spare && !inPos && !inRepair) errs.spare = tt("اختر مكان استخدام القطعة: البيع المباشر أو الصيانة");
    else if (spare && techPrice !== '' && !(Number(techPrice) >= 0)) errs.spare = tt("سعر الفني غير صحيح");
    if (needImeis) {
      if (dups.length) errs.imeis = tt("أرقام مكررة: ") + dups.join(listSep);
      else if (codes.length !== stockQty) errs.imeis = tt("عدد الأرقام ({0}) لا يطابق الكمية ({1})", codes.length, stockQty);
    }
    setErrors(errs);
    if (Object.keys(errs).length) return;

    const f = new FormData();
    f.append('name', name.trim());
    f.append('name_en', nameEn.trim());
    f.append('description', desc.trim());
    f.append('description_en', descEn.trim());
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
    f.append('is_spare_part', spare ? '1' : '0');
    if (spare) {
      f.append('compatible_models', models.trim());
      f.append('part_grade', grade);
      f.append('technician_price', techPrice);
      f.append('sellable_in_pos', inPos ? '1' : '0');
      f.append('usable_in_repair', inRepair ? '1' : '0');
    }
    if (supplierId && stockQty > 0) f.append('supplier_id', supplierId);
    if (needImeis) codes.forEach((c) => f.append('imeis[]', c));
    if (image) f.append('image', image);
    else if (mediaId) f.append('media_file_id', String(mediaId));

    setBusy(true);
    setApiError(null);
    try {
      const r = edit ? await productsApi.update(product!.id, f) : await productsApi.create(f);
      onSaved(`${edit ? tt("تم حفظ") : tt("تمت إضافة")} «${r.product.name}»${r.purchase ? tt(" — دخل المخزون بفاتورة شراء {0}", r.purchase.number) : ''}.`);
    } catch (err) {
      const a = err as ApiError;
      const fe = { ...(a.fieldErrors ?? {}) };
      if (Object.keys(fe).some((k) => k.startsWith('imeis'))) fe.imeis = Object.entries(fe).find(([k]) => k.startsWith('imeis'))![1];
      if (a.code === 'imei_exists' || a.code === 'duplicate_imei' || a.code === 'imei_count_mismatch') fe.imeis = a.message;
      setErrors(fe);
      if (!Object.keys(fe).length) setApiError(a.message);
      else if (!fe.imeis) setApiError(tt("يرجى تصحيح الحقول المحددة"));
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={edit ? tt("تعديل {0}", product!.name) : tt("إضافة منتج")} onClose={onClose} xl>
      <form className="form pform" onSubmit={submit} noValidate>
        {apiError && <Alert tone="error">{apiError}</Alert>}

        <div className="pform__grid">
          <div className="pform__main">
            <div className="row2">
              <TextField id="p_name" label={tt("اسم المنتج")} value={name} onChange={ch('name', setName)} error={errors.name} required autoComplete="off" data-autofocus />
              <TextField id="p_name_en" label={tt("الاسم بالإنجليزية (اختياري)")} value={nameEn} onChange={ch('name_en', setNameEn)} error={errors.name_en} autoComplete="off" dir="ltr" />
            </div>

            <div className="row3">
              {canCost && <TextField id="p_cost" label={tt("سعر الشراء")} value={cost} onChange={ch('cost_price', setCost)} error={errors.cost_price} required ltr inputMode="decimal" />}
              <TextField id="p_price" label={tt("سعر البيع")} value={price} onChange={ch('sale_price', setPrice)} error={errors.sale_price} required ltr inputMode="decimal" />
              <TextField id="p_qty" label={edit ? tt("إضافة كمية للمخزون") : tt("الكمية")} value={qty} onChange={ch('quantity', setQty)} error={errors.quantity}
                required={!edit} optional={edit} ltr inputMode="numeric" hint={edit ? tt("المتوفر حالياً: {0}", product!.quantity) : undefined} />
            </div>

            <div className="field">
              <label className="field__label" htmlFor="p_barcode">{tt("باركود المنتج")} <span className="field__opt">{tt("(اختياري)")}</span></label>
              <div className="inline">
                <input id="p_barcode" className="input input--ltr" value={barcode} onChange={(e) => ch('barcode', setBarcode)(e.target.value)}
                  placeholder={tt("امسح بالقارئ أو اكتب الرقم")} autoComplete="off" aria-invalid={errors.barcode ? true : undefined} />
                <button type="button" className="btn btn--secondary" onClick={() => setBarcode(generateEan13())}>{tt("توليد")}</button>
              </div>
              {errors.barcode && <span className="field__error">{errors.barcode}</span>}
            </div>

            <div className="row2">
              {(['category', 'brand'] as const).map((kind) => {
                const list = kind === 'category' ? categories : brands;
                const value = kind === 'category' ? categoryId : brandId;
                const setValue = kind === 'category' ? setCategoryId : setBrandId;
                const label = kind === 'category' ? tt("القسم") : tt("الماركة");
                return (
                  <div className="field" key={kind}>
                    <label className="field__label" htmlFor={`p_${kind}`}>{label} <span className="field__opt">{tt("(اختياري)")}</span></label>
                    {quick?.kind === kind ? (
                      <div className="inline">
                        <input className="input" autoFocus value={quick.value} placeholder={tt("اسم {0} الجديد", label)}
                          onChange={(e) => setQuick({ kind, value: e.target.value })}
                          onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); addQuick(); } if (e.key === 'Escape') setQuick(null); }} />
                        <button type="button" className="btn btn--primary" onClick={addQuick}>{tt("إضافة")}</button>
                        <button type="button" className="btn btn--secondary" onClick={() => setQuick(null)}>{tt("إلغاء")}</button>
                      </div>
                    ) : (
                      <div className="inline">
                        <select id={`p_${kind}`} className="select" value={value} onChange={(e) => setValue(e.target.value)}>
                          <option value="">{tt("— بدون —")}</option>
                          {list.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
                        </select>
                        {canCatalog && <button type="button" className="btn btn--secondary" aria-label={tt("إضافة {0}", label)} onClick={() => setQuick({ kind, value: '' })}><Icon name="plus" size={18} />{tt("جديد")}</button>}
                      </div>
                    )}
                    {errors[kind] && <span className="field__error">{errors[kind]}</span>}
                  </div>
                );
              })}
            </div>

            <TextField id="p_alert" label={tt("حد التنبيه للمخزون المنخفض")} value={alertQty} onChange={setAlertQty} optional ltr inputMode="numeric" />

            <div className="row2">
              <div className="field">
                <label className="field__label" htmlFor="p_desc">{tt("الوصف (اختياري)")}</label>
                <textarea id="p_desc" className="input textarea" rows={2} value={desc} onChange={(e) => setDesc(e.target.value)} dir="rtl" />
              </div>
              <div className="field">
                <label className="field__label" htmlFor="p_desc_en">{tt("الوصف بالإنجليزية (اختياري)")}</label>
                <textarea id="p_desc_en" className="input textarea" rows={2} value={descEn} onChange={(e) => setDescEn(e.target.value)} dir="ltr" />
              </div>
            </div>
          </div>

          <div className="pform__side">
            <div className="field">
              <span className="field__label">{tt("صورة المنتج")} <span className="field__opt">{tt("(اختياري)")}</span></span>
              <button type="button" className={`pimg${preview ? ' pimg--has' : ''}`} onClick={() => fileRef.current?.click()}
                onDragOver={(e) => e.preventDefault()} onDrop={(e) => { e.preventDefault(); pickImage(e.dataTransfer.files[0]); }}>
                {preview ? <img src={preview} alt={tt("معاينة صورة المنتج")} /> : <span>{tt("اضغط لرفع صورة")}<br /><small>{tt("JPG / PNG حتى 4MB")}</small></span>}
              </button>
              <input ref={fileRef} type="file" accept="image/*" hidden onChange={(e) => pickImage(e.target.files?.[0])} />
              <div className="mfield">
                <button type="button" className="btn btn--secondary btn--sm" onClick={() => fileRef.current?.click()}><Icon name="upload" size={18} />{preview ? tt("تغيير — من الجهاز") : tt("من الجهاز")}</button>
                <MediaButton accept="image" onPick={(l) => pickMedia(l[0])} />
              </div>
              {errors.image && <span className="field__error">{errors.image}</span>}
            </div>

            <div className="field">
              <span className="field__label">{tt("حالة المنتج")}</span>
              <div className="seg" role="radiogroup" aria-label={tt("حالة المنتج")}>
                <button type="button" role="radio" aria-checked={active} className="seg__btn" onClick={() => setActive(true)}>{tt("شغال")}</button>
                <button type="button" role="radio" aria-checked={!active} className="seg__btn" onClick={() => setActive(false)}>{tt("موقوف")}</button>
              </div>
              <span className="field__hint">{active ? tt("يظهر في نقطة البيع ويمكن بيعه.") : tt("لا يظهر في نقطة البيع ويُمنع بيعه حتى لو الكمية متوفرة. يبقى في القائمة والفواتير القديمة.")}</span>
            </div>
          </div>
        </div>

        <fieldset className="pset">
          <legend>
            <label className="check"><input type="checkbox" checked={hasWarranty} onChange={(e) => setHasWarranty(e.target.checked)} /> {tt("عليه كفالة")}</label>
          </legend>
          {hasWarranty && (
            <div className="pset__body">
              <div className="inline">
                <input className="input input--ltr pset__num" inputMode="numeric" aria-label={tt("مدة الكفالة")} value={wPeriod} onChange={(e) => ch('warranty', setWPeriod)(e.target.value)} aria-invalid={errors.warranty ? true : undefined} />
                <div className="seg" role="radiogroup" aria-label={tt("وحدة المدة")}>
                  <button type="button" role="radio" aria-checked={wUnit === 'months'} className="seg__btn" onClick={() => setWUnit('months')}>{tt("شهر")}</button>
                  <button type="button" role="radio" aria-checked={wUnit === 'days'} className="seg__btn" onClick={() => setWUnit('days')}>{tt("يوم")}</button>
                </div>
              </div>
              <div className="seg" role="radiogroup" aria-label={tt("نوع الكفالة")}>
                {W_TYPES.map(([k, l]) => <button key={k} type="button" role="radio" aria-checked={wType === k} className="seg__btn" onClick={() => setWType(k)}>{tt("كفالة")} {l}</button>)}
              </div>
              {errors.warranty && <span className="field__error">{errors.warranty}</span>}
            </div>
          )}
        </fieldset>

        <fieldset className="pset">
          <legend>
            <label className="check"><input type="checkbox" checked={spare} onChange={(e) => { setSpare(e.target.checked); setErrors((x) => ({ ...x, spare: undefined })); }} /> {tt("قطعة غيار")}</label>
          </legend>
          {spare && (
            <div className="pset__body">
              <div className="field">
                <label className="field__label" htmlFor="p_models">{tt("الموديلات المتوافقة")} <span className="field__opt">{tt("(يُبحث بها في الصيانة ونقطة البيع)")}</span></label>
                <input id="p_models" className="input" dir="auto" maxLength={500} value={models} onChange={(e) => setModels(e.target.value)} placeholder="iPhone 13, iPhone 13 Pro" />
              </div>
              <div className="field">
                <span className="field__label">{tt("درجة الجودة")}</span>
                <div className="seg" role="radiogroup" aria-label={tt("درجة الجودة")}>
                  {(Object.keys(GRADE) as PartGrade[]).map((k) => (
                    <button key={k} type="button" role="radio" aria-checked={grade === k} className="seg__btn" onClick={() => setGrade(grade === k ? '' : k)}>{GRADE[k]}</button>
                  ))}
                </div>
              </div>
              <div className="field">
                <label className="field__label" htmlFor="p_tech">{tt("سعر الفني / الجملة")} <span className="field__opt">{tt("(اختياري)")}</span></label>
                <input id="p_tech" className="input input--ltr" inputMode="decimal" value={techPrice} onChange={(e) => setTechPrice(e.target.value)} />
                <span className="field__hint">{tt("سعر خاص للفنيين يختاره الكاشير من السلة. البيع تحت سعر الشراء يحتاج موافقة المدير.")}</span>
              </div>
              <label className="check"><input type="checkbox" checked={inPos} onChange={(e) => setInPos(e.target.checked)} /> {tt("قابلة للبيع المباشر في نقطة البيع")}</label>
              <label className="check"><input type="checkbox" checked={inRepair} onChange={(e) => setInRepair(e.target.checked)} /> {tt("قابلة للاستخدام في الصيانة")}</label>
              {errors.spare && <span className="field__error">{errors.spare}</span>}
            </div>
          )}
        </fieldset>

        <fieldset className="pset">
          <legend>
            <label className="check"><input type="checkbox" checked={tracks} disabled={imeiLocked} onChange={(e) => setTracks(e.target.checked)} /> {tt("المنتج يعتمد على IMEI / سيريال")}</label>
          </legend>
          {imeiLocked && <p className="field__hint">{tt("لا يمكن تغيير هذا الخيار لمنتج له مخزون.")}</p>}
          {tracks && (
            <div className="pset__body">
              {stockQty > 0 ? (
                <>
                  <label className="field__label" htmlFor="p_imeis">{tt("أرقام IMEI / السيريال — رقم لكل قطعة (الصق القائمة أو امسحها واحداً تلو الآخر)")}</label>
                  <textarea id="p_imeis" className="input textarea input--ltr" rows={5} value={imeiText} onChange={(e) => ch('imeis', setImeiText)(e.target.value)}
                    placeholder={'356789012345601\n356789012345602'} aria-invalid={errors.imeis ? true : undefined} />
                  <div className={`imeicount${codes.length === stockQty && !dups.length ? ' is-ok' : ''}`}>
                    {codes.length} / {stockQty} {codes.length === stockQty && !dups.length ? tt("✓ العدد مطابق") : ''}
                    {dups.length > 0 && <span> {tt("· مكرر:")} {dups.join(listSep)}</span>}
                  </div>
                  {errors.imeis && <span className="field__error" role="alert">{errors.imeis}</span>}
                </>
              ) : <p className="field__hint">{tt("أدخل الكمية أولاً لإضافة أرقام IMEI. يمكن إضافتها لاحقاً عبر فاتورة شراء.")}</p>}
            </div>
          )}
        </fieldset>

        {stockQty > 0 && suppliers.length > 0 && (
          <div className="field">
            <label className="field__label" htmlFor="p_supplier">{tt("المورد لهذه الكمية")} <span className="field__opt">{tt("(اختياري)")}</span></label>
            <select id="p_supplier" className="select" value={supplierId} onChange={(e) => setSupplierId(e.target.value)}>
              <option value="">{tt("مخزون افتتاحي")}</option>
              {suppliers.filter((s) => s.name !== 'مخزون افتتاحي' && s.name !== tt('مخزون افتتاحي')).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
            </select>
            <span className="field__hint">{tt("الكمية تدخل المخزون بفاتورة شراء مدفوعة على فرعك، وكل IMEI يرتبط بها.")}</span>
          </div>
        )}

        <Button type="submit" block loading={busy} loadingText={tt("جارٍ الحفظ…")}>{edit ? tt("حفظ التعديلات") : tt("إضافة المنتج")}</Button>
      </form>
    </Dialog>
  );
}
