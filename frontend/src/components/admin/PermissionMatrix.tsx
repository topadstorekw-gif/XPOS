import type { PermissionDef } from '../../types/admin';

export const GROUPS: Record<string, string> = {
  sales: 'المبيعات ونقطة البيع', cash: 'الوردية والصندوق', customers: 'العملاء والتحصيل', products: 'المنتجات', used: 'قسم المستعمل', media: 'المجلدات (الصور والملفات)',
  inventory: 'المخزون والنقل', purchases: 'الموردون والمشتريات', reports: 'التقارير المالية والمصاريف',
  branches: 'الفروع', users: 'المستخدمون', settings: 'الإعدادات والتراخيص',
};
const ORDER = Object.keys(GROUPS);

/**
 * Permission grid. mode "role": checked = granted. mode "user": tri-state per key
 * (inherit from role / allow / deny) shown as the effective value.
 */
export function PermissionMatrix({ catalogue, isOn, onToggle, isOverridden, cashier, readOnly }: {
  catalogue: Record<string, PermissionDef[]>; isOn: (k: string) => boolean; onToggle: (k: string, on: boolean) => void;
  isOverridden?: (k: string) => boolean; cashier?: boolean; readOnly?: boolean;
}) {
  const groups = Object.keys(catalogue).sort((a, b) => (ORDER.indexOf(a) + 99) % 99 - (ORDER.indexOf(b) + 99) % 99);
  return (
    <div className="pmx">
      {groups.map((g) => (
        <fieldset key={g} className="pmx__group">
          <legend>{GROUPS[g] ?? g}</legend>
          {catalogue[g].map((p) => {
            const locked = readOnly || (cashier && p.is_sensitive) || p.key === 'licenses.manage';
            return (
              <label key={p.key} className={`pmx__row${isOverridden?.(p.key) ? ' is-over' : ''}${locked ? ' is-locked' : ''}`}>
                <input type="checkbox" checked={isOn(p.key)} disabled={locked} onChange={(e) => onToggle(p.key, e.target.checked)} />
                <span>{p.name}</span>
                {p.is_sensitive && <span className="pmx__tag" title="صلاحية حساسة — لا تُمنح للكاشير">حساسة</span>}
                {isOverridden?.(p.key) && <span className="pmx__tag pmx__tag--over">مخصّصة</span>}
              </label>
            );
          })}
        </fieldset>
      ))}
    </div>
  );
}
