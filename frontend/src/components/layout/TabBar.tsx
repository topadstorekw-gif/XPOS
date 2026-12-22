import { useState } from 'react';
import { Link, useLocation } from 'react-router-dom';
import { can } from '../../auth/RequireAuth';
import { Dialog } from '../ui/Dialog';
import { Icon, type IconName } from '../ui/Icon';
import { AppGrid } from './AppGrid';
import { tt } from '../../i18n';

/** Phone navigation: home, products, sell, sales and every other section. Hidden inside the mobile app, which has its own. */
export function TabBar() {
  const { pathname } = useLocation();
  const [more, setMore] = useState(false);
  const tab = (to: string, icon: IconName, label: string) => (
    <Link to={to} className="tabbar__item" aria-current={pathname === to ? 'page' : undefined}><Icon name={icon} size={24} />{label}</Link>
  );
  return (
    <>
      <nav className="tabbar" aria-label={tt("التنقل السريع")}>
        {tab('/apps', 'home', tt("الرئيسية"))}
        {can('products.view') && tab('/products', 'box', tt("المنتجات"))}
        {can('sales.create') && <Link to="/pos" className="tabbar__item tabbar__item--sell"><span className="tabbar__sell"><Icon name="scan" size={28} stroke={2.2} /></span>{tt("بيع")}</Link>}
        {can('sales.view') && tab('/sales', 'receipt', tt("المبيعات"))}
        <button type="button" className="tabbar__item" aria-expanded={more} onClick={() => setMore(true)}><Icon name="grid" size={24} />{tt("المزيد")}</button>
      </nav>
      {more && <Dialog title={tt("كل الأقسام")} onClose={() => setMore(false)} wide><AppGrid onOpen={() => setMore(false)} /></Dialog>}
    </>
  );
}
