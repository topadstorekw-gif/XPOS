import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { auditApi } from '../api/ops';
import { AppHeader } from '../components/layout/AppHeader';
import type { AuditRow } from '../types/ops';

const fmt = (s: string) => new Date(s).toLocaleString('en-GB', { dateStyle: 'short', timeStyle: 'medium' });
const show = (v: unknown) => (v === null || v === undefined ? '—' : typeof v === 'object' ? JSON.stringify(v, null, 1) : String(v));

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
      <AppHeader title="سجل الرقابة" back={<Link to="/apps" className="appbar__back" aria-label="رجوع للتطبيقات">→</Link>} />
      <main className="sales">
        <p className="muted">سجل غير قابل للتعديل أو الحذف: كل عملية حساسة مع القيمة قبل وبعد، المستخدم، الفرع والوقت.</p>
        <div className="rbar">
          <div className="field"><label className="field__label" htmlFor="au_a">العملية</label>
            <select id="au_a" className="input" value={action} onChange={(e) => { setAction(e.target.value); setP(1); }}>
              <option value="">كل العمليات الحساسة</option>{Object.entries(actions).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
            </select></div>
          <div className="field"><label className="field__label" htmlFor="au_f">من</label><input id="au_f" className="input" type="date" value={from} onChange={(e) => { setFrom(e.target.value); setP(1); }} /></div>
          <div className="field"><label className="field__label" htmlFor="au_t">إلى</label><input id="au_t" className="input" type="date" value={to} onChange={(e) => { setTo(e.target.value); setP(1); }} /></div>
        </div>
        <div className="tscroll"><table className="stable stable--always">
          <thead><tr><th>الوقت</th><th>العملية</th><th>المستخدم</th><th>الفرع</th><th>قبل</th><th>بعد</th><th></th></tr></thead>
          <tbody>{res?.data.map((r) => (
            <tr key={r.id}>
              <td>{fmt(r.created_at)}</td><td><b>{actions[r.action] ?? r.action}</b><small className="mono" dir="ltr">{r.subject_type?.split('\\').pop()} #{r.subject_id}</small></td>
              <td>{r.user?.name ?? 'النظام'}</td><td>{r.branch?.name ?? '—'}</td>
              <td className="audit__val">{show(r.properties?.before)}</td><td className="audit__val">{show(r.properties?.after)}</td>
              <td><button type="button" className="btn btn--secondary btn--sm" onClick={() => setOpen(r)}>عرض</button></td>
            </tr>
          ))}</tbody>
        </table></div>
        {res && res.meta.last_page > 1 && (
          <nav className="spager"><button type="button" className="btn btn--secondary btn--sm" disabled={p <= 1} onClick={() => setP(p - 1)}>السابق</button>
            <span>صفحة {p} من {res.meta.last_page} · {res.meta.total}</span><button type="button" className="btn btn--secondary btn--sm" disabled={p >= res.meta.last_page} onClick={() => setP(p + 1)}>التالي</button></nav>
        )}
        {open && (
          <div className="dialog" onMouseDown={(e) => e.target === e.currentTarget && setOpen(null)}>
            <div className="dialog__box dialog__box--wide" role="dialog" aria-modal="true">
              <div className="dialog__head"><h2 className="dialog__title">{actions[open.action] ?? open.action}</h2><button type="button" className="dialog__close" onClick={() => setOpen(null)} aria-label="إغلاق">✕</button></div>
              <div className="dialog__body"><pre className="audit__pre" dir="ltr">{JSON.stringify(open.properties, null, 2)}</pre>
                <p className="muted">{fmt(open.created_at)} · {open.user?.name} · IP {open.ip_address}</p></div>
            </div>
          </div>
        )}
      </main>
    </div>
  );
}
