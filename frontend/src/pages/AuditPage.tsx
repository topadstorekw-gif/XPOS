import { useEffect, useState } from 'react';
import { auditApi } from '../api/ops';
import { AppHeader, BackLink } from '../components/layout/AppHeader';
import type { AuditRow } from '../types/ops';
import { tt } from '../i18n';
import { Icon } from '../components/ui/Icon';

const fmt = (s: string) => new Date(s).toLocaleString('en-GB', { dateStyle: 'short', timeStyle: 'medium' });
const text = (v: unknown) => (v === null || v === undefined || v === '' ? '—' : typeof v === 'object' ? JSON.stringify(v) : String(v));
/** before / after: one «field: value» line per changed field */
const show = (v: unknown) => (v && typeof v === 'object' && !Array.isArray(v)
  ? Object.entries(v).map(([k, x]) => <span key={k}><i>{k}:</i> {text(x)}</span>)
  : text(v));

/** Read-only immutable audit trail of sensitive operations. */
export function AuditPage() {
  const [actions, setActions] = useState<Record<string, string>>({});
  const [action, setAction] = useState('');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [p, setP] = useState(1);
  const [res, setRes] = useState<Awaited<ReturnType<typeof auditApi.list>> | null>(null);
  const [open, setOpen] = useState<AuditRow | null>(null);
  useEffect(() => { auditApi.actions().then(setActions).catch(() => {}); }, []);
  useEffect(() => { auditApi.list({ action, from, to, scope: action ? undefined : 'sensitive' }, p).then(setRes).catch(() => {}); }, [action, from, to, p]);

  return (
    <div className="app">
      <AppHeader title={tt("سجل الرقابة")} back={<BackLink to="/apps" label={tt("رجوع للتطبيقات")} />} />
      <main className="sales">
        <p className="muted">{tt("سجل غير قابل للتعديل أو الحذف: كل عملية حساسة مع القيمة قبل وبعد، المستخدم، الفرع والوقت.")}</p>
        <div className="rbar">
          <div className="field"><label className="field__label" htmlFor="au_a">{tt("العملية")}</label>
            <select id="au_a" className="input" value={action} onChange={(e) => { setAction(e.target.value); setP(1); }}>
              <option value="">{tt("كل العمليات الحساسة")}</option>{Object.entries(actions).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
            </select></div>
          <div className="field"><label className="field__label" htmlFor="au_f">{tt("من")}</label><input id="au_f" className="input" type="date" value={from} onChange={(e) => { setFrom(e.target.value); setP(1); }} /></div>
          <div className="field"><label className="field__label" htmlFor="au_t">{tt("إلى")}</label><input id="au_t" className="input" type="date" value={to} onChange={(e) => { setTo(e.target.value); setP(1); }} /></div>
        </div>
        <div className="tscroll"><table className="stable stable--always">
          <thead><tr><th>{tt("الوقت")}</th><th>{tt("العملية")}</th><th>{tt("المستخدم")}</th><th>{tt("الفرع")}</th><th>{tt("قبل")}</th><th>{tt("بعد")}</th><th></th></tr></thead>
          <tbody>{res?.data.map((r) => (
            <tr key={r.id}>
              <td>{fmt(r.created_at)}</td><td><b>{actions[r.action] ?? r.action}</b><small className="mono" dir="ltr">{r.subject_type?.split('\\').pop()} #{r.subject_id}</small></td>
              <td>{r.user?.name ?? tt("النظام")}</td><td>{r.branch?.name ?? '—'}</td>
              <td className="audit__val" dir="ltr">{show(r.properties?.before)}</td><td className="audit__val" dir="ltr">{show(r.properties?.after)}</td>
              <td><button type="button" className="btn btn--secondary btn--sm" onClick={() => setOpen(r)}>{tt("عرض")}</button></td>
            </tr>
          ))}</tbody>
        </table></div>
        {res && res.meta.last_page > 1 && (
          <nav className="spager"><button type="button" className="btn btn--secondary btn--sm" disabled={p <= 1} onClick={() => setP(p - 1)}>{tt("السابق")}</button>
            <span>{tt("صفحة")} {p} {tt("من")} {res.meta.last_page} · {res.meta.total}</span><button type="button" className="btn btn--secondary btn--sm" disabled={p >= res.meta.last_page} onClick={() => setP(p + 1)}>{tt("التالي")}</button></nav>
        )}
        {open && (
          <div className="dialog" onMouseDown={(e) => e.target === e.currentTarget && setOpen(null)}>
            <div className="dialog__box dialog__box--wide" role="dialog" aria-modal="true">
              <div className="dialog__head"><h2 className="dialog__title">{actions[open.action] ?? open.action}</h2><button type="button" className="dialog__close" onClick={() => setOpen(null)} aria-label={tt("إغلاق")}><Icon name="x" size={18} /></button></div>
              <div className="dialog__body"><pre className="audit__pre" dir="ltr">{JSON.stringify(open.properties, null, 2)}</pre>
                <p className="muted">{fmt(open.created_at)} · {open.user?.name} · IP {open.ip_address}</p></div>
            </div>
          </div>
        )}
      </main>
    </div>
  );
}
