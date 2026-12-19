import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import type { ApiError } from '../api/client';
import { branchesApi } from '../api/admin';
import { can } from '../auth/RequireAuth';
import { BranchFormDialog } from '../components/admin/BranchFormDialog';
import { StatusBadge, Toggle } from '../components/admin/Toggle';
import { TransferDialog } from '../components/admin/TransferDialog';
import { TransfersPanel } from '../components/admin/TransfersPanel';
import { AppHeader } from '../components/layout/AppHeader';
import { Alert } from '../components/ui/Alert';
import type { BranchRow } from '../types/admin';

export function BranchesPage() {
  const canManage = can('branches.manage');
  const canTransfer = can('transfers.create');
  const [rows, setRows] = useState<BranchRow[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [edit, setEdit] = useState<BranchRow | 'new' | null>(null);
  const [transfer, setTransfer] = useState<number | 'any' | null>(null);
  const [history, setHistory] = useState<BranchRow | null>(null);
  const [tick, setTick] = useState(0);

  const load = useCallback(() => { branchesApi.list().then(setRows).catch((e) => setError((e as ApiError).message)); }, []);
  useEffect(load, [load, tick]);
  const done = (m: string) => { setNotice(m); setError(null); setTick((t) => t + 1); };

  async function run(p: Promise<unknown>, msg: string) {
    try { await p; done(msg); } catch (e) { setError((e as ApiError).message); setNotice(null); }
  }

  return (
    <div className="app">
      <AppHeader title="إدارة الفروع" back={<Link to="/apps" className="appbar__back" aria-label="رجوع للتطبيقات">→</Link>} />
      <main className="sales">
        <div className="cust__top">
          <h1 className="page__title">الفروع <small>{rows?.length ?? ''}</small></h1>
          {canTransfer && rows && rows.length > 1 && <button type="button" className="btn btn--secondary cust__add" onClick={() => setTransfer('any')}>⇄ نقل مخزون</button>}
          {canManage && <button type="button" className="btn btn--primary cust__add" onClick={() => setEdit('new')}>+ فرع جديد</button>}
        </div>
        {notice && <Alert tone="success">{notice}</Alert>}
        {error && <Alert tone="error">{error}</Alert>}

        {!rows ? <p className="preview__loading">جارٍ التحميل…</p> : (
          <ul className="bgrid">
            {rows.map((b) => (
              <li key={b.id} className={`bcard${b.is_active ? '' : ' is-off'}${history?.id === b.id ? ' is-sel' : ''}`}>
                <div className="bcard__top">
                  <div>
                    <h2 className="bcard__name">{b.name} {b.is_main && <span className="badge badge--main">الفرع الرئيسي</span>}</h2>
                    <span className="mono muted" dir="ltr">{b.code}</span>
                  </div>
                  {canManage ? <Toggle on={b.is_active} label={b.name} disabled={b.is_main && b.is_active}
                    onChange={() => run(branchesApi.setStatus(b.id, !b.is_active), b.is_active ? `تم إيقاف ${b.name} — لا بيع ولا فتح وردية، والبيانات محفوظة` : `تم تشغيل ${b.name}`)} />
                    : <StatusBadge on={b.is_active} />}
                </div>
                <dl className="bcard__info">
                  <div><dt>الهاتف</dt><dd dir="ltr">{b.phone ?? '—'}</dd></div>
                  <div><dt>العنوان</dt><dd>{b.address ?? '—'}</dd></div>
                </dl>
                <dl className="bcard__stats">
                  <div><dt>المستخدمون</dt><dd>{b.users_count}</dd></div>
                  <div><dt>قطع بالمخزون</dt><dd>{Number(b.stock_units ?? 0)}</dd></div>
                  <div><dt>نقل وارد معلق</dt><dd className={b.pending_in ? 'due' : ''}>{b.pending_in}</dd></div>
                  <div><dt>ورديات مفتوحة</dt><dd>{b.open_shifts}</dd></div>
                </dl>
                <div className="sact">
                  {canTransfer && b.is_active && rows.length > 1 && <button type="button" className="btn btn--primary btn--sm" onClick={() => setTransfer(b.id)}>⇄ نقل من هذا الفرع</button>}
                  {can('transfers.view') && <button type="button" className="btn btn--secondary btn--sm" onClick={() => setHistory(history?.id === b.id ? null : b)} aria-pressed={history?.id === b.id}>سجل النقل</button>}
                  {canManage && <button type="button" className="btn btn--secondary btn--sm" onClick={() => setEdit(b)}>تعديل</button>}
                  {canManage && !b.is_main && b.is_active && <button type="button" className="btn btn--secondary btn--sm" onClick={() => run(branchesApi.setMain(b.id), `أصبح ${b.name} الفرع الرئيسي`)}>تعيين كرئيسي</button>}
                </div>
              </li>
            ))}
          </ul>
        )}

        {can('transfers.view') && <TransfersPanel branchId={history?.id} title={history ? `سجل نقل ${history.name}` : 'كل حركات النقل'} tick={tick} onChanged={done} />}
      </main>

      {edit && <BranchFormDialog branch={edit === 'new' ? undefined : edit} onClose={() => setEdit(null)} onSaved={() => { setEdit(null); done('تم حفظ الفرع'); }} />}
      {transfer && rows && <TransferDialog branches={rows} fromId={transfer === 'any' ? undefined : transfer} onClose={() => setTransfer(null)} onDone={(m) => { setTransfer(null); done(m); }} />}
    </div>
  );
}
