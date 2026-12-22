import { useState, type ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { Icon } from '../ui/Icon';
import { Logo } from '../ui/Logo';
import { GlobalSearch } from './GlobalSearch';
import { NotificationBell } from './NotificationBell';
import { TabBar } from './TabBar';
import { UserMenu } from './UserMenu';
import { tt } from '../../i18n';

/** Arrow back to the parent screen (points the reading way in both languages). */
export function BackLink({ to, label }: { to: string; label: string }) {
  return <Link to={to} className="appbar__btn appbar__back" aria-label={label}><Icon name="right" size={22} flip /></Link>;
}

interface Props {
  title?: string;
  back?: ReactNode;
  /** home: the search shows as a field in the bar */
  home?: boolean;
  /** phone tab bar; off on screens with their own bar at the bottom */
  tabs?: boolean;
}

/** Deep-green top bar of the signed-in screens. */
export function AppHeader({ title, back, home, tabs = true }: Props) {
  const [search, setSearch] = useState(false);
  return (
    <>
      <header className={`appbar${home ? ' appbar--home' : ''}`}>
        <div className="appbar__start">
          {back}
          <Link to="/apps" className={`appbar__brand${title ? ' appbar__brand--small' : ''}`} aria-label={tt("XPOS — الرئيسية")}><Logo /></Link>
          {title && <span className="appbar__title">{title}</span>}
        </div>
        {home && (
          <button type="button" className="appbar__find" onClick={() => setSearch(true)}>
            <Icon name="search" />{tt("ابحث عن فاتورة أو منتج أو IMEI أو عميل")}
          </button>
        )}
        <div className="appbar__end">
          <button type="button" className={`appbar__btn${home ? ' appbar__btn--narrow' : ' appbar__btn--sub'}`} aria-label={tt("بحث في النظام")} onClick={() => setSearch(true)}><Icon name="search" size={21} /></button>
          <NotificationBell />
          <UserMenu />
        </div>
      </header>
      {tabs && <TabBar />}
      {search && <GlobalSearch onClose={() => setSearch(false)} />}
    </>
  );
}
