import { useLayoutEffect, useRef, useState } from 'react';

/**
 * Column count that fits the width and leaves the fewest empty slots in the last row
 * (ties go to more columns). Same rule as the Flutter app's balancedColumns().
 */
export function balancedColumns(width: number, count: number, minTile: number, maxTile: number, gap: number): number {
  if (count <= 0 || width <= 0) return 1;
  const maxCols = Math.max(1, Math.min(count, Math.floor((width + gap) / (minTile + gap))));
  const minCols = Math.min(maxCols, Math.max(1, Math.ceil((width + gap) / (maxTile + gap))));
  let best = maxCols;
  let bestEmpty = Infinity;
  for (let c = maxCols; c >= minCols; c--) {
    const rem = count % c;
    const empty = rem === 0 ? 0 : c - rem;
    if (empty < bestEmpty) {
      best = c;
      bestEmpty = empty;
    }
  }
  return best;
}

/** Watches the container width and returns the balanced column count. */
export function useBalancedColumns<T extends HTMLElement>(count: number, minTile = 100, maxTile = 176, gap = 16) {
  const ref = useRef<T>(null);
  const [cols, setCols] = useState(3);
  useLayoutEffect(() => {
    const el = ref.current;
    if (!el) return;
    const update = () => setCols(balancedColumns(el.clientWidth, count, minTile, maxTile, gap));
    update();
    const ro = new ResizeObserver(update);
    ro.observe(el);
    return () => ro.disconnect();
  }, [count, minTile, maxTile, gap]);
  return { ref, cols };
}
