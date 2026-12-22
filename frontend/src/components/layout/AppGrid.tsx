import { Link } from 'react-router-dom';
import { grouped } from '../../lib/appModules';
import { myApps } from '../../lib/myApps';
import { AppIcon } from '../ui/AppIcon';

/** Every section the user may open, in the four groups of the shop's work. */
export function AppGrid({ onOpen }: { onOpen?: () => void }) {
  return (
    <div className="appgrid">
      {grouped(myApps()).map((g) => (
        <section key={g.key} className={`appgrid__group appgrid__group--${g.key}`} aria-labelledby={`grp-${g.key}`}>
          <h2 id={`grp-${g.key}`} className="appgrid__title">{g.label}</h2>
          <nav className="appgrid__row" aria-labelledby={`grp-${g.key}`}>
            {g.apps.map((a) => (
              <Link key={a.to} to={a.to} className="tile" onClick={onOpen}>
                <AppIcon id={a.icon} size={92} className="tile__icon" />
                <span className="tile__label">{a.label}</span>
              </Link>
            ))}
          </nav>
        </section>
      ))}
    </div>
  );
}
