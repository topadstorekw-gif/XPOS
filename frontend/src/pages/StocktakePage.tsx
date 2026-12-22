import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import { newKey, type ApiError } from '../api/client';
import { stocktakesApi } from '../api/stocktakes';
import { useMoney } from '../auth/company';
import { can } from '../auth/RequireAuth';
import { AppHeader, BackLink } from '../components/layout/AppHeader';
import { RepairAskDialog } from '../components/repairs/RepairAskDialog';
import { CountPanel } from '../components/stocktake/CountPanel';
import { fmtDT, fmtQty, scopeLabel, STOCKTAKE_STATUS } from '../components/stocktake/labels';
import { ProgressBar } from '../components/stocktake/ProgressBar';
import { RejectedScans } from '../components/stocktake/RejectedScans';
import { ReviewPanel } from '../components/stocktake/ReviewPanel';
import { useScanQueue } from '../components/stocktake/scanQueue';
import { Alert } from '../components/ui/Alert';
import { ConfirmDialog } from '../components/ui/ConfirmDialog';
import { printHtml } from '../utils/print';
import type { Stocktake, StocktakeItem } from '../types/stocktake';
import { localName, tt } from '../i18n';

const POLL = 20_000;
type Modal = { kind: 'submit'; key: string } | { kind: 'cancel' } | { kind: 'reopen' } | { kind: 'recount'; item: StocktakeItem } | null;

/** One stocktake: the count for the clerk, shortages and surpluses for the approver, then the read-only result. */
export function StocktakePage() {
  const id = Number(useParams().id);
  return <OneStocktake key={id} id={id} />;
}

function OneStocktake({ id }: { id: number }) {
  const money = useMoney();
  const [queue, state] = useScanQueue(id);
  const [data, setData] = useState<Stocktake | null>(null);
  const [error, setError] = useState<ApiError | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [failed, setFailed] = useState<string | null>(null);
  const [view, setView] = useState<'count' | 'review'>('count');
  const [find, setFind] = useState('');
  const [rev, setRev] = useState(0); // quiet reload of the lists
  const [modal, setModal] = useState<Modal>(null);
  const [printing, setPrinting] = useState(false);
  const [params, setParams] = useSearchParams();

  const load = useCallback(async (signal?: AbortSignal) => {
    const since = Date.now();
    try {
      const d = await stocktakesApi.show(id, signal);
      queue.learnClock(d.server_time);
      if (signal?.aborted) return undefined;
      setData(d);
      setError(null);
      queue.learnProgress(d.progress, since);
      return d;
    } catch (e) {
      if (!signal?.aborted) setError(e as ApiError);
      return undefined;
    }
  }, [id, queue]);
  useEffect(() => {
    const ac = new AbortController();
    void load(ac.signal);
    return () => ac.abort();
  }, [load]);

  const counting = data?.status === 'counting';
  const canCount = can('stocktake.count');
  const canApprove = can('stocktake.approve') && data?.blind === false;
  const editable = !!counting && canCount;
  const review = !!data && !data.blind && (!counting || view === 'review' || !canCount);

  // sent, reopened or cancelled from another device
  useEffect(() => { if (state.conflict) void load(); }, [state.conflict, load]);
  // two clerks on one count: see each other's work (the lists wait while something is being typed)
  const seen = useRef('');
  useEffect(() => {
    if (!counting) return;
    const t = setInterval(() => {
      if (document.visibilityState !== 'visible' || queue.snapshot().ops.length) return;
      void load().then((d) => {
        const now = JSON.stringify(d?.progress ?? null);
        const el = document.activeElement;
        const typing = el instanceof HTMLInputElement && el.classList.contains('stk__num');
        if (d && now !== seen.current && !typing) { if (seen.current) setRev((n) => n + 1); seen.current = now; }
      });
    }, POLL);
    return () => clearInterval(t);
  }, [counting, load, queue]);

  // /stocktakes/5?type=CODE — a code scanned before the page opened: counted once, then removed from the address
  const type = params.get('type');
  const typed = useRef<string | null>(null);
  useEffect(() => {
    if (!type || !data || typed.current === type) return;
    typed.current = type;
    setParams((p) => { p.delete('type'); return p; }, { replace: true });
    if (editable) queue.scan(type);
  }, [type, data, editable, queue, setParams]);

  function changed(d: Stocktake | null, message: string) {
    if (d?.status) {
      setData(d);
      queue.learnProgress(d.progress, Date.now());
      window.scrollTo(0, 0); // the approve button is at the end of a long list, the result is at the top
    } else void load();
    setRev((n) => n + 1);
    setNotice(message || null);
    setFailed(null);
  }
  /** its old quantity is cleared first: scanning it again would add to it */
  async function recount(item: StocktakeItem) {
    if (!counting) setData(await stocktakesApi.reopen(id));
    queue.total(item, null);
    setModal(null);
    setFind(item.product.barcode || item.product.sku || localName(item.product));
    setView('count');
    setNotice(null);
  }
  async function print() {
    setPrinting(true);
    setFailed(null);
    try { printHtml(await stocktakesApi.print(id)); } catch (e) { setFailed((e as ApiError).message); } finally { setPrinting(false); }
  }

  const back = <BackLink to="/stocktakes" label={tt("رجوع لقائمة الجرد")} />;
  if (!data) {
    return (
      <div className="app">
        <AppHeader tabs={false} title={tt("الجرد")} back={back} />
        <main className="sales stk">
          {error ? (
            <div className="stk__error">
              <Alert tone="error">{error.message}</Alert>
              <div className="sact">
                {error.status !== 404 && error.status !== 403 && <button type="button" className="btn btn--secondary" onClick={() => { setError(null); void load(); }}>{tt("إعادة المحاولة")}</button>}
                <Link to="/stocktakes" className="btn btn--secondary">{tt("قائمة الجرد")}</Link>
              </div>
            </div>
          ) : <p className="muted" aria-busy="true">{tt("جارٍ التحميل…")}</p>}
        </main>
      </div>
    );
  }

  const progress = state.progress ?? data.progress;
  const left = Math.max(0, progress.items - progress.counted_items);
  const [label, cls] = STOCKTAKE_STATUS[data.status];
  const canCancel = counting ? canCount : data.status === 'submitted' && canApprove;
  const by = (who: { name: string } | null, at: string | null): ReactNode => <>{who && <><bdi>{who.name}</bdi> · </>}<bdi dir="ltr">{fmtDT(at)}</bdi></>;

  return (
    <div className="app">
      <AppHeader tabs={false} title={tt("الجرد")} back={back} />
      <main className="sales stk">
        <section className="stk__head" aria-label={tt("الجرد {0}", data.number)}>
          <div className="stk__top"><h1><bdi>{data.number}</bdi> · {scopeLabel(data)}</h1><span className={`badge ${cls}`}>{label}</span></div>
          <div className="stk__meta"><b><bdi>{data.branch.name}</bdi></b> · {tt("بدأه")} {by(data.user, data.created_at)}</div>
          {data.submitted_at && data.status !== 'counting' && <div className="stk__meta">{tt("أرسل العدّ")} {by(data.submitted_by, data.submitted_at)}</div>}
          {data.approved_at && data.status === 'approved' && <div className="stk__meta">{tt("اعتمده")} {by(data.approved_by, data.approved_at)}{data.uncounted_as_zero && <> · {tt("اعتُبر غير المعدود صفراً")}</>}</div>}
          {data.notes && <div className="stk__meta">{tt("ملاحظات")}: <bdi>{data.notes}</bdi></div>}
          {data.approval_notes && <div className="stk__meta">{tt("ملاحظات الاعتماد")}: <bdi>{data.approval_notes}</bdi></div>}
          <ProgressBar progress={progress} />
          <div className="stk__headacts">
            {editable && <button type="button" className="btn btn--primary" disabled={!!state.stuck} onClick={() => { void load(); setModal({ kind: 'submit', key: newKey() }); }}>{tt("إنهاء العدّ وإرساله")}</button>}
            {data.status === 'submitted' && canApprove && <button type="button" className="btn btn--secondary" onClick={() => setModal({ kind: 'reopen' })}>{tt("إعادة فتح العدّ")}</button>}
            <button type="button" className="btn btn--secondary" disabled={printing} onClick={() => void print()}>{tt("طباعة")}</button>
            {canCancel && <button type="button" className="btn btn--secondary" onClick={() => setModal({ kind: 'cancel' })}>{tt("إلغاء الجرد")}</button>}
          </div>
          {editable && state.stuck && <small className="muted">{tt("يُفعَّل الإرسال بعد وصول كل المسح إلى الخادم.")}</small>}
        </section>

        {notice && <Alert tone="success">{notice}</Alert>}
        {failed && <Alert tone="error">{failed}</Alert>}
        {error && (
          <div className="stk__error"><Alert tone="error">{error.message}</Alert><button type="button" className="btn btn--secondary btn--sm" onClick={() => void load()}>{tt("إعادة المحاولة")}</button></div>
        )}
        {data.status === 'cancelled' && <Alert tone="warning" title={tt("أُلغي هذا الجرد ولم يتغيّر المخزون")}>{data.cancel_reason}{data.cancelled_at && <> · <bdi dir="ltr">{fmtDT(data.cancelled_at)}</bdi></>}</Alert>}
        {data.status === 'submitted' && !canApprove && <Alert tone="success">{tt("أُرسل العدّ وهو بانتظار مراجعة المدير واعتماده.")}</Alert>}
        {data.blind && counting && <p className="muted stk__blind">{tt("عُدّ ما تراه أمامك فقط، والمدير يراجع النتيجة.")}</p>}

        {counting && !data.blind && canCount && (
          <div className="seg stk__view" role="radiogroup" aria-label={tt("العرض")}>
            <button type="button" role="radio" aria-checked={view === 'count'} className="seg__btn" onClick={() => setView('count')}>{tt("العدّ")}</button>
            <button type="button" role="radio" aria-checked={view === 'review'} className="seg__btn" onClick={() => { setView('review'); setFind(''); void load(); }}>{tt("النتيجة حتى الآن")}</button>
          </div>
        )}

        {review ? (
          <>
            <RejectedScans rows={state.rejected} queue={queue} />
            <ReviewPanel data={data} money={money} rev={rev} onChanged={changed}
              onRecount={canCount && canApprove ? (item) => setModal({ kind: 'recount', item }) : undefined} />
          </>
        ) : (
          <CountPanel key={find} data={data} queue={queue} state={state} editable={editable} rev={rev} find={find} />
        )}
      </main>

      {modal?.kind === 'submit' && (
        <ConfirmDialog title={tt("إرسال العدّ للمراجعة")} confirmLabel={tt("إرسال")} busyLabel={tt("جارٍ الإرسال…")}
          message={<>
            {left > 0 ? <p><b>{tt("لم يُعدّ بعد: {0} من {1} منتج.", fmtQty(left), fmtQty(progress.items))}</b></p> : <p>{tt("كل المنتجات معدودة.")}</p>}
            <p>{tt("بعد الإرسال يتوقف المسح، ولا يُفتح العدّ من جديد إلا من المدير.")}</p>
          </>}
          onConfirm={async () => {
            if (queue.snapshot().ops.length) throw new Error(tt("ما زال مسح لم يصل إلى الخادم، انتظر لحظة ثم أعد المحاولة."));
            const d = await stocktakesApi.submit(id, modal.key);
            setModal(null); setFind(''); setView('count');
            changed(d, tt("أُرسل الجرد {0}.", data.number));
          }}
          onCancel={() => setModal(null)} />
      )}
      {modal?.kind === 'reopen' && (
        <ConfirmDialog title={tt("إعادة فتح العدّ")} confirmLabel={tt("إعادة فتح العدّ")}
          message={tt("يعود الجرد إلى «قيد العدّ» ويبقى كل ما عُدّ، ثم يلزم إرساله من جديد قبل الاعتماد.")}
          onConfirm={async () => { const d = await stocktakesApi.reopen(id); setModal(null); setFind(''); setView('count'); changed(d, ''); }}
          onCancel={() => setModal(null)} />
      )}
      {modal?.kind === 'recount' && (
        <ConfirmDialog title={tt("إعادة عدّ «{0}»", localName(modal.item.product))} confirmLabel={tt("إعادة العدّ")}
          message={<>
            <p>{tt("تُمسح كميته المعدودة ليُعدّ من جديد.")}</p>
            {!counting && <p>{tt("يُعاد فتح الجرد، ثم يلزم إرساله من جديد قبل الاعتماد.")}</p>}
          </>}
          onConfirm={() => recount(modal.item)} onCancel={() => setModal(null)} />
      )}
      {modal?.kind === 'cancel' && (
        <RepairAskDialog title={tt("إلغاء الجرد {0}", data.number)} submit={tt("إلغاء الجرد")} danger note={tt("يُلغى العدّ كاملاً ولا يتغيّر المخزون. لا يمكن التراجع عن الإلغاء.")}
          fields={[{ key: 'reason', label: tt("سبب إلغاء الجرد"), type: 'textarea', required: true }]} onClose={() => setModal(null)}
          onSubmit={async (v) => { const d = await stocktakesApi.cancel(id, v.reason); setModal(null); changed(d, ''); }} />
      )}
    </div>
  );
}
