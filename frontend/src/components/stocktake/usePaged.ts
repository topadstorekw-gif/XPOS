import { useEffect, useRef, useState } from 'react';
import type { ApiError } from '../../api/client';
import type { Page } from '../../types/sales';

/** A paged list that goes back to page 1 when `key` (filter + search) changes and reloads quietly when `rev` changes. */
export function usePaged<T>(key: string, rev: number, load: (page: number, signal: AbortSignal) => Promise<Page<T>>) {
  const [at, setAt] = useState({ key, page: 1 });
  const page = at.key === key ? at.page : 1;
  const view = `${key}#${page}`;
  const [tick, setTick] = useState(0);
  const [data, setData] = useState<(Page<T> & { view: string }) | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const fn = useRef(load);
  fn.current = load;

  useEffect(() => {
    const ac = new AbortController();
    setLoading(true);
    fn.current(page, ac.signal).then((d) => {
      if (ac.signal.aborted) return;
      setError(null);
      setLoading(false);
      if (!d.data.length && page > 1) return setAt({ key, page: Math.max(1, Math.min(page - 1, d.meta.last_page)) }); // the last rows of this page are gone
      setData({ ...d, view });
    }).catch((e) => {
      if (ac.signal.aborted) return;
      setError((e as ApiError).message);
      setLoading(false);
    });
    return () => ac.abort();
  }, [key, page, rev, tick, view]);

  return {
    data, error, loading, page,
    /** the rows on screen belong to another filter or page: dimmed until the new ones arrive */
    stale: !!data && data.view !== view,
    setPage: (p: number) => setAt({ key, page: p }),
    reload: () => setTick((n) => n + 1),
  };
}
export type Paged<T> = ReturnType<typeof usePaged<T>>;
