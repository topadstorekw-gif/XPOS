/**
 * XPOS languages: Arabic (default, RTL) and English (LTR).
 *
 * Keys are the Arabic texts themselves: tt('حفظ') → "Save" in English, the Arabic text in Arabic,
 * and the Arabic text again when an English entry is missing (never an empty label).
 * {0}, {1}… are filled from the extra arguments: tt('تم حذف {0}', name).
 *
 * The language comes from ?lang= (shared links), then localStorage, then the cookie (read by the
 * server for invoices / share pages). Changing it reloads the page so every screen, constant and
 * date format switches at once. scripts/i18n.mjs lists every key (ar.json) and fails on a key
 * missing from en.json.
 */
import { tellApp } from '../lib/native';
import en from './en.json';

export type Lang = 'ar' | 'en';

const STORE = 'xpos.lang';
const COOKIE = 'xpos_lang';

function persist(l: Lang): void {
  try { localStorage.setItem(STORE, l); } catch { /* private mode */ }
  document.cookie = `${COOKIE}=${l}; path=/; max-age=31536000; SameSite=Lax`;
}

function detect(): Lang {
  if (typeof window === 'undefined') return 'ar';
  const fromUrl = new URLSearchParams(window.location.search).get('lang');
  if (fromUrl === 'en' || fromUrl === 'ar') { persist(fromUrl); return fromUrl; }
  let saved: string | null = null;
  try { saved = localStorage.getItem(STORE); } catch { /* private mode */ }
  if (saved === 'en' || saved === 'ar') return saved;
  const cookie = document.cookie.match(new RegExp(`(?:^|; )${COOKIE}=(en|ar)`))?.[1];
  return cookie === 'en' ? 'en' : 'ar';
}

export const lang: Lang = detect();
export const isEn = lang === 'en';
export const dir: 'rtl' | 'ltr' = isEn ? 'ltr' : 'rtl';
/** BCP-47 tag for Intl / toLocaleString (Latin digits in both languages). */
export const locale = isEn ? 'en-GB' : 'ar-u-nu-latn';
/** "from → to" arrow that points the reading way. */
export const arrow = isEn ? '→' : '←';
/** Separator for joined lists ("a، b" / "a, b"). */
export const listSep = isEn ? ', ' : '، ';

const dict: Record<string, string> = isEn ? (en as Record<string, string>) : {};

/** Translate an Arabic UI text (the key) into the current language. */
export function tt(key: string, ...args: (string | number | null | undefined)[]): string {
  const s = dict[key] || key;
  return args.length ? s.replace(/\{(\d+)\}/g, (_, i: string) => String(args[Number(i)] ?? '')) : s;
}

/** Switch language: saved in localStorage + cookie + the URL, then a reload so everything follows. */
export function setLang(l: Lang): void {
  persist(l);
  tellApp('lang', l);
  const u = new URL(window.location.href);
  if (l === 'ar') u.searchParams.delete('lang'); else u.searchParams.set('lang', l);
  window.location.replace(u.toString());
}

/** <html lang dir> at start-up. */
export function applyDocumentLang(): void {
  document.documentElement.lang = lang;
  document.documentElement.dir = dir;
  document.documentElement.classList.toggle('lang-en', isEn);
}

/** A product / category name in the current language (English field when set, else Arabic). */
export function localName(o: { name: string; name_en?: string | null } | null | undefined): string {
  if (!o) return '';
  return isEn && o.name_en ? o.name_en : o.name;
}
