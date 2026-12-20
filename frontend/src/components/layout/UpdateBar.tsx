import { useEffect, useState } from 'react';
import { reloadFresh } from '../../lib/freshness';
import { tt } from '../../i18n';

/** "نسخة جديدة" bar: shown when a release went live while this screen was open (never reloads on its own). */
export function UpdateBar() {
  const [build, setBuild] = useState<string | null>(null);

  useEffect(() => {
    const on = (e: Event) => setBuild((e as CustomEvent<string>).detail);
    window.addEventListener('xpos:new-build', on);
    return () => window.removeEventListener('xpos:new-build', on);
  }, []);

  if (!build) return null;
  return (
    <div className="updatebar" role="status">
      <span>{tt("نسخة جديدة من النظام جاهزة.")}</span>
      <button type="button" className="btn btn--primary btn--sm" onClick={() => void reloadFresh(build)}>{tt("تحديث الآن")}</button>
      <button type="button" className="linkbtn" onClick={() => setBuild(null)}>{tt("لاحقاً")}</button>
    </div>
  );
}
