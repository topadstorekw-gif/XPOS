import type { AppIconId } from '../../lib/appIcons';
import { AppIcon } from './AppIcon';

/** Fills a search screen before the first search: what it is for, instead of a blank page. */
export function PageHint({ icon, children }: { icon: AppIconId; children: string }) {
  return <div className="phint"><AppIcon id={icon} size={84} /><p>{children}</p></div>;
}
