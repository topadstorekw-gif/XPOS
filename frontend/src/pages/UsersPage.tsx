import { useEffect, useState } from 'react';
import type { ApiError } from '../api/client';
import { branchesApi, usersApi } from '../api/admin';
import { can } from '../auth/RequireAuth';
import { getSession } from '../auth/session';
import { PermissionMatrix } from '../components/admin/PermissionMatrix';
import { StatusBadge, Toggle } from '../components/admin/Toggle';
import { UserFormDialog } from '../components/admin/UserFormDialog';
import { AppHeader, BackLink } from '../components/layout/AppHeader';
import { Alert } from '../components/ui/Alert';
import { Button } from '../components/ui/Button';
import { Dialog } from '../components/ui/Dialog';
import type { BranchRow, PermissionDef, RoleRow, UserDetail, UserRow } from '../types/admin';
import type { Page } from '../types/sales';
import { tt, listSep } from '../i18n';
import { Icon } from '../components/ui/Icon';

const fmtDT = (s: string | null) => (s ? new Date(s).toLocaleString('en-GB', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false }) : tt("لم يدخل بعد"));

export function UsersPage() {
  const me = getSession();
  const canManage = can('users.manage');
  const isOwner = me?.role.slug === 'owner';
  const [tab, setTab] = useState<'users' | 'roles'>('users');
  const [input, setInput] = useState('');
  const [search, setSearch] = useState('');
  const [role, setRole] = useState('');
  const [status, setStatus] = useState('');
  const [page, setPage] = useState(1);
  const [data, setData] = useState<Page<UserRow> | null>(null);
  const [roles, setRoles] = useState<RoleRow[]>([]);
  const [branches, setBranches] = useState<BranchRow[]>([]);
  const [catalogue, setCatalogue] = useState<Record<string, PermissionDef[]>>({});
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [edit, setEdit] = useState<UserRow | 'new' | null>(null);
  const [perm, setPerm] = useState<UserDetail | null>(null);
  const [pwd, setPwd] = useState<UserRow | null>(null);
  const [tick, setTick] = useState(0);

  useEffect(() => { const t = setTimeout(() => setSearch(input.trim()), 300); return () => clearTimeout(t); }, [input]);
  useEffect(() => setPage(1), [search, role, status]);
  useEffect(() => {
    usersApi.list({ search, role, status }, page).then(setData).catch((e) => setError((e as ApiError).message));
  }, [search, role, status, page, tick]);
  useEffect(() => {
    if (canManage) {
      usersApi.roles().then(setRoles).catch(() => {});
      usersApi.permissions().then(setCatalogue).catch(() => {});
    }
    if (can('branches.view')) branchesApi.list().then(setBranches).catch(() => {});
  }, [canManage]);

  const done = (m: string) => { setNotice(m); setError(null); setTick((t) => t + 1); };
  const run = async (p: Promise<unknown>, m: string) => { try { await p; done(m); } catch (e) { setError((e as ApiError).message); setNotice(null); } };
  const manageable = (u: UserRow) => canManage && u.id !== me?.user.id && (isOwner || u.role.level < (roles.find((r) => r.slug === me?.role.slug)?.level ?? 0));
  const openPerms = (u: UserRow) => usersApi.show(u.id).then(setPerm).catch((e) => setError((e as ApiError).message));

  const acts = (u: UserRow) => manageable(u) && (
    <div className="sact">
      <button type="button" className="btn btn--secondary btn--sm" onClick={() => setEdit(u)}>{tt("تعديل")}</button>
      <button type="button" className="btn btn--secondary btn--sm" onClick={() => openPerms(u)}>{tt("الصلاحيات")}</button>
      <button type="button" className="btn btn--secondary btn--sm" onClick={() => setPwd(u)}>{tt("كلمة المرور")}</button>
      <button type="button" className="btn btn--secondary btn--sm" disabled={!u.active_sessions} onClick={() => run(usersApi.revokeSessions(u.id), tt("تم إنهاء {0} جلسة نشطة لـ {1}", u.active_sessions, u.name))}>{tt("إنهاء الجلسات")}</button>
    </div>
  );
  const sw = (u: UserRow) => manageable(u)
    ? <Toggle on={u.is_active} label={u.name} onText={tt("مفعّل")} offText={tt("معطّل")} onChange={() => run(usersApi.setStatus(u.id, !u.is_active), u.is_active ? tt("تم تعطيل {0} وإنهاء جلساته", u.name) : tt("تم تفعيل {0}", u.name))} />
    : <StatusBadge on={u.is_active} onText={tt("مفعّل")} offText={tt("معطّل")} />;
  const branchText = (u: UserRow) => ['owner', 'company_manager'].includes(u.role.slug) ? tt("كل الفروع") : [u.branch?.name, ...u.branches.map((b) => b.name)].filter(Boolean).join(listSep) || '—';

  return (
    <div className="app">
      <AppHeader title={tt("المستخدمون والصلاحيات")} back={<BackLink to="/apps" label={tt("رجوع للتطبيقات")} />} />
      <main className="sales">
        {canManage && (
          <nav className="ptabs" role="tablist">
            <button type="button" role="tab" className="ptab" aria-selected={tab === 'users'} onClick={() => setTab('users')}>{tt("المستخدمون")}</button>
            <button type="button" role="tab" className="ptab" aria-selected={tab === 'roles'} onClick={() => setTab('roles')}>{tt("الأدوار ومصفوفة الصلاحيات")}</button>
          </nav>
        )}
        {notice && <Alert tone="success">{notice}</Alert>}
        {error && <Alert tone="error">{error}</Alert>}

        {tab === 'users' ? (
          <>
            <div className="cust__top">
              <label className="cust__search"><span className="visually-hidden">{tt("بحث")}</span>
                <input className="input" type="search" value={input} onChange={(e) => setInput(e.target.value)} placeholder={tt("ابحث بالاسم أو اسم المستخدم")} /></label>
              <select className="input ufilter" value={role} onChange={(e) => setRole(e.target.value)} aria-label={tt("الدور")}>
                <option value="">{tt("كل الأدوار")}</option>{roles.map((r) => <option key={r.id} value={r.slug}>{r.name}</option>)}
              </select>
              <select className="input ufilter" value={status} onChange={(e) => setStatus(e.target.value)} aria-label={tt("الحالة")}>
                <option value="">{tt("الكل")}</option><option value="active">{tt("مفعّل")}</option><option value="inactive">{tt("معطّل")}</option>
              </select>
              {canManage && <button type="button" className="btn btn--primary cust__add" onClick={() => setEdit('new')}><Icon name="plus" size={18} />{tt("مستخدم جديد")}</button>}
            </div>
            {!data ? <p className="preview__loading">{tt("جارٍ التحميل…")}</p> : !data.data.length ? <p className="slist__empty">{tt("لا يوجد مستخدمون.")}</p> : (
              <>
                <table className="stable">
                  <thead><tr><th>{tt("المستخدم")}</th><th>{tt("الدور")}</th><th>{tt("الفروع")}</th><th>{tt("آخر دخول")}</th><th>{tt("جلسات نشطة")}</th><th>{tt("الحالة")}</th><th></th></tr></thead>
                  <tbody>{data.data.map((u) => (
                    <tr key={u.id}>
                      <td><b>{u.name}</b><small dir="ltr" className="mono">@{u.username}</small></td>
                      <td><span className={`rbadge rbadge--${u.role.slug}`}>{u.role.name}</span></td>
                      <td>{branchText(u)}</td>
                      <td className="mono" dir="ltr">{fmtDT(u.last_login_at)}</td>
                      <td>{u.active_sessions}</td>
                      <td>{sw(u)}</td>
                      <td>{acts(u)}</td>
                    </tr>
                  ))}</tbody>
                </table>
                <ul className="scards">{data.data.map((u) => (
                  <li key={u.id} className="scard">
                    <div className="scard__top"><span><b>{u.name}</b> <small dir="ltr" className="mono">@{u.username}</small></span>{sw(u)}</div>
                    <div className="scard__meta"><span className={`rbadge rbadge--${u.role.slug}`}>{u.role.name}</span><span>{branchText(u)}</span></div>
                    <div className="scard__meta"><span>{tt("آخر دخول:")} <span dir="ltr">{fmtDT(u.last_login_at)}</span></span><span>{u.active_sessions} {tt("جلسة")}</span></div>
                    {acts(u)}
                  </li>
                ))}</ul>
                {data.meta.last_page > 1 && (
                  <nav className="spager">
                    <button type="button" className="btn btn--secondary btn--sm" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>{tt("السابق")}</button>
                    <span>{tt("صفحة")} {data.meta.current_page} {tt("من")} {data.meta.last_page}</span>
                    <button type="button" className="btn btn--secondary btn--sm" disabled={page >= data.meta.last_page} onClick={() => setPage((p) => p + 1)}>{tt("التالي")}</button>
                  </nav>
                )}
              </>
            )}
          </>
        ) : <RolesTab roles={roles} catalogue={catalogue} isOwner={isOwner} onSaved={(m) => { done(m); usersApi.roles().then(setRoles); }} onError={setError} />}
      </main>

      {edit && <UserFormDialog user={edit === 'new' ? undefined : edit} roles={roles.filter((r) => isOwner || r.level < (roles.find((x) => x.slug === me?.role.slug)?.level ?? 0))} branches={branches}
        onClose={() => setEdit(null)} onSaved={(m) => { setEdit(null); done(m); }} />}
      {perm && <UserPermsDialog user={perm} catalogue={catalogue} rolePerms={roles.find((r) => r.id === perm.role_id)?.permissions ?? []} onClose={() => setPerm(null)} onSaved={(m) => { setPerm(null); done(m); }} />}
      {pwd && <PasswordDialog user={pwd} onClose={() => setPwd(null)} onSaved={(m) => { setPwd(null); done(m); }} />}
    </div>
  );
}

function RolesTab({ roles, catalogue, isOwner, onSaved, onError }: { roles: RoleRow[]; catalogue: Record<string, PermissionDef[]>; isOwner: boolean; onSaved: (m: string) => void; onError: (m: string) => void }) {
  const editable = roles.filter((r) => r.slug !== 'owner');
  const [sel, setSel] = useState<number | null>(null);
  const role = editable.find((r) => r.id === sel) ?? editable[0];
  const [keys, setKeys] = useState<string[]>([]);
  const [busy, setBusy] = useState(false);
  useEffect(() => { if (role) setKeys(role.permissions); }, [role]);
  if (!role) return <p className="preview__loading">{tt("جارٍ التحميل…")}</p>;
  const dirty = [...keys].sort().join() !== [...role.permissions].sort().join();

  async function save() {
    setBusy(true);
    try { await usersApi.setRolePermissions(role.id, keys); onSaved(tt("تم حفظ صلاحيات دور {0}", role.name)); } catch (e) { onError((e as ApiError).message); } finally { setBusy(false); }
  }

  return (
    <section className="pbox">
      <div className="stabs" role="tablist" aria-label={tt("الأدوار")}>
        {editable.map((r) => (
          <button key={r.id} type="button" role="tab" aria-selected={r.id === role.id} className="stab" onClick={() => setSel(r.id)}>
            <span className="stab__label">{r.name}</span><span className="stab__count">{r.permissions.length}</span>
          </button>
        ))}
      </div>
      {!isOwner && <Alert tone="warning">{tt("تعديل صلاحيات الأدوار متاح للمالك فقط — العرض للاطلاع.")}</Alert>}
      <PermissionMatrix catalogue={catalogue} isOn={(k) => keys.includes(k)} cashier={role.slug === 'cashier'} readOnly={!isOwner}
        onToggle={(k, on) => setKeys((x) => (on ? [...x, k] : x.filter((y) => y !== k)))} />
      {isOwner && <div className="sticky-save"><Button onClick={save} loading={busy} disabled={!dirty}>{tt("حفظ صلاحيات")} {role.name}</Button>{dirty && <span className="muted">{tt("تغييرات غير محفوظة")}</span>}</div>}
    </section>
  );
}

function UserPermsDialog({ user, catalogue, rolePerms, onClose, onSaved }: { user: UserDetail; catalogue: Record<string, PermissionDef[]>; rolePerms: string[]; onClose: () => void; onSaved: (m: string) => void }) {
  const [over, setOver] = useState<Record<string, boolean | null>>({});
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const roleDefault = (k: string) => rolePerms.includes(k);
  const effective = (k: string) => (k in over ? (over[k] ?? roleDefault(k)) : user.permissions[k]);
  const isOver = (k: string) => (k in over ? over[k] !== null : k in user.overrides);

  async function save() {
    setBusy(true);
    try { await usersApi.setOverrides(user.id, over); onSaved(tt("تم حفظ صلاحيات {0}", user.name)); } catch (e) { setError((e as ApiError).message); } finally { setBusy(false); }
  }

  return (
    <Dialog title={tt("صلاحيات {0} — {1}", user.name, user.role.name)} onClose={onClose} xl
      footer={<div className="sact"><Button onClick={save} loading={busy} disabled={!Object.keys(over).length}>{tt("حفظ")}</Button>
        <button type="button" className="btn btn--secondary" onClick={() => setOver(Object.fromEntries(Object.keys(user.overrides).map((k) => [k, null])))}>{tt("إرجاع لافتراضي الدور")}</button></div>}>
      {error && <Alert tone="error">{error}</Alert>}
      <p className="form__note">{tt("الصلاحيات المعلّمة «مخصّصة» تختلف عن الافتراضي لدور")} {user.role.name}{tt(". الصلاحيات الحساسة لا تُمنح للكاشير.")}</p>
      <PermissionMatrix catalogue={catalogue} isOn={effective} isOverridden={isOver} cashier={user.role.slug === 'cashier'}
        onToggle={(k, on) => setOver((x) => ({ ...x, [k]: on === roleDefault(k) ? null : on }))} />
    </Dialog>
  );
}

function PasswordDialog({ user, onClose, onSaved }: { user: UserRow; onClose: () => void; onSaved: (m: string) => void }) {
  const [p, setP] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  async function save() {
    if (p.length < 8) return setError(tt("كلمة المرور 8 أحرف على الأقل"));
    setBusy(true);
    try { await usersApi.resetPassword(user.id, p); onSaved(tt("تم تعيين كلمة مرور جديدة لـ {0} وإنهاء جلساته", user.name)); } catch (e) { setError((e as ApiError).message); } finally { setBusy(false); }
  }
  return (
    <Dialog title={tt("إعادة تعيين كلمة مرور {0}", user.name)} onClose={onClose}>
      <div className="form">
        {error && <Alert tone="error">{error}</Alert>}
        <label className="field__label" htmlFor="rp">{tt("كلمة المرور الجديدة")}</label>
        <input id="rp" className="input input--ltr" type="text" value={p} onChange={(e) => { setP(e.target.value); setError(null); }} autoComplete="off" data-autofocus />
        <button type="button" className="chip" onClick={() => setP(Math.random().toString(36).slice(2, 6) + Math.floor(1000 + Math.random() * 9000))}>{tt("توليد كلمة مرور")}</button>
        <Button block onClick={save} loading={busy}>{tt("حفظ وإنهاء الجلسات")}</Button>
      </div>
    </Dialog>
  );
}
