import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import type { ApiError } from '../api/client';
import { licenseAdminApi } from '../api/admin';
import { AppHeader } from '../components/layout/AppHeader';
import { Alert } from '../components/ui/Alert';
import { Button } from '../components/ui/Button';
import { Dialog } from '../components/ui/Dialog';
import { TextField } from '../components/ui/TextField';
import type { LicenseAudit, LicenseOverview, LicenseRow, LicenseStatus } from '../types/admin';
import type { Page } from '../types/sales';
import { isoDate } from '../utils/print';

const STATUS: Record<LicenseStatus, [string, string]> = { active: ['نشط', 'badge--paid'], expired: ['منتهي', 'badge--partial'], suspended: ['موقوف', 'badge--unpaid'] };
const PLAN: Record<string, string> = { subscription: 'اشتراك', lifetime: 'دفعة واحدة' };
const ACTION: Record<string, string> = { created: 'إنشاء ترخيص', updated: 'تعديل', suspended: 'إيقاف (Kill-Switch)', restored: 'استعادة التشغيل', renewed: 'تجديد', key_regenerated: 'إعادة توليد المفتاح' };
const fmtDT = (s: string | null) => (s ? new Date(s).toLocaleString('en-GB', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false }) : '—');

export function LicenseAdminPage() {
  const [tab, setTab] = useState<'licenses' | 'audit'>('licenses');
  const [ov, setOv] = useState<LicenseOverview | null>(null);
  const [input, setInput] = useState('');
  const [search, setSearch] = useState('');
  const [status, setStatus] = useState('');
  const [data, setData] = useState<Page<LicenseRow> | null>(null);
  const [audit, setAudit] = useState<Page<LicenseAudit> | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [edit, setEdit] = useState<LicenseRow | 'new' | null>(null);
  const [kill, setKill] = useState<LicenseRow | null>(null);
  const [renew, setRenew] = useState<LicenseRow | null>(null);
  const [tick, setTick] = useState(0);

  useEffect(() => { const t = setTimeout(() => setSearch(input.trim()), 300); return () => clearTimeout(t); }, [input]);
  const load = useCallback(() => {
    licenseAdminApi.overview().then(setOv).catch((e) => setError((e as ApiError).message));
    licenseAdminApi.list(search, status).then(setData).catch((e) => setError((e as ApiError).message));
    licenseAdminApi.audit().then(setAudit).catch(() => {});
  }, [search, status]);
  useEffect(load, [load, tick]);
  const done = (m: string) => { setNotice(m); setError(null); setTick((t) => t + 1); };
  const run = async (p: Promise<unknown>, m: string) => { try { await p; done(m); } catch (e) { setError((e as ApiError).message); } };
  const copy = (k: string) => navigator.clipboard?.writeText(k).then(() => setNotice('تم نسخ مفتاح التفعيل')).catch(() => setNotice(k));

  const inst = ov?.installation;
  return (
    <div className="app">
      <AppHeader title="لوحة التراخيص والتحكم المركزي" back={<Link to="/apps" className="appbar__back" aria-label="رجوع للتطبيقات">→</Link>} />
      <main className="sales">
        {notice && <Alert tone="success">{notice}</Alert>}
        {error && <Alert tone="error">{error}</Alert>}

        {inst && (
          <section className={`linst${inst.valid ? '' : ' is-bad'}`}>
            <div>
              <span className="linst__k">ترخيص هذا النظام</span>
              <b>{inst.valid ? 'فعال' : 'متوقف'}</b> — {inst.message}
              <small className="mono" dir="ltr">{inst.key_masked ?? 'بدون مفتاح'} · {inst.code}</small>
            </div>
            {!ov.server_mode && <small className="linst__hint">وضع الخادم المركزي غير مفعّل على هذا التثبيت: يمكنك إدارة السجل، ولن تتحقق الأنظمة عبر هذا الخادم حتى تفعيل XPOS_LICENSE_SERVER_MODE مع المفتاح الخاص.</small>}
          </section>
        )}

        <section className="kpis kpis--4">
          <button type="button" className={`kpi${status === '' ? ' is-on' : ''}`} onClick={() => setStatus('')}><span>كل التراخيص</span><b>{ov?.counts.total ?? '—'}</b></button>
          <button type="button" className={`kpi kpi--ok${status === 'active' ? ' is-on' : ''}`} onClick={() => setStatus('active')}><span>نشط</span><b>{ov?.counts.active ?? '—'}</b></button>
          <button type="button" className={`kpi kpi--warn${status === 'expired' ? ' is-on' : ''}`} onClick={() => setStatus('expired')}><span>منتهي</span><b>{ov?.counts.expired ?? '—'}</b></button>
          <button type="button" className={`kpi kpi--bad${status === 'suspended' ? ' is-on' : ''}`} onClick={() => setStatus('suspended')}><span>موقوف</span><b>{ov?.counts.suspended ?? '—'}</b></button>
        </section>

        <nav className="ptabs" role="tablist">
          <button type="button" role="tab" className="ptab" aria-selected={tab === 'licenses'} onClick={() => setTab('licenses')}>مفاتيح التفعيل</button>
          <button type="button" role="tab" className="ptab" aria-selected={tab === 'audit'} onClick={() => setTab('audit')}>سجل التدقيق</button>
        </nav>

        {tab === 'licenses' ? (
          <>
            <div className="cust__top">
              <label className="cust__search"><span className="visually-hidden">بحث</span>
                <input className="input" type="search" value={input} onChange={(e) => setInput(e.target.value)} placeholder="ابحث باسم العميل، المفتاح أو النطاق" /></label>
              <button type="button" className="btn btn--primary cust__add" onClick={() => setEdit('new')}>+ ترخيص جديد</button>
            </div>
            {!data ? <p className="preview__loading">جارٍ التحميل…</p> : !data.data.length ? <p className="slist__empty">لا توجد تراخيص.</p> : (
              <ul className="lgrid">
                {data.data.map((l) => (
                  <li key={l.id} className={`lcard lcard--${l.effective_status}`}>
                    <div className="lcard__top">
                      <div><h2 className="bcard__name">{l.customer_name}</h2><span className="muted">{l.contact ?? ''}</span></div>
                      <span className={`badge ${STATUS[l.effective_status][1]}`}>{STATUS[l.effective_status][0]}</span>
                    </div>
                    <div className="lkey">
                      <code dir="ltr">{l.key}</code>
                      <button type="button" className="btn btn--secondary btn--sm" onClick={() => copy(l.key)}>نسخ</button>
                    </div>
                    <dl className="bcard__stats">
                      <div><dt>الخطة</dt><dd>{PLAN[l.plan]}</dd></div>
                      <div><dt>الفروع / المستخدمون</dt><dd>{l.max_branches ?? '∞'} / {l.max_users ?? '∞'}</dd></div>
                      <div><dt>البدء</dt><dd dir="ltr">{l.starts_at}</dd></div>
                      <div><dt>الانتهاء</dt><dd dir="ltr" className={l.effective_status === 'expired' ? 'due' : ''}>{l.expires_at ?? 'دائم'}</dd></div>
                    </dl>
                    <p className="muted lcard__meta">النطاق: <span dir="ltr">{l.domain || 'أي نطاق'}</span> · آخر فحص: <span dir="ltr">{fmtDT(l.last_check_at)}</span>{l.last_domain && <> من <span dir="ltr">{l.last_domain}</span></>}</p>
                    {l.suspend_reason && l.status === 'suspended' && <p className="lcard__reason">سبب الإيقاف: {l.suspend_reason}</p>}
                    <div className="sact">
                      {l.status === 'active'
                        ? <button type="button" className="btn btn--danger btn--sm" onClick={() => setKill(l)}>⏻ إيقاف فوري</button>
                        : <button type="button" className="btn btn--primary btn--sm" onClick={() => run(licenseAdminApi.setStatus(l.id, true), `تمت استعادة تشغيل ترخيص ${l.customer_name}`)}>▶ استعادة التشغيل</button>}
                      <button type="button" className="btn btn--secondary btn--sm" onClick={() => setRenew(l)}>تجديد</button>
                      <button type="button" className="btn btn--secondary btn--sm" onClick={() => setEdit(l)}>تعديل</button>
                      <button type="button" className="btn btn--secondary btn--sm" onClick={() => { if (confirm('توليد مفتاح جديد؟ المفتاح الحالي سيتوقف عن العمل عند الفحص التالي.')) run(licenseAdminApi.regenerate(l.id), 'تم توليد مفتاح جديد'); }}>إعادة توليد المفتاح</button>
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </>
        ) : (
          <section className="pbox">
            {!audit?.data.length ? <p className="muted pbox__empty">لا توجد عمليات بعد.</p> : (
              <div className="tscroll"><table className="ptable">
                <thead><tr><th>الوقت</th><th>العملية</th><th>الترخيص</th><th>المنفّذ</th><th>التفاصيل</th></tr></thead>
                <tbody>{audit.data.map((a) => (
                  <tr key={a.id}>
                    <td className="mono" dir="ltr">{fmtDT(a.created_at)}</td>
                    <td><span className={`badge ${a.action === 'suspended' ? 'badge--unpaid' : a.action === 'restored' ? 'badge--paid' : 'badge--voided'}`}>{ACTION[a.action] ?? a.action}</span></td>
                    <td>{a.license?.customer_name ?? '—'}</td>
                    <td>{a.user?.name ?? '—'}<small dir="ltr">{a.ip}</small></td>
                    <td className="adiff">{diff(a)}{a.notes && <small>{a.notes}</small>}</td>
                  </tr>
                ))}</tbody>
              </table></div>
            )}
          </section>
        )}
      </main>

      {edit && <LicenseDialog license={edit === 'new' ? undefined : edit} onClose={() => setEdit(null)} onSaved={(m) => { setEdit(null); done(m); }} />}
      {kill && <KillDialog license={kill} onClose={() => setKill(null)} onDone={(m) => { setKill(null); done(m); }} />}
      {renew && <RenewDialog license={renew} onClose={() => setRenew(null)} onDone={(m) => { setRenew(null); done(m); }} />}
    </div>
  );
}

function diff(a: LicenseAudit) {
  if (!a.after) return null;
  const keys = Object.keys(a.after).filter((k) => JSON.stringify(a.before?.[k]) !== JSON.stringify(a.after?.[k]));
  return <span dir="auto">{keys.map((k) => `${k}: ${a.before ? (a.before[k] ?? '—') + ' ← ' : ''}${a.after![k] ?? '—'}`).join(' · ')}</span>;
}

function KillDialog({ license, onClose, onDone }: { license: LicenseRow; onClose: () => void; onDone: (m: string) => void }) {
  const [reason, setReason] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  async function go() {
    if (!reason.trim()) return setError('اكتب سبب الإيقاف (يظهر في سجل التدقيق)');
    setBusy(true);
    try { await licenseAdminApi.setStatus(license.id, false, reason.trim()); onDone(`تم إيقاف ترخيص ${license.customer_name} — تتوقف أنظمته عند الفحص التالي برسالة إيقاف، دون حذف أي بيانات`); }
    catch (e) { setError((e as ApiError).message); } finally { setBusy(false); }
  }
  return (
    <Dialog title={`إيقاف فوري — ${license.customer_name}`} onClose={onClose}>
      <div className="form">
        <Alert tone="warning">سيتم إيقاف النظام لدى العميل (HTTP 423) ويرى المستخدمون رسالة الإيقاف. <b>لا يتم حذف أو تعديل أي بيانات</b>، ويمكن الاستعادة في أي وقت.</Alert>
        {error && <Alert tone="error">{error}</Alert>}
        <TextField id="k_reason" label="سبب الإيقاف" value={reason} onChange={(v) => { setReason(v); setError(null); }} required data-autofocus placeholder="مثال: انتهاء الاشتراك / تلاعب" />
        <button type="button" className="btn btn--danger btn--block" disabled={busy} onClick={go}>تأكيد الإيقاف الفوري</button>
      </div>
    </Dialog>
  );
}

function RenewDialog({ license, onClose, onDone }: { license: LicenseRow; onClose: () => void; onDone: (m: string) => void }) {
  const base = license.expires_at && new Date(license.expires_at) > new Date() ? new Date(license.expires_at) : new Date();
  const plus = (m: number) => { const d = new Date(base); d.setMonth(d.getMonth() + m); return isoDate(d); };
  const [date, setDate] = useState(plus(12));
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  async function go(d: string | null) {
    setBusy(true);
    try { await licenseAdminApi.renew(license.id, d); onDone(`تم تجديد ترخيص ${license.customer_name} ${d ? `حتى ${d}` : 'بشكل دائم'}`); }
    catch (e) { setError((e as ApiError).message); } finally { setBusy(false); }
  }
  return (
    <Dialog title={`تجديد ترخيص ${license.customer_name}`} onClose={onClose}>
      <div className="form">
        {error && <Alert tone="error">{error}</Alert>}
        <p className="form__note">الانتهاء الحالي: <b dir="ltr">{license.expires_at ?? 'دائم'}</b></p>
        <div className="chips">
          {[1, 3, 6, 12].map((m) => <button key={m} type="button" className="chip" onClick={() => setDate(plus(m))}>+{m} {m === 1 ? 'شهر' : m === 12 ? 'سنة' : 'أشهر'}</button>)}
        </div>
        <TextField id="r_date" label="تاريخ الانتهاء الجديد" type="date" value={date} onChange={setDate} required />
        <Button block loading={busy} onClick={() => go(date)}>تجديد</Button>
        {license.plan === 'lifetime' && <button type="button" className="btn btn--secondary btn--block" onClick={() => go(null)}>بدون تاريخ انتهاء (دائم)</button>}
      </div>
    </Dialog>
  );
}

function LicenseDialog({ license, onClose, onSaved }: { license?: LicenseRow; onClose: () => void; onSaved: (m: string) => void }) {
  const [f, setF] = useState({
    customer_name: license?.customer_name ?? '', contact: license?.contact ?? '', plan: license?.plan ?? 'subscription',
    max_branches: license?.max_branches != null ? String(license.max_branches) : '', max_users: license?.max_users != null ? String(license.max_users) : '',
    starts_at: license?.starts_at ?? isoDate(new Date()), expires_at: license?.expires_at ?? '', domain: license?.domain ?? '', notes: license?.notes ?? '',
  });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [apiError, setApiError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const set = (k: keyof typeof f) => (v: string) => { setF((x) => ({ ...x, [k]: v })); setErrors({}); };

  async function submit(e: FormEvent) {
    e.preventDefault();
    const errs: Record<string, string> = {};
    if (!f.customer_name.trim()) errs.customer_name = 'أدخل اسم العميل / الشركة';
    if (f.plan === 'subscription' && !f.expires_at) errs.expires_at = 'الاشتراك يتطلب تاريخ انتهاء';
    if (f.expires_at && f.expires_at < f.starts_at) errs.expires_at = 'تاريخ الانتهاء قبل البدء';
    setErrors(errs);
    if (Object.keys(errs).length) return;
    const body = {
      customer_name: f.customer_name.trim(), contact: f.contact.trim() || null, plan: f.plan as 'subscription' | 'lifetime',
      max_branches: f.max_branches ? Number(f.max_branches) : null, max_users: f.max_users ? Number(f.max_users) : null,
      starts_at: f.starts_at, expires_at: f.expires_at || null, domain: f.domain.trim() || null, notes: f.notes.trim() || null,
    };
    setBusy(true);
    try {
      if (license) await licenseAdminApi.update(license.id, body); else await licenseAdminApi.create(body);
      onSaved(license ? 'تم تحديث الترخيص' : 'تم إنشاء الترخيص ومفتاح التفعيل');
    } catch (err) {
      const a = err as ApiError;
      if (Object.keys(a.fieldErrors).length) setErrors(a.fieldErrors); else setApiError(a.message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={license ? `تعديل ترخيص ${license.customer_name}` : 'ترخيص جديد'} onClose={onClose} wide>
      <form className="form" onSubmit={submit} noValidate>
        {apiError && <Alert tone="error">{apiError}</Alert>}
        <div className="row2">
          <TextField id="l_name" label="اسم العميل / الشركة" value={f.customer_name} onChange={set('customer_name')} error={errors.customer_name} required data-autofocus />
          <TextField id="l_contact" label="التواصل" value={f.contact} onChange={set('contact')} optional />
        </div>
        <div className="field"><span className="field__label">نوع الخطة</span>
          <div className="seg" role="radiogroup">
            <button type="button" role="radio" aria-checked={f.plan === 'subscription'} className="seg__btn" onClick={() => set('plan')('subscription')}>اشتراك</button>
            <button type="button" role="radio" aria-checked={f.plan === 'lifetime'} className="seg__btn" onClick={() => set('plan')('lifetime')}>دفعة واحدة</button>
          </div></div>
        <div className="row2">
          <TextField id="l_mb" label="الحد الأقصى للفروع" value={f.max_branches} onChange={set('max_branches')} error={errors.max_branches} optional ltr inputMode="numeric" placeholder="بدون حد" />
          <TextField id="l_mu" label="الحد الأقصى للمستخدمين" value={f.max_users} onChange={set('max_users')} error={errors.max_users} optional ltr inputMode="numeric" placeholder="بدون حد" />
        </div>
        <div className="row2">
          <TextField id="l_start" label="تاريخ البدء" type="date" value={f.starts_at} onChange={set('starts_at')} error={errors.starts_at} required />
          <TextField id="l_end" label="تاريخ الانتهاء" type="date" value={f.expires_at} onChange={set('expires_at')} error={errors.expires_at} required={f.plan === 'subscription'} optional={f.plan !== 'subscription'} />
        </div>
        <TextField id="l_domain" label="النطاق المسموح" value={f.domain} onChange={set('domain')} optional ltr placeholder="pos.example.com (فارغ = أي نطاق)" />
        <TextField id="l_notes" label="ملاحظات" value={f.notes} onChange={set('notes')} optional />
        <Button type="submit" block loading={busy} loadingText="جارٍ الحفظ…">{license ? 'حفظ' : 'إنشاء وتوليد المفتاح'}</Button>
      </form>
    </Dialog>
  );
}
