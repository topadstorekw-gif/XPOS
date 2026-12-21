import { tt } from '../../i18n';
import type { Stocktake, StocktakeReason, StocktakeScope, StocktakeStatus } from '../../types/stocktake';

export const STOCKTAKE_STATUS: Record<StocktakeStatus, [string, string]> = {
  counting: [tt("قيد العدّ"), 'badge--work'], submitted: [tt("بانتظار الاعتماد"), 'badge--wait'],
  approved: [tt("معتمد"), 'badge--avail'], cancelled: [tt("ملغي"), 'badge--voided'],
};

const SCOPE: Record<StocktakeScope, string> = { all: tt("كل المخزون"), category: tt("تصنيف"), used: tt("المستعمل"), parts: tt("قطع الغيار") };
export const SCOPES = Object.entries(SCOPE) as [StocktakeScope, string][];
export const scopeLabel = (s: Pick<Stocktake, 'scope' | 'category'>) => (s.scope === 'category' && s.category ? tt("تصنيف: {0}", s.category.name) : SCOPE[s.scope]);

/** Why a scanned device is not expected here, and what the approver does about it (the approval never corrects it). */
export const REASON: Record<StocktakeReason, [string, string]> = {
  unknown: [tt("غير مسجل في النظام"), tt("سجّله بفاتورة شراء، أو من «قسم المستعمل» إذا اشتريته من عميل.")],
  sold: [tt("مسجّل كمباع"), tt("إذا رجع من العميل سجّل مرتجع مبيعات. وإذا لم يُسلَّم بعد فهو للعميل وليس من مخزونك.")],
  other_branch: [tt("مسجّل في فرع آخر"), tt("أنشئ نقل مخزون من ذلك الفرع إلى هذا الفرع ثم استلمه.")],
  reserved: [tt("محجوز لطلب تطبيق"), tt("لن يتغيّر عند الاعتماد: تأكد من الطلب المحجوز له.")],
  status: [tt("حالته لا تسمح ببيعه"), tt("افتح حركة الجهاز وراجع حالته قبل إعادته للمخزون.")],
};

const nf = new Intl.NumberFormat('en-US', { maximumFractionDigits: 3 });
export const fmtQty = (n: number | null | undefined) => nf.format(n ?? 0);
/** −3 / +2 with a real minus sign, isolated so it never flips inside Arabic text */
export const fmtDiff = (n: number) => `\u2066${n > 0 ? '+' : n < 0 ? '\u2212' : ''}${nf.format(Math.abs(n))}\u2069`;
export const fmtDT = (s: string | null | undefined) =>
  (s ? new Date(s).toLocaleString('en-GB', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false }) : '—');
