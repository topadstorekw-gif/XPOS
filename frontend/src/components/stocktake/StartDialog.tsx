import { useEffect, useRef, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { newKey, type ApiError } from '../../api/client';
import { stocktakesApi } from '../../api/stocktakes';
import { tt } from '../../i18n';
import type { Stocktake, StocktakeScope, StocktakeStart } from '../../types/stocktake';
import { Alert } from '../ui/Alert';
import { Button } from '../ui/Button';
import { Dialog } from '../ui/Dialog';
import { Field } from '../ui/Field';
import { SCOPES } from './labels';

const HINT: Record<StocktakeScope, string> = {
  all: tt("كل منتجات الفرع وأجهزته."), category: tt("منتجات تصنيف واحد فقط."),
  used: tt("الأجهزة المستعملة فقط."), parts: tt("قطع غيار الصيانة فقط."),
};

/** Start of a count: what to count, and in which branch for users of all branches. */
export function StartDialog({ branches, homeId, onStarted, onClose }: {
  /** null = the user works in one branch */
  branches: { id: number; name: string }[] | null; homeId: string; onStarted: (s: Stocktake) => void; onClose: () => void;
}) {
  const [scope, setScope] = useState<StocktakeScope>('all');
  const [category, setCategory] = useState('');
  const [branch, setBranch] = useState(homeId);
  const [notes, setNotes] = useState('');
  const [categories, setCategories] = useState<{ id: number; name: string }[] | null>(null);
  const [catError, setCatError] = useState<string | null>(null);
  const [errors, setErrors] = useState<{ category?: string; branch?: string }>({});
  const [error, setError] = useState<string | null>(null);
  const [openId, setOpenId] = useState<number | null>(null);
  const [busy, setBusy] = useState(false);
  const sent = useRef({ body: '', key: '' }); // the same form sent again keeps its key: never two counts

  useEffect(() => {
    if (scope !== 'category' || categories) return;
    setCatError(null);
    stocktakesApi.categories().then(setCategories).catch((e) => setCatError((e as ApiError).message));
  }, [scope, categories]);

  async function submit(e: FormEvent) {
    e.preventDefault();
    const errs = {
      category: scope === 'category' && !category ? tt("اختر التصنيف") : undefined,
      branch: branches && !branch ? tt("اختر الفرع") : undefined,
    };
    setErrors(errs);
    if (errs.category || errs.branch || busy) return;
    const body: StocktakeStart = {
      scope, ...(branches ? { branch_id: Number(branch) } : {}), ...(scope === 'category' ? { category_id: Number(category) } : {}),
      ...(notes.trim() ? { notes: notes.trim() } : {}),
    };
    const json = JSON.stringify(body);
    if (sent.current.body !== json) sent.current = { body: json, key: newKey() };
    setBusy(true);
    setError(null);
    setOpenId(null);
    try {
      onStarted(await stocktakesApi.start(body, sent.current.key));
    } catch (err) {
      const x = err as ApiError;
      setError(x.message);
      if (x.code === 'stocktake_open' && Number(x.context?.id)) setOpenId(Number(x.context!.id)); // offer it instead of a dead end
      setBusy(false);
    }
  }

  return (
    <Dialog title={tt("بدء جرد جديد")} onClose={() => { if (!busy) onClose(); }}
      footer={<div className="row2"><Button type="button" variant="secondary" onClick={onClose} disabled={busy}>{tt("إلغاء")}</Button>
        <Button type="submit" form="stk_start" loading={busy} loadingText={tt("جارٍ تجهيز القائمة…")}>{tt("ابدأ العدّ")}</Button></div>}>
      <form id="stk_start" className="form" onSubmit={submit} noValidate>
        {error && <Alert tone="error">{error}{openId !== null && <> <Link to={`/stocktakes/${openId}`}>{tt("افتح الجرد المفتوح")}</Link></>}</Alert>}
        <div className="field">
          <span className="field__label" id="stk_scope">{tt("ماذا تجرد؟")}</span>
          <div className="seg stk__scope" role="radiogroup" aria-labelledby="stk_scope">
            {SCOPES.map(([k, l]) => (
              <button key={k} type="button" role="radio" aria-checked={scope === k} className="seg__btn" onClick={() => setScope(k)} data-autofocus={k === 'all' || undefined}>{l}</button>
            ))}
          </div>
          <span className="field__hint">{HINT[scope]}</span>
        </div>
        {scope === 'category' && (
          <Field id="stk_cat" label={tt("التصنيف")} required error={errors.category ?? catError ?? undefined}>
            <select id="stk_cat" className="select" value={category} disabled={!categories} onChange={(e) => { setCategory(e.target.value); setErrors((x) => ({ ...x, category: undefined })); }} aria-invalid={!!errors.category || undefined}>
              <option value="">{categories || catError ? tt("اختر التصنيف") : tt("جارٍ التحميل…")}</option>
              {categories?.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </select>
          </Field>
        )}
        {branches && (
          <Field id="stk_branch" label={tt("الفرع")} required error={errors.branch}>
            <select id="stk_branch" className="select" value={branch} onChange={(e) => { setBranch(e.target.value); setErrors((x) => ({ ...x, branch: undefined })); }} aria-invalid={!!errors.branch || undefined}>
              <option value="">{tt("اختر الفرع")}</option>
              {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
          </Field>
        )}
        <Field id="stk_note" label={tt("ملاحظات")} optional>
          <input id="stk_note" className="input" value={notes} maxLength={500} onChange={(e) => setNotes(e.target.value)} autoComplete="off" />
        </Field>
        <p className="muted">{tt("يستمر البيع أثناء العدّ: أي بيع أو شراء بعد البدء لا يُحسب نقصاً أو زيادة.")}</p>
      </form>
    </Dialog>
  );
}
