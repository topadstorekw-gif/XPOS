import { lang, setLang, type Lang } from '../../i18n';

/** AR | EN switcher (header, store page header + footer, login, settings). Saved in localStorage, cookie and the URL. */
export function LangSwitch({ tone = 'dark', className = '' }: { tone?: 'dark' | 'light'; className?: string }) {
  const opt = (l: Lang, label: string, full: string) => (
    <button type="button" lang={l} aria-pressed={lang === l} aria-label={full} title={full} className="langsw__btn"
      onClick={() => lang !== l && setLang(l)}>{label}</button>
  );
  return (
    <span className={`langsw langsw--${tone} ${className}`.trim()} role="group" aria-label="Language / اللغة">
      {opt('ar', 'AR', 'العربية')}
      {opt('en', 'EN', 'English')}
    </span>
  );
}
