import { useEffect, useState } from 'react';
import { setupApi } from '../api/setup';
import { CURRENCIES } from '../data/currencies';

export interface Money {
  currency: string;
  decimals: number;
  format: (n: number) => string;
  /** the amount without the currency (it is written beside it) */
  amount: (n: number) => string;
}

let cache: Promise<Money> | null = null;

function build(currency: string, decimals: number): Money {
  const nf = new Intl.NumberFormat('en-US', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
  // LRI … PDI isolates the amount so it never reorders inside Arabic text
  return { currency, decimals, format: (n) => `\u2066${nf.format(n)} ${currency}\u2069`, amount: (n) => nf.format(n) };
}

const fallback = build('KWD', 3);

/** Company currency (from GET /setup/status), loaded once per page load. */
export function useMoney(): Money {
  const [money, setMoney] = useState<Money>(fallback);
  useEffect(() => {
    cache ??= setupApi.status().then((s) => {
      const code = s.defaults.currency;
      const decimals = s.currencies.find((c) => c.code === code)?.decimals ?? CURRENCIES.find((c) => c.code === code)?.decimals ?? 3;
      return build(code, decimals);
    }).catch(() => { cache = null; return fallback; });
    let alive = true;
    cache.then((m) => alive && setMoney(m));
    return () => { alive = false; };
  }, []);
  return money;
}

export function round(n: number, decimals: number): number {
  const f = 10 ** decimals;
  return Math.round((n + Number.EPSILON) * f) / f;
}
