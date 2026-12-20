import { tt } from '../../i18n';
import type { CheckKey, CheckValue, DeviceType, PartStatus, RepairStatus, ScrapStatus } from '../../types/repairs';
import type { PartGrade } from '../../types/products';

/** Labels + badge classes shared by the repairs screens. */
export const STATUS: Record<RepairStatus, [string, string]> = {
  received: [tt("استلام للفحص"), 'badge--rcv'],
  awaiting_approval: [tt("بانتظار موافقة العميل"), 'badge--wait'],
  in_repair: [tt("قيد الإصلاح"), 'badge--work'],
  ready: [tt("جاهز للتسليم"), 'badge--avail'],
  delivered: [tt("تم التسليم والتحصيل"), 'badge--sold'],
  cancelled: [tt("مرفوض / ملغى"), 'badge--ret'],
};

export const DEVICE: Record<DeviceType, string> = {
  phone: tt("جوال"), tablet: tt("تابلت"), laptop: tt("لابتوب"), watch: tt("ساعة"), other: tt("أخرى"),
};

export const CHECKS: Record<CheckKey, string> = {
  screen: tt("الشاشة"), touch: tt("اللمس"), network: tt("الشبكة"), battery: tt("البطارية"), fingerprint: tt("البصمة / Face ID"),
  camera: tt("الكاميرا"), speaker: tt("السماعة / المايك"), charging: tt("الشحن"),
};

export const CHECK_VALUES: [CheckValue, string, string][] = [['ok', '✓', tt("سليم")], ['fault', '✗', tt("عطلان")], ['na', '—', tt("لم يُفحص")]];

export const PART: Record<PartStatus, [string, string]> = {
  reserved: [tt("محجوز"), 'badge--wait'],
  consumed: [tt("مُستهلك"), 'badge--avail'],
  released: [tt("مُلغى الحجز"), 'badge--ret'],
  scrapped: [tt("تالف"), 'badge--ret'],
};

export const SCRAP: Record<ScrapStatus, [string, string]> = {
  pending: [tt("بانتظار الاعتماد"), 'badge--wait'],
  approved: [tt("معتمد"), 'badge--ret'],
  rejected: [tt("مرفوض"), 'badge--avail'],
};

export const GRADE: Record<PartGrade, string> = {
  original: tt("أصلي / وكالة"), refurbished: tt("مجدد / مسحوب"), aftermarket: tt("تجاري درجة أولى"),
};

/** Warranty choices when closing a ticket or selling a part (days; null = none, -1 = custom). */
export const WARRANTY_CHOICES: [number | null, string][] = [
  [null, tt("بدون ضمان")], [7, tt("7 أيام")], [14, tt("14 يوم")], [30, tt("شهر")], [90, tt("3 أشهر")], [-1, tt("مدة مخصصة")],
];

export const DEFAULT_TERMS = tt("الضمان لا يشمل الكسر أو السوائل أو سوء الاستخدام");

export const fmtDate = (s: string | null | undefined) => (s ? new Date(s).toLocaleDateString('en-GB') : '—');
export const fmtDateTime = (s: string | null | undefined) =>
  s ? new Date(s).toLocaleString('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—';
