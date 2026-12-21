import { useEffect, useRef, useState } from 'react';
import { stocktakesApi } from '../../api/stocktakes';
import { tt } from '../../i18n';
import type { Stocktake, StocktakeItem } from '../../types/stocktake';
import { CountRow } from './CountRow';
import { DeviceList } from './DeviceList';
import { ListState } from './ListState';
import { RejectedScans } from './RejectedScans';
import { ScanBar, type ScanBarHandle } from './ScanBar';
import type { QueueState, ScanQueue } from './scanQueue';
import { usePaged } from './usePaged';

type Filter = 'all' | 'counted' | 'uncounted' | 'unexpected';

/** The count itself: scan field, answer to the last scan, and the products with their counted quantity. `editable` false = the list only. */
export function CountPanel({ data, queue, state, editable, rev, find }: {
  data: Stocktake; queue: ScanQueue; state: QueueState; editable: boolean; rev: number;
  /** opened on one product (recount from the review) */
  find?: string;
}) {
  const bar = useRef<ScanBarHandle>(null);
  const [filter, setFilter] = useState<Filter>('all');
  const [input, setInput] = useState(find ?? '');
  const [search, setSearch] = useState(find ?? '');
  useEffect(() => {
    const t = setTimeout(() => setSearch(input.trim()), 300);
    return () => clearTimeout(t);
  }, [input]);

  const progress = state.progress ?? data.progress;
  const items = filter === 'unexpected' ? 'all' : filter;
  // «not counted» is never reloaded under the clerk's finger: its rows would jump
  const list = usePaged<StocktakeItem>(`${items}|${search}`, items === 'uncounted' ? 0 : rev, async (page, signal) => {
    const since = Date.now();
    const d = await stocktakesApi.items(data.id, { filter: items, search }, page, signal);
    queue.learn(d.data, since);
    return d;
  });
  const focus = () => bar.current?.focus();
  const scan = (code: string) => bar.current?.submit(code);

  // «not counted» shrinks while the clerk works on it: the next rows have moved to this page, so «next» reads it again
  const nextUncounted = () => {
    const done = list.data?.data.some((r) => { const i = state.items[r.id] ?? r; return i.scanned_devices > 0 || queue.shown(i) !== null; });
    if (!done) return false;
    list.reload();
    return true;
  };

  const tabs: [Filter, string][] = [['all', tt("الكل")], ['counted', tt("معدود")], ['uncounted', tt("غير معدود")]];
  if (progress.unexpected > 0 || filter === 'unexpected') tabs.push(['unexpected', tt("أجهزة غير متوقعة")]);
  const count: Record<Filter, number> = { all: progress.items, counted: progress.counted_items, uncounted: progress.items - progress.counted_items, unexpected: progress.unexpected };

  return (
    <>
      {editable && <ScanBar ref={bar} queue={queue} state={state} />}

      <RejectedScans rows={state.rejected} queue={queue} />

      <div className="stk__tools">
        <input className="input" type="search" value={input} onChange={(e) => setInput(e.target.value)} autoComplete="off" enterKeyHint="search"
          placeholder={tt("ابحث باسم المنتج أو الباركود")} aria-label={tt("بحث في منتجات الجرد")}
          onKeyDown={(e) => {
            if (e.key !== 'Enter') return;
            e.preventDefault();
            const v = e.currentTarget.value;
            if (editable && !e.nativeEvent.isTrusted) { setInput(''); scan(v); focus(); } // the app's camera scanner counts, wherever the cursor was
            else setSearch(v.trim());
          }} />
        <div className="chips" role="tablist" aria-label={tt("الحالة")}>
          {tabs.map(([k, l]) => (
            <button key={k} type="button" role="tab" aria-selected={filter === k} className={`chip${filter === k ? ' is-on' : ''}`} onClick={() => setFilter(k)}><bdi>{l} ({count[k]})</bdi></button>
          ))}
        </div>
      </div>

      {filter === 'unexpected' ? (
        <DeviceList id={data.id} filter="unexpected" search={search} rev={state.devRev + rev} empty={tt("لا توجد أجهزة غير متوقعة.")}
          onRemove={editable ? (d) => queue.remove(d) : undefined} />
      ) : (
        <ListState list={list} next={filter === 'uncounted' ? nextUncounted : undefined}
          empty={search ? tt("لا توجد منتجات مطابقة.") : filter === 'uncounted' ? tt("كل المنتجات معدودة.") : filter === 'counted' ? tt("لم يُعدّ أي منتج بعد.") : tt("لا توجد منتجات في هذا الجرد.")}>
          {(rows) => (
            <ul className="stk__rows">
              {rows.map((r) => (
                <CountRow key={r.id} stocktakeId={data.id} item={state.items[r.id] ?? r} queue={queue} devRev={state.devRev} editable={editable} onCode={scan} onDone={focus} />
              ))}
            </ul>
          )}
        </ListState>
      )}
    </>
  );
}
