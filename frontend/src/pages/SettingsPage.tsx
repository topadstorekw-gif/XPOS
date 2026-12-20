import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import type { ApiError } from '../api/client';
import { settingsApi } from '../api/ops';
import { getSession } from '../auth/session';
import { can } from '../auth/RequireAuth';
import { AppHeader } from '../components/layout/AppHeader';
import { Alert } from '../components/ui/Alert';
import { Button } from '../components/ui/Button';
import type { AppSettings, BackupRow, UpdateInfo, WhatsappRow } from '../types/ops';
import { clearClientCaches } from '../lib/freshness';

type Tab = 'print' | 'whatsapp' | 'backup' | 'update';
const fmt = (s?: string | null) => (s ? new Date(s).toLocaleString('en-GB', { dateStyle: 'short', timeStyle: 'short' }) : '—');
const size = (n: number) => (n > 1048576 ? `${(n / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(n / 1024))} KB`);

export function SettingsPage() {
  const owner = getSession()?.role.slug === 'owner';
  const tabs = ([['print', 'العملة والطباعة', true], ['whatsapp', 'واتساب', can('sales.send_whatsapp')], ['backup', 'النسخ الاحتياطي', owner], ['update', 'تحديث النظام', owner]] as [Tab, string, boolean][]).filter((t) => t[2]);
  const [tab, setTab] = useState<Tab>('print');
  return (
    <div className="app">
      <AppHeader title="الإعدادات" back={<Link to="/apps" className="appbar__back" aria-label="رجوع للتطبيقات">→</Link>} />
      <main className="sales">
        <nav className="ptabs" role="tablist">
          {tabs.map(([k, l]) => <button key={k} type="button" role="tab" className="ptab" aria-selected={tab === k} onClick={() => setTab(k)}>{l}</button>)}
        </nav>
        {tab === 'print' && <PrintTab />}
        {tab === 'whatsapp' && <WhatsappTab />}
        {tab === 'backup' && <BackupTab />}
        {tab === 'update' && <UpdateTab />}
      </main>
    </div>
  );
}

function PrintTab() {
  const [s, setS] = useState<AppSettings | null>(null);
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<{ tone: 'success' | 'error'; text: string } | null>(null);
  useEffect(() => { settingsApi.get().then(setS).catch((e) => setMsg({ tone: 'error', text: (e as ApiError).message })); }, []);
  if (!s) return msg ? <Alert tone={msg.tone}>{msg.text}</Alert> : <p className="preview__loading">جارٍ التحميل…</p>;
  const set = <K extends keyof AppSettings>(k: K, v: AppSettings[K]) => setS({ ...s, [k]: v });

  async function save() {
    if (!s) return;
    setBusy(true); setMsg(null);
    try {
      setS(await settingsApi.save({
        company: { currency: s['company.currency'] }, money: { rounding: s['money.rounding'] }, printer: { width: s['printer.width'] },
        invoice: { header: s['invoice.header'] ?? '', footer: s['invoice.footer'] ?? '', terms: s['invoice.terms'] ?? '', show_qr: s['invoice.show_qr'], default_format: s['invoice.default_format'] },
        pricing: { target_margin: s['pricing.target_margin'] ?? '' },
      }));
      setMsg({ tone: 'success', text: 'تم الحفظ — يطبَّق على الشاشة وفاتورة A4 والإيصال الحراري' });
    } catch (e) { setMsg({ tone: 'error', text: (e as ApiError).message }); } finally { setBusy(false); }
  }
  const ro = !can('settings.manage');

  return (
    <section className="pbox pset">
      {msg && <Alert tone={msg.tone}>{msg.text}</Alert>}
      <div className="pset__grid">
        <div className="field"><label className="field__label" htmlFor="st_cur">العملة</label>
          <select id="st_cur" className="input" disabled={ro} value={s['company.currency']} onChange={(e) => set('company.currency', e.target.value)}>
            {['KWD', 'SAR', 'AED', 'QAR', 'BHD', 'OMR', 'USD', 'EUR', 'EGP', 'JOD'].map((c) => <option key={c}>{c}</option>)}
          </select>
          <span className="field__hint">الخانات العشرية: {s['money.decimals']}</span></div>
        <div className="field"><label className="field__label" htmlFor="st_rnd">تقريب المبلغ النقدي</label>
          <select id="st_rnd" className="input" disabled={ro} value={s['money.rounding']} onChange={(e) => set('money.rounding', e.target.value)}>
            <option value="0">بدون تقريب</option>{['0.005', '0.01', '0.05', '0.1', '0.25', '0.5', '1'].map((r) => <option key={r} value={r}>لأقرب {r}</option>)}
          </select></div>
        <div className="field"><span className="field__label">عرض الطابعة الحرارية</span>
          <div className="seg" role="radiogroup">{(['80', '58'] as const).map((w) => (
            <button key={w} type="button" role="radio" disabled={ro} aria-checked={s['printer.width'] === w} className="seg__btn" onClick={() => set('printer.width', w)}>{w}mm</button>
          ))}</div></div>
        <div className="field"><span className="field__label">صيغة الطباعة الافتراضية</span>
          <div className="seg" role="radiogroup">{(['80mm', 'a4'] as const).map((f) => (
            <button key={f} type="button" role="radio" disabled={ro} aria-checked={s['invoice.default_format'] === f} className="seg__btn" onClick={() => set('invoice.default_format', f)}>{f === 'a4' ? 'A4' : 'حراري'}</button>
          ))}</div></div>
        <div className="field"><label className="field__label" htmlFor="st_mg">هامش الربح المستهدف % (للسعر المقترح)</label>
          <input id="st_mg" className="input input--ltr" inputMode="decimal" disabled={ro} value={s['pricing.target_margin'] ?? ''} onChange={(e) => set('pricing.target_margin', e.target.value)} placeholder="فارغ = هامش المنتج الحالي" />
          <span className="field__hint">عند تغيّر تكلفة الشراء يصل للمدير تنبيه بسعر بيع يحافظ على هذا الهامش</span></div>
      </div>
      <div className="field"><label className="field__label" htmlFor="st_h">نص رأس الفاتورة</label>
        <textarea id="st_h" className="input" rows={2} disabled={ro} value={s['invoice.header'] ?? ''} onChange={(e) => set('invoice.header', e.target.value)} placeholder="مثال: الرقم الضريبي / عرض الأسبوع" /></div>
      <div className="field"><label className="field__label" htmlFor="st_f">نص تذييل الفاتورة</label>
        <textarea id="st_f" className="input" rows={2} disabled={ro} value={s['invoice.footer'] ?? ''} onChange={(e) => set('invoice.footer', e.target.value)} placeholder="مثال: تابعونا على انستغرام @…" /></div>
      <div className="field"><label className="field__label" htmlFor="st_t">سياسة الاستبدال والاسترجاع</label>
        <textarea id="st_t" className="input" rows={3} disabled={ro} value={s['invoice.terms'] ?? ''} onChange={(e) => set('invoice.terms', e.target.value)} /></div>
      <label className="check"><input type="checkbox" disabled={ro} checked={s['invoice.show_qr']} onChange={(e) => set('invoice.show_qr', e.target.checked)} /> إظهار رمز QR لرابط الفاتورة في A4</label>
      {!ro && <Button onClick={save} loading={busy}>حفظ الإعدادات</Button>}
    </section>
  );
}

function WhatsappTab() {
  const [status, setStatus] = useState('');
  const [res, setRes] = useState<Awaited<ReturnType<typeof settingsApi.whatsapp>> | null>(null);
  const [driver, setDriver] = useState<AppSettings['whatsapp'] | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const load = useCallback(() => settingsApi.whatsapp(status).then(setRes).catch(() => {}), [status]);
  useEffect(() => { load(); settingsApi.get().then((s) => setDriver(s.whatsapp)).catch(() => {}); }, [load]);
  const STATUS: Record<string, string> = { queued: 'بالانتظار', sent: 'أُرسلت', delivered: 'وصلت', read: 'قُرئت', failed: 'فشلت' };

  async function retry(m: WhatsappRow) {
    try { await settingsApi.retryWhatsapp(m.id); setMsg(`أُعيدت محاولة الإرسال إلى ${m.phone}`); load(); } catch (e) { setMsg((e as ApiError).message); }
  }
  return (
    <section className="pbox">
      <p className="muted">مزود الإرسال: <b>{driver?.driver ?? '—'}</b> {driver && !driver.enabled && '(الإرسال الآلي غير مفعّل — يُضبط في ملف ‎.env على السيرفر)'}</p>
      {msg && <Alert tone="success">{msg}</Alert>}
      <div className="seg" role="radiogroup">{([['', 'الكل'], ['failed', 'فشلت'], ['queued', 'بالانتظار'], ['sent', 'أُرسلت']] as const).map(([k, l]) => (
        <button key={k} type="button" role="radio" aria-checked={status === k} className="seg__btn" onClick={() => setStatus(k)}>{l}</button>
      ))}</div>
      <div className="tscroll"><table className="stable stable--always">
        <thead><tr><th>الرقم</th><th>الحالة</th><th>المحاولات</th><th>الفاتورة</th><th>الوقت</th><th></th></tr></thead>
        <tbody>{res?.data.map((m) => (
          <tr key={m.id}><td dir="ltr" className="mono">{m.phone}</td>
            <td><span className={`badge badge--${m.status === 'failed' ? 'voided' : m.status === 'queued' ? 'partial' : 'paid'}`}>{STATUS[m.status] ?? m.status}</span></td>
            <td>{m.attempts}</td><td>{m.sale_invoice_id ?? '—'}</td><td>{fmt(m.sent_at ?? m.created_at)}</td>
            <td>{m.status !== 'sent' && m.status !== 'delivered' && m.status !== 'read' && <button type="button" className="btn btn--secondary btn--sm" onClick={() => retry(m)}>إعادة المحاولة</button>}</td></tr>
        ))}</tbody>
      </table></div>
    </section>
  );
}

function BackupTab() {
  const [res, setRes] = useState<Awaited<ReturnType<typeof settingsApi.backups>> | null>(null);
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<{ tone: 'success' | 'error' | 'warning'; text: string } | null>(null);
  const [file, setFile] = useState<File | null>(null);
  const [confirm, setConfirm] = useState('');
  const load = useCallback(() => settingsApi.backups().then(setRes).catch((e) => setMsg({ tone: 'error', text: (e as ApiError).message })), []);
  useEffect(() => { load(); }, [load]);
  const TYPE: Record<BackupRow['type'], string> = { manual: 'يدوية', scheduled: 'مجدولة', pre_restore: 'أمان قبل الاسترجاع', restore: 'استرجاع', pre_update: 'أمان قبل التحديث' };

  async function create() {
    setBusy(true); setMsg(null);
    try { const b = await settingsApi.createBackup(); setMsg({ tone: 'success', text: `تم إنشاء النسخة #${b.id} (${size(b.size)} · ${b.rows} سجل · ${b.files} مرفق)` }); load(); }
    catch (e) { setMsg({ tone: 'error', text: (e as ApiError).message }); } finally { setBusy(false); }
  }
  async function download(b: BackupRow) {
    const blob = await settingsApi.downloadBackup(b.id);
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob); a.download = `xpos-backup-${b.id}.zip`; a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 2000);
  }
  async function restore(backupId?: number) {
    if (confirm !== 'RESTORE') return setMsg({ tone: 'warning', text: 'اكتب RESTORE للتأكيد' });
    const fd = new FormData();
    fd.append('confirm', 'RESTORE');
    if (backupId) fd.append('backup_id', String(backupId)); else if (file) fd.append('file', file); else return;
    setBusy(true); setMsg(null);
    try { const r = await settingsApi.restore(fd); setMsg({ tone: 'success', text: `تم الاسترجاع (${r.rows} سجل). ${r.message ?? ''}` }); setConfirm(''); load(); }
    catch (e) { setMsg({ tone: 'error', text: (e as ApiError).message }); } finally { setBusy(false); }
  }

  return (
    <section className="pbox">
      {msg && <Alert tone={msg.tone}>{msg.text}</Alert>}
      <p className="muted">النسخة تشمل قاعدة البيانات كاملة والمرفقات، وتُحفظ خارج مجلد الموقع. نسخة مجدولة تلقائياً كل يوم 03:10 (آخر 14 نسخة).</p>
      <Button onClick={create} loading={busy}>إنشاء نسخة الآن</Button>
      <div className="tscroll"><table className="stable stable--always">
        <thead><tr><th>#</th><th>النوع</th><th>الحالة</th><th>الحجم</th><th>السجلات</th><th>المرفقات</th><th>بواسطة</th><th>الوقت</th><th></th></tr></thead>
        <tbody>{res?.data.map((b) => (
          <tr key={b.id}><td>{b.id}</td><td>{TYPE[b.type]}</td>
            <td><span className={`badge badge--${b.status === 'success' ? 'paid' : 'voided'}`} title={b.message ?? ''}>{b.status === 'success' ? 'ناجحة' : b.status === 'expired' ? 'منتهية' : 'فشلت'}</span></td>
            <td>{b.size ? size(b.size) : '—'}</td><td>{b.rows}</td><td>{b.files}</td><td>{b.user?.name ?? 'جدولة'}</td><td>{fmt(b.created_at)}</td>
            <td>{b.status === 'success' && b.type !== 'restore' && <div className="sact">
              <button type="button" className="btn btn--secondary btn--sm" onClick={() => download(b)}>تنزيل</button>
              <button type="button" className="btn btn--danger btn--sm" onClick={() => restore(b.id)} disabled={busy}>استرجاع</button></div>}</td></tr>
        ))}</tbody>
      </table></div>
      <div className="restore">
        <h3 className="rsub">استرجاع من ملف</h3>
        <p className="muted">الاسترجاع يستبدل البيانات الحالية بالكامل. تُؤخذ نسخة أمان تلقائياً قبل أي استرجاع.</p>
        <input type="file" accept=".zip" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
        <div className="field"><label className="field__label" htmlFor="rs_c">اكتب RESTORE للتأكيد</label>
          <input id="rs_c" className="input mono" dir="ltr" value={confirm} onChange={(e) => setConfirm(e.target.value)} /></div>
        <Button variant="secondary" onClick={() => restore()} loading={busy} disabled={!file}>استرجاع من الملف</Button>
      </div>
    </section>
  );
}

function UpdateTab() {
  const [info, setInfo] = useState<UpdateInfo | null>(null);
  const [step, setStep] = useState<'' | 'download' | 'finish'>('');
  const [msg, setMsg] = useState<{ tone: 'success' | 'error' | 'warning'; text: string } | null>(null);
  const load = useCallback(() => settingsApi.updateInfo().then(setInfo).catch((e) => setMsg({ tone: 'error', text: (e as ApiError).message })), []);
  useEffect(() => { load(); }, [load]);

  async function finish() {
    setStep('finish');
    const r = await settingsApi.finishUpdate();
    setMsg({ tone: 'success', text: `تم تحديث النظام إلى ${r.version}. أعد فتح الصفحة.` });
    await clearClientCaches();
    setTimeout(() => window.location.reload(), 2500);
  }
  async function publishMedia() {
    setMsg(null); setStep('finish');
    try {
      const r = await settingsApi.publishMedia();
      const cdn = r.purged.cdn === 'purged' ? ' و Cloudflare' : r.purged.cdn === 'failed' ? ' (تعذّر مسح Cloudflare — راجع المفاتيح)' : '';
      setMsg({ tone: r.purged.cdn === 'failed' ? 'warning' : 'success', text: `تم تحديث صور الواجهة (نسخة ${r.media_version}) ومسح كاش السيرفر${cdn}. كل زائر سيرى الصور الأحدث.` });
      await clearClientCaches();
    } catch (e) { setMsg({ tone: 'error', text: (e as ApiError).message }); }
    setStep('');
  }
  async function run() {
    if (!info || !window.confirm(`تحديث النظام من ${info.current} إلى ${info.latest}؟ تُؤخذ نسخة احتياطية أولاً، والبيانات لا تُمس.`)) return;
    setMsg(null); setStep('download');
    try { await settingsApi.applyUpdate(); await finish(); }
    catch (e) { setMsg({ tone: 'error', text: (e as ApiError).message }); setStep(''); load(); }
  }
  async function resume() {
    setMsg(null);
    try { await finish(); } catch (e) { setMsg({ tone: 'error', text: (e as ApiError).message }); setStep(''); }
  }

  return (
    <section className="pbox">
      {msg && <Alert tone={msg.tone}>{msg.text}</Alert>}
      {!info ? <p className="muted">جارٍ التحقق من التحديثات…</p> : (
        <>
          <p><b>النسخة الحالية:</b> <span className="mono">{info.current}</span> · <b>آخر نسخة:</b> <span className="mono">{info.latest}</span>{info.published_at && <span className="muted"> ({fmt(info.published_at)})</span>}</p>
          {info.pending_finish && <Alert tone="warning">تم تنزيل تحديث ولم يكتمل. اضغط «إكمال التحديث».</Alert>}
          {!info.writable && <Alert tone="error">ملفات النظام غير قابلة للكتابة. نفّذ في الطرفية مرة واحدة: <span className="mono" dir="ltr">chown -R www:www .</span> داخل مجلد النظام.</Alert>}
          {info.available ? (
            <>
              <Alert tone="warning">يوجد تحديث جديد {info.latest}{info.size ? ` (${size(info.size)})` : ''}</Alert>
              {info.notes && <pre className="muted" style={{ whiteSpace: 'pre-wrap', fontFamily: 'inherit' }}>{info.notes}</pre>}
              <Button onClick={run} loading={step !== ''} disabled={!info.writable}>{step === 'download' ? 'جارٍ التنزيل والتثبيت…' : step === 'finish' ? 'جارٍ إكمال التحديث…' : 'تحديث الآن'}</Button>
            </>
          ) : info.pending_finish ? (
            <Button onClick={resume} loading={step !== ''}>إكمال التحديث</Button>
          ) : (
            <Alert tone="success">النظام محدّث لآخر نسخة ✓</Alert>
          )}
          <p className="muted">قبل التحديث تُؤخذ نسخة احتياطية تلقائياً (تظهر في «النسخ الاحتياطي»). ملف ‎.env‎ ومجلد storage والبيانات لا تتغير.</p>
          <div className="pbox__actions">
            <Button variant="secondary" onClick={load} disabled={step !== ''}>تحقق مرة أخرى</Button>
            <Button variant="secondary" onClick={publishMedia} disabled={step !== ''}>تحديث صور الواجهة ومسح الكاش</Button>
          </div>
          <p className="muted">«تحديث صور الواجهة» يعطي صور المتجر والواجهة الرئيسية نسخة جديدة ويمسح كاش LiteSpeed / CDN، فيراها كل زائر وكل تطبيق فوراً (يتم تلقائياً مع كل تحديث).</p>
        </>
      )}
    </section>
  );
}
