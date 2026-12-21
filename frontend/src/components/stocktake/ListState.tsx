import type { ReactNode } from 'react';
import { tt } from '../../i18n';
import { Alert } from '../ui/Alert';
import type { Paged } from './usePaged';

/** Loading / error with retry / empty / rows + pager: the same four states for every list of the stocktake. */
export function ListState<T>({ list, empty, children, next }: { list: Paged<T>; empty: string; children: (rows: T[]) => ReactNode; next?: () => boolean }) {
  const { data, error, loading, page, stale } = list;
  return (
    <>
      {error && (
        <div className="stk__error">
          <Alert tone="error">{error}</Alert>
          <button type="button" className="btn btn--secondary btn--sm" disabled={loading} onClick={list.reload}>{tt("إعادة المحاولة")}</button>
        </div>
      )}
      {!data ? !error && <p className="muted" aria-busy="true">{tt("جارٍ التحميل…")}</p> : (
        <div className={stale && !error ? 'stk__stale' : undefined} aria-busy={stale || undefined}>
          {data.data.length ? children(data.data) : <p className="slist__empty">{empty}</p>}
        </div>
      )}
      {data && data.meta.last_page > 1 && (
        <nav className="spager" aria-label={tt("الصفحات")}>
          <button type="button" className="btn btn--secondary btn--sm" disabled={page <= 1 || loading} onClick={() => list.setPage(page - 1)}>{tt("السابق")}</button>
          <span>{tt("صفحة {0} من {1}", data.meta.current_page, data.meta.last_page)} · {data.meta.total}</span>
          <button type="button" className="btn btn--secondary btn--sm" disabled={(page >= data.meta.last_page && !next) || loading}
            onClick={() => { if (!next?.()) list.setPage(Math.min(page + 1, data.meta.last_page)); }}>{tt("التالي")}</button>
        </nav>
      )}
    </>
  );
}
