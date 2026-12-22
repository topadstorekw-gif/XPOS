import { useCallback, useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { notificationsApi } from '../../api/ops';
import type { NotificationFeed } from '../../types/ops';
import { tt } from '../../i18n';
import { Icon } from '../ui/Icon';

const SEEN = 'xpos.notifications.seen';
const TYPE: Record<string, string> = {
  low_stock: tt("نواقص"), supplier_due: tt("فواتير مستحقة"), transfers: tt("نقل معلق"), app_orders: tt("طلبات التطبيق"), shifts: tt("ورديات"),
  cost_change: tt("تغيّر التكلفة"), fraud_cart_removals: tt("إزالة من السلة"), fraud_voids: tt("إلغاء متتالي"), manager_override: tt("موافقة مدير"), no_sale_drawer: tt("فتح الدرج"),
};
const seen = (): string[] => { try { return JSON.parse(localStorage.getItem(SEEN) ?? '[]') as string[]; } catch { return []; } };

/** Bell in the top bar: live feed filtered by permission and branch on the server. */
export function NotificationBell() {
  const navigate = useNavigate();
  const [feed, setFeed] = useState<NotificationFeed | null>(null);
  const [open, setOpen] = useState(false);
  const [read, setRead] = useState<string[]>(seen);
  const box = useRef<HTMLDivElement>(null);

  const load = useCallback(() => notificationsApi.feed().then(setFeed).catch(() => {}), []);
  useEffect(() => {
    load();
    const t = setInterval(load, 60000);
    const onFocus = () => load();
    window.addEventListener('focus', onFocus);
    return () => { clearInterval(t); window.removeEventListener('focus', onFocus); };
  }, [load]);
  useEffect(() => {
    if (!open) return;
    const onDown = (e: MouseEvent) => { if (!box.current?.contains(e.target as Node)) setOpen(false); };
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && setOpen(false);
    document.addEventListener('mousedown', onDown);
    window.addEventListener('keydown', onKey);
    return () => { document.removeEventListener('mousedown', onDown); window.removeEventListener('keydown', onKey); };
  }, [open]);

  const unread = feed?.items.filter((i) => !read.includes(i.key)).length ?? 0;
  function markAll() {
    const keys = feed?.items.map((i) => i.key) ?? [];
    localStorage.setItem(SEEN, JSON.stringify(keys));
    setRead(keys);
  }

  return (
    <div className="bell" ref={box}>
      <button type="button" className="appbar__btn bell__btn" aria-label={tt("الإشعارات{0}", unread ? tt(" ({0} جديد)", unread) : '')} aria-expanded={open} onClick={() => { setOpen(!open); if (!open) load(); }}>
        <Icon name="bell" size={22} />
        {unread > 0 && <span className="bell__count">{unread > 99 ? '99+' : unread}</span>}
      </button>
      {open && (
        <div className="bell__panel" role="dialog" aria-label={tt("الإشعارات")}>
          <div className="bell__head">
            <b>{tt("الإشعارات")}</b>
            {unread > 0 && <button type="button" className="bell__link" onClick={markAll}>{tt("تعليم الكل كمقروء")}</button>}
          </div>
          {feed && (
            <div className="bell__chips">
              {Object.entries(feed.counts).filter(([, n]) => n > 0).map(([k, n]) => <span key={k} className="chip">{TYPE[k]} <b>{n}</b></span>)}
            </div>
          )}
          {!feed?.items.length ? <p className="bell__empty">{tt("لا توجد تنبيهات — كل شيء تمام ✓")}</p> : (
            <ul className="bell__list">
              {feed.items.map((i) => (
                <li key={i.key}>
                  <button type="button" className={`bell__item bell__item--${i.severity}${read.includes(i.key) ? '' : ' bell__item--new'}`}
                    onClick={() => { setOpen(false); navigate(i.link); }}>
                    <b>{i.title}</b><span>{i.body}</span>
                  </button>
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
    </div>
  );
}
