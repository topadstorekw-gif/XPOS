import { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { customersApi } from '../../api/customers';
import { productsApi } from '../../api/products';
import { salesApi } from '../../api/sales';
import { useMoney } from '../../auth/company';
import { can } from '../../auth/RequireAuth';
import type { AppIconId } from '../../lib/appIcons';
import { AppIcon } from '../ui/AppIcon';
import { Dialog } from '../ui/Dialog';
import { Icon } from '../ui/Icon';
import { tt } from '../../i18n';

interface Hit { key: string; icon: AppIconId; title: string; meta: string; end?: string; to: string }

/** One search over products (name, barcode, IMEI), invoices and customers; each source needs its own permission. */
export function GlobalSearch({ onClose }: { onClose: () => void }) {
  const navigate = useNavigate();
  const money = useMoney();
  const [input, setInput] = useState('');
  const [hits, setHits] = useState<Hit[] | null>(null);
  const [busy, setBusy] = useState(false);
  const [failed, setFailed] = useState(false);
  const q = input.trim();

  useEffect(() => {
    if (q.length < 2) { setHits(null); setBusy(false); setFailed(false); return; }
    const ac = new AbortController();
    setBusy(true);
    const t = setTimeout(async () => {
      const sources: Promise<Hit[]>[] = [];
      if (can('products.view')) {
        sources.push(productsApi.list({ search: q, category_id: '', brand_id: '', stock: '', status: '', spare_part: '' }, 1, ac.signal).then((r) => r.data.slice(0, 6).map((p) => ({
          key: `p${p.id}`, icon: 'products' as const, title: p.name, meta: tt("المتوفر {0}", p.quantity), end: money.format(p.price), to: `/products?search=${encodeURIComponent(p.barcode ?? p.name)}`,
        }))));
      }
      if (can('sales.view')) {
        sources.push(salesApi.list({ search: q, user_id: '', source: '', from: '', to: '' }, 'all', 1, ac.signal).then((r) => r.data.slice(0, 6).map((s) => ({
          key: `s${s.id}`, icon: 'sales' as const, title: tt("فاتورة {0}", s.number), meta: `${s.customer?.name ?? tt("عميل نقدي")} · ${new Date(s.created_at).toLocaleDateString('en-GB')}`, end: money.format(s.total), to: `/sales?search=${encodeURIComponent(s.number)}`,
        }))));
      }
      if (can('customers.view')) {
        sources.push(customersApi.list(q, 'all', 1, ac.signal).then((r) => r.data.slice(0, 6).map((c) => ({
          key: `c${c.id}`, icon: 'customers' as const, title: c.name, meta: c.phone ?? '', to: `/customers/${c.id}`,
        }))));
      }
      const done = await Promise.allSettled(sources);
      if (ac.signal.aborted) return;
      setFailed(sources.length > 0 && done.every((d) => d.status === 'rejected'));
      setHits(done.flatMap((d) => (d.status === 'fulfilled' ? d.value : [])));
      setBusy(false);
    }, 280);
    return () => { clearTimeout(t); ac.abort(); };
  }, [q, money]);

  const go = (h: Hit) => { onClose(); navigate(h.to); };

  return (
    <Dialog title={tt("بحث في النظام")} onClose={onClose} wide>
      <div className="gsearch__field">
        <Icon name="search" />
        <input data-autofocus type="search" className="input" value={input} onChange={(e) => setInput(e.target.value)} autoComplete="off" enterKeyHint="search"
          placeholder={tt("فاتورة، منتج، IMEI أو عميل")} aria-label={tt("بحث في النظام")} onKeyDown={(e) => { if (e.key === 'Enter' && hits?.length === 1 && hits[0]) go(hits[0]); }} />
      </div>
      <div className="gsearch__out" aria-live="polite" aria-busy={busy}>
        {q.length < 2 ? <p className="gsearch__hint">{tt("اكتب رقم الفاتورة، اسم المنتج، الباركود، IMEI، أو اسم العميل ورقمه.")}</p>
          : failed ? <p className="gsearch__hint">{tt("تعذّر البحث. تحقق من الاتصال وحاول مرة أخرى.")}</p>
          : !hits ? <p className="gsearch__hint">{tt("جارٍ البحث…")}</p>
          : !hits.length ? <p className="gsearch__hint">{tt("لا توجد نتائج لـ {0}", q)}</p>
          : (
            <ul className="gsearch__list">
              {hits.map((h) => (
                <li key={h.key}>
                  <button type="button" className="gsearch__hit" onClick={() => go(h)}>
                    <AppIcon id={h.icon} size={40} />
                    <span className="gsearch__text"><b>{h.title}</b><small dir="auto">{h.meta}</small></span>
                    {h.end && <span className="gsearch__end">{h.end}</span>}
                  </button>
                </li>
              ))}
            </ul>
          )}
      </div>
    </Dialog>
  );
}
