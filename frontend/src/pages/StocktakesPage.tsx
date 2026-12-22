import { useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { branchesApi } from '../api/admin';
import { stocktakesApi } from '../api/stocktakes';
import { useMoney } from '../auth/company';
import { can } from '../auth/RequireAuth';
import { getSession } from '../auth/session';
import { AppHeader, BackLink } from '../components/layout/AppHeader';
import { fmtDT, fmtQty, scopeLabel, STOCKTAKE_STATUS } from '../components/stocktake/labels';
import { ListState } from '../components/stocktake/ListState';
import { ProgressBar } from '../components/stocktake/ProgressBar';
import { StartDialog } from '../components/stocktake/StartDialog';
import { usePaged } from '../components/stocktake/usePaged';
import type { Stocktake, StocktakeStatus } from '../types/stocktake';
import { tt } from '../i18n';
import { Icon } from '../components/ui/Icon';

const TABS: [StocktakeStatus | '', string][] = [['', tt("الكل")], ...(Object.entries(STOCKTAKE_STATUS) as [StocktakeStatus, [string, string]][]).map(([k, [l]]) => [k, l] as [StocktakeStatus, string])];

/** الجرد: the counts of the branch (owners / company managers: any branch), and the start of a new one. */
export function StocktakesPage() {
  const navigate = useNavigate();
  const money = useMoney();
  const me = getSession();
  const allBranches = !!me?.all_branches;
  const homeId = me?.branch ? String(me.branch.id) : '';
  const [branch, setBranch] = useState(''); // '' = all branches (branch users: their own, set by the server)
  const [branches, setBranches] = useState<{ id: number; name: string }[]>([]);
  const [status, setStatus] = useState<StocktakeStatus | ''>('');
  const [starting, setStarting] = useState(false);
  useEffect(() => { if (allBranches && can('branches.view')) branchesApi.list().then(setBranches).catch(() => {}); }, [allBranches]);

  const list = usePaged<Stocktake>(`${status}|${branch}`, 0, (page, signal) =>
    stocktakesApi.list({ status, branch_id: allBranches && branch ? Number(branch) : undefined }, page, signal));

  return (
    <div className="app">
      <AppHeader title={tt("الجرد")} back={<BackLink to="/apps" label={tt("رجوع للتطبيقات")} />} />
      <main className="sales stk">
        <div className="stk__bar">
          <p className="muted">{tt("عُدّ ما هو موجود فعلاً في الفرع، ثم يراجع المدير النتيجة ويعتمدها.")}</p>
          {allBranches && branches.length > 1 && (
            <select className="select" value={branch} onChange={(e) => setBranch(e.target.value)} aria-label={tt("الفرع")}>
              <option value="">{tt("كل الفروع")}</option>
              {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
          )}
          {can('stocktake.count') && <button type="button" className="btn btn--primary btn--lg" onClick={() => setStarting(true)}><Icon name="plus" size={18} />{tt("جرد جديد")}</button>}
        </div>
        <div className="chips" role="tablist" aria-label={tt("الحالة")}>
          {TABS.map(([k, l]) => (
            <button key={k || 'all'} type="button" role="tab" aria-selected={status === k} className={`chip${status === k ? ' is-on' : ''}`} onClick={() => setStatus(k)}>{l}</button>
          ))}
        </div>

        <ListState list={list} empty={status ? tt("لا يوجد جرد بهذه الحالة.") : tt("لا يوجد جرد بعد.")}>
          {(rows) => (
            <ul className="stk__list">
              {rows.map((s) => {
                const [label, cls] = STOCKTAKE_STATUS[s.status];
                return (
                  <li key={s.id}>
                    <Link to={`/stocktakes/${s.id}`} className="stk__open">
                      <span className="stk__top"><b><bdi>{s.number}</bdi> · {scopeLabel(s)}</b><span className={`badge ${cls}`}>{label}</span></span>
                      <span className="stk__meta">
                        {allBranches && <b>{tt("الفرع: {0}", s.branch.name)} · </b>}{s.user && <><bdi>{s.user.name}</bdi> · </>}<bdi dir="ltr">{fmtDT(s.created_at)}</bdi>
                      </span>
                      <ProgressBar progress={s.progress} />
                      {s.status === 'approved' && s.totals && (
                        <span className="stk__meta">
                          {tt("ناقص")} <b className="stk__short">{fmtQty(s.totals.missing_qty)}</b> · {tt("زايد")} <b className="stk__extra">{fmtQty(s.totals.extra_qty)}</b>
                          {s.totals.net_cost != null && <> · {tt("صافي القيمة")} <b>{money.format(s.totals.net_cost)}</b></>}
                        </span>
                      )}
                      {s.status === 'cancelled' && s.cancel_reason && <span className="stk__meta">{tt("سبب الإلغاء:")} {s.cancel_reason}</span>}
                      <span className="stk__go">
                        {s.status === 'counting' && can('stocktake.count') ? tt("متابعة العدّ")
                          : s.status === 'submitted' && can('stocktake.approve') ? tt("مراجعة واعتماد") : tt("عرض")}
                      </span>
                    </Link>
                  </li>
                );
              })}
            </ul>
          )}
        </ListState>
      </main>
      {starting && (
        <StartDialog branches={allBranches && branches.length > (homeId ? 1 : 0) ? branches : null} homeId={branch || homeId || (branches.length === 1 ? String(branches[0].id) : '')}
          onStarted={(s) => navigate(`/stocktakes/${s.id}`)} onClose={() => setStarting(false)} />
      )}
    </div>
  );
}
