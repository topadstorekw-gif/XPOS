import { useId } from 'react';
import { appIconBody, type AppIconId } from '../../lib/appIcons';

/** The drawn icon of a section (launcher, store page, attention list). */
export function AppIcon({ id, size = 64, className = '' }: { id: AppIconId; size?: number; className?: string }) {
  const uid = 'ai' + useId().replace(/[^a-zA-Z0-9]/g, '');
  return <svg className={`aicon ${className}`.trim()} width={size} height={size} viewBox="0 0 96 96" aria-hidden="true" dangerouslySetInnerHTML={{ __html: appIconBody(id, uid) }} />;
}
