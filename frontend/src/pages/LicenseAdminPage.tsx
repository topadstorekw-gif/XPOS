import { useCallback, useEffect, useState, type FormEvent } from 'react';
import type { ApiError } from '../api/client';
import { licenseAdminApi } from '../api/admin';
import { AppHeader, BackLink } from '../components/layout/AppHeader';
import { Alert } from '../components/ui/Alert';
import { Button } from '../components/ui/Button';
import { ConfirmDialog } from '../components/ui/ConfirmDialog';
import { Dialog } from '../components/ui/Dialog';
import { TextField } from '../components/ui/TextField';
import type { LicenseAudit, LicenseOverview, LicenseRow, LicenseStatus } from '../types/admin';
import type { Page } from '../types/sales';
import { isoDate } from '../utils/print';
import { tt, arrow } from '../i18n';
import { Icon } from '../components/ui/Icon';

const STATUS: Record<LicenseStatus, [string, string]> = { active: [tt("نشط"), 'badge--paid'], expired: [tt("منتهي"), 'badge--partial'], suspended: [tt("موقوف"), 'badge--unpaid'] };
const PLAN: Record<string, string> = { subscription: tt("اشتراك"), lifetime: tt("دفعة واحدة") };
const ACTION: Record<string, string> = { created: tt("إنشاء ترخيص"), updated: tt("تعديل"), suspended: tt("إيقاف (Kill-Switch)"), restored: tt("استعادة التشغيل"), renewed: tt("تجديد"), key_regenerated: tt("إعادة توليد المفتاح") };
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
  const [regen, setRegen] = useState<LicenseRow | null>(null); // in-page confirm: the native window.confirm dialog is silent in the iOS app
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
  const copy = (k: string) => navigator.clipboard?.writeText(k).then(() => setNotice(tt("تم نسخ مفتاح التفعيل"))).catch(() => setNotice(k));

  const inst = ov?.installation;
  return (
    <div className="app">
      <AppHeader title={tt("لوحة التراخيص والتحكم المركزي")} back={<BackLink to="/apps" label={tt("رجوع للتطبيقات")} />} />
      <main className="sales">
        {notice && <Alert tone="success">{notice}</Alert>}
        {error && <Alert tone="error">{error}</Alert>}

        {inst && (
          <section className={`linst${inst.valid ? '' : ' is-bad'}`}>
            <div>
              <span className="linst__k">{tt("ترخيص هذا النظام")}</span>
              <b>{inst.valid ? tt("فعال") : tt("متوقف")}</b> — {inst.message}
              <small className="mono" dir="ltr">{inst.key_masked ?? tt("بدون مفتاح")} · {inst.code}</small>
            </div>
            {!ov.server_mode && <small className="linst__hint">{tt("وضع الخادم المركزي غير مفعّل على هذا التثبيت: يمكنك إدارة السجل، ولن تتحقق الأنظمة عبر هذا الخادم حتى تفعيل XPOS_LICENSE_SERVER_MODE مع المفتاح الخاص.")}</small>}
          </section>
        )}

        <section className="kpis kpis--4">
          <button type="button" className={`kpi${status === '' ? ' is-on' : ''}`} onClick={() => setStatus('')}><span>{tt("كل التراخيص")}</span><b>{ov?.counts.total ?? '—'}</b></button>
          <button type="button" className={`kpi kpi--ok${status === 'active' ? ' is-on' : ''}`} onClick={() => setStatus('active')}><span>{tt("نشط")}</span><b>{ov?.counts.active ?? '—'}</b></button>
          <button type="button" className={`kpi kpi--warn${status === 'expired' ? ' is-on' : ''}`} onClick={() => setStatus('expired')}><span>{tt("منتهي")}</span><b>{ov?.counts.expired ?? '—'}</b></button>
          <button type="button" className={`kpi kpi--bad${status === 'suspended' ? ' is-on' : ''}`} onClick={() => setStatus('suspended')}><span>{tt("موقوف")}</span><b>{ov?.counts.suspended ?? '—'}</b></button>
        </section>

        <nav className="ptabs" role="tablist">
          <button type="button" role="tab" className="ptab" aria-selected={tab === 'licenses'} onClick={() => setTab('licenses')}>{tt("مفاتيح التفعيل")}</button>
          <button type="button" role="tab" className="ptab" aria-selected={tab === 'audit'} onClick={() => setTab('audit')}>{tt("سجل التدقيق")}</button>
        </nav>

        {tab === 'licenses' ? (
          <>
            <div className="cust__top">
              <label className="cust__search"><span className="visually-hidden">{tt("بحث")}</span>
                <input className="input" type="search" value={input} onChange={(e) => setInput(e.target.value)} placeholder={tt("ابحث باسم العميل، المفتاح أو النطاق")} /></label>
              <button type="button" className="btn btn--primary cust__add" onClick={() => setEdit('new')}><Icon name="plus" size={18} />{tt("ترخيص جديد")}</button>
            </div>
            {!data ? <p className="preview__loading">{tt("جارٍ التحميل…")}</p> : !data.data.length ? <p className="slist__empty">{tt("لا توجد تراخيص.")}</p> : (
              <ul className="lgrid">
                {data.data.map((l) => (
                  <li key={l.id} className={`lcard lcard--${l.effective_status}`}>
                    <div className="lcard__top">
                      <div><h2 className="bcard__name">{l.customer_name}</h2><span className="muted">{l.contact ?? ''}</span></div>
                      <span className={`badge ${STATUS[l.effective_status][1]}`}>{STATUS[l.effective_status][0]}</span>
                    </div>
                    <div className="lkey">
                      <code dir="ltr">{l.key}</code>
                      <button type="button" className="btn btn--secondary btn--sm" onClick={() => copy(l.key)}>{tt("نسخ")}</button>
                    </div>
                    <dl className="bcard__stats">
                      <div><dt>{tt("الخطة")}</dt><dd>{PLAN[l.plan]}</dd></div>
                      <div><dt>{tt("الفروع / المستخدمون")}</dt><dd>{l.max_branches ?? '∞'} / {l.max_users ?? '∞'}</dd></div>
                      <div><dt>{tt("البدء")}</dt><dd dir="ltr">{l.starts_at}</dd></div>
                      <div><dt>{tt("الانتهاء")}</dt><dd dir="ltr" className={l.effective_status === 'expired' ? 'due' : ''}>{l.expires_at ?? tt("دائم")}</dd></div>
                    </dl>
                    <p className="muted lcard__meta">{tt("النطاق:")} <span dir="ltr">{l.domain || tt("أي نطاق")}</span> {tt("· آخر فحص:")} <span dir="ltr">{fmtDT(l.last_check_at)}</span>{l.last_domain && <> {tt("من")} <span dir="ltr">{l.last_domain}</span></>}</p>
                    {l.suspend_reason && l.status === 'suspended' && <p className="lcard__reason">{tt("سبب الإيقاف:")} {l.suspend_reason}</p>}
                    <div className="sact">
                      {l.status === 'active'
                        ? <button type="button" className="btn btn--danger btn--sm" onClick={() => setKill(l)}>{tt("⏻ إيقاف فوري")}</button>
                        : <button type="button" className="btn btn--primary btn--sm" onClick={() => run(licenseAdminApi.setStatus(l.id, true), tt("تمت استعادة تشغيل ترخيص {0}", l.customer_name))}><Icon name="refresh" size={18} />{tt("استعادة التشغيل")}</button>}
                      <button type="button" className="btn btn--secondary btn--sm" onClick={() => setRenew(l)}>{tt("تجديد")}</button>
                      <button type="button" className="btn btn--secondary btn--sm" onClick={() => setEdit(l)}>{tt("تعديل")}</button>
                      <button type="button" className="btn btn--secondary btn--sm" onClick={() => setRegen(l)}>{tt("إعادة توليد المفتاح")}</button>
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </>
        ) : (
          <section className="pbox">
            {!audit?.data.length ? <p className="muted pbox__empty">{tt("لا توجد عمليات بعد.")}</p> : (
              <div className="tscroll"><table className="ptable">
                <thead><tr><th>{tt("الوقت")}</th><th>{tt("العملية")}</th><th>{tt("الترخيص")}</th><th>{tt("المنفّذ")}</th><th>{tt("التفاصيل")}</th></tr></thead>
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
      {regen && (
        <ConfirmDialog danger title={tt("إعادة توليد المفتاح")} confirmLabel={tt("إعادة توليد المفتاح")} onCancel={() => setRegen(null)}
          onConfirm={async () => { await licenseAdminApi.regenerate(regen.id); setRegen(null); done(tt("تم توليد مفتاح جديد")); }}
          message={<>
            <p>{tt("توليد مفتاح جديد؟ المفتاح الحالي سيتوقف عن العمل عند الفحص التالي.")}</p>
            <p><b>{regen.customer_name}</b> · <code dir="ltr">{regen.key}</code></p>
          </>} />
      )}
    </div>
  );
}

function diff(a: LicenseAudit) {
  if (!a.after) return null;
  const keys = Object.keys(a.after).filter((k) => JSON.stringify(a.before?.[k]) !== JSON.stringify(a.after?.[k]));
  return <span dir="auto">{keys.map((k) => `${k}: ${a.before ? (a.before[k] ?? '—') + ` ${arrow} ` : ''}${a.after![k] ?? '—'}`).join(' · ')}</span>;
}

function KillDialog({ license, onClose, onDone }: { license: LicenseRow; onClose: () => void; onDone: (m: string) => void }) {
  const [reason, setReason] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  async function go() {
    if (!reason.trim()) return setError(tt("اكتب سبب الإيقاف (يظهر في سجل التدقيق)"));
    setBusy(true);
    try { await licenseAdminApi.setStatus(license.id, false, reason.trim()); onDone(tt("تم إيقاف ترخيص {0} — تتوقف أنظمته عند الفحص التالي برسالة إيقاف، دون حذف أي بيانات", license.customer_name)); }
    catch (e) { setError((e as ApiError).message); } finally { setBusy(false); }
  }
  return (
    <Dialog title={tt("إيقاف فوري — {0}", license.customer_name)} onClose={onClose}>
      <div className="form">
        <Alert tone="warning">{tt("سيتم إيقاف النظام لدى العميل (HTTP 423) ويرى المستخدمون رسالة الإيقاف.")} <b>{tt("لا يتم حذف أو تعديل أي بيانات")}</b>{tt("، ويمكن الاستعادة في أي وقت.")}</Alert>
        {error && <Alert tone="error">{error}</Alert>}
        <TextField id="k_reason" label={tt("سبب الإيقاف")} value={reason} onChange={(v) => { setReason(v); setError(null); }} required data-autofocus placeholder={tt("مثال: انتهاء الاشتراك / تلاعب")} />
        <button type="button" className="btn btn--danger btn--block" disabled={busy} onClick={go}>{tt("تأكيد الإيقاف الفوري")}</button>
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
    try { await licenseAdminApi.renew(license.id, d); onDone(tt("تم تجديد ترخيص {0} {1}", license.customer_name, d ? tt("حتى {0}", d) : tt("بشكل دائم"))); }
    catch (e) { setError((e as ApiError).message); } finally { setBusy(false); }
  }
  return (
    <Dialog title={tt("تجديد ترخيص {0}", license.customer_name)} onClose={onClose}>
      <div className="form">
        {error && <Alert tone="error">{error}</Alert>}
        <p className="form__note">{tt("الانتهاء الحالي:")} <b dir="ltr">{license.expires_at ?? tt("دائم")}</b></p>
        <div className="chips">
          {[1, 3, 6, 12].map((m) => <button key={m} type="button" className="chip" onClick={() => setDate(plus(m))}>+{m} {m === 1 ? tt("شهر") : m === 12 ? tt("سنة") : tt("أشهر")}</button>)}
        </div>
        <TextField id="r_date" label={tt("تاريخ الانتهاء الجديد")} type="date" value={date} onChange={setDate} required />
        <Button block loading={busy} onClick={() => go(date)}>{tt("تجديد")}</Button>
        {license.plan === 'lifetime' && <button type="button" className="btn btn--secondary btn--block" onClick={() => go(null)}>{tt("بدون تاريخ انتهاء (دائم)")}</button>}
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
    if (!f.customer_name.trim()) errs.customer_name = tt("أدخل اسم العميل / الشركة");
    if (f.plan === 'subscription' && !f.expires_at) errs.expires_at = tt("الاشتراك يتطلب تاريخ انتهاء");
    if (f.expires_at && f.expires_at < f.starts_at) errs.expires_at = tt("تاريخ الانتهاء قبل البدء");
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
      onSaved(license ? tt("تم تحديث الترخيص") : tt("تم إنشاء الترخيص ومفتاح التفعيل"));
    } catch (err) {
      const a = err as ApiError;
      if (Object.keys(a.fieldErrors).length) setErrors(a.fieldErrors); else setApiError(a.message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog title={license ? tt("تعديل ترخيص {0}", license.customer_name) : tt("ترخيص جديد")} onClose={onClose} wide>
      <form className="form" onSubmit={submit} noValidate>
        {apiError && <Alert tone="error">{apiError}</Alert>}
        <div className="row2">
          <TextField id="l_name" label={tt("اسم العميل / الشركة")} value={f.customer_name} onChange={set('customer_name')} error={errors.customer_name} required data-autofocus />
          <TextField id="l_contact" label={tt("التواصل")} value={f.contact} onChange={set('contact')} optional />
        </div>
        <div className="field"><span className="field__label">{tt("نوع الخطة")}</span>
          <div className="seg" role="radiogroup">
            <button type="button" role="radio" aria-checked={f.plan === 'subscription'} className="seg__btn" onClick={() => set('plan')('subscription')}>{tt("اشتراك")}</button>
            <button type="button" role="radio" aria-checked={f.plan === 'lifetime'} className="seg__btn" onClick={() => set('plan')('lifetime')}>{tt("دفعة واحدة")}</button>
          </div></div>
        <div className="row2">
          <TextField id="l_mb" label={tt("الحد الأقصى للفروع")} value={f.max_branches} onChange={set('max_branches')} error={errors.max_branches} optional ltr inputMode="numeric" placeholder={tt("بدون حد")} />
          <TextField id="l_mu" label={tt("الحد الأقصى للمستخدمين")} value={f.max_users} onChange={set('max_users')} error={errors.max_users} optional ltr inputMode="numeric" placeholder={tt("بدون حد")} />
        </div>
        <div className="row2">
          <TextField id="l_start" label={tt("تاريخ البدء")} type="date" value={f.starts_at} onChange={set('starts_at')} error={errors.starts_at} required />
          <TextField id="l_end" label={tt("تاريخ الانتهاء")} type="date" value={f.expires_at} onChange={set('expires_at')} error={errors.expires_at} required={f.plan === 'subscription'} optional={f.plan !== 'subscription'} />
        </div>
        <TextField id="l_domain" label={tt("النطاق المسموح")} value={f.domain} onChange={set('domain')} optional ltr placeholder={tt("pos.example.com (فارغ = أي نطاق)")} />
        <TextField id="l_notes" label={tt("ملاحظات")} value={f.notes} onChange={set('notes')} optional />
        <Button type="submit" block loading={busy} loadingText={tt("جارٍ الحفظ…")}>{license ? tt("حفظ") : tt("إنشاء وتوليد المفتاح")}</Button>
      </form>
    </Dialog>
  );
}
