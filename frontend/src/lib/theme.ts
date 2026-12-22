/**
 * Light / dark: "auto" follows the device. The choice comes from ?theme= (the mobile app passes its own), then localStorage.
 * index.html applies the same rule before the first paint, so a dark screen never flashes white.
 */
import { tellApp } from './native';

export type ThemeMode = 'auto' | 'light' | 'dark';

const STORE = 'xpos.theme';
const query = window.matchMedia('(prefers-color-scheme: dark)');
const valid = (v: string | null): v is ThemeMode => v === 'auto' || v === 'light' || v === 'dark';

export function themeMode(): ThemeMode {
  try { const v = localStorage.getItem(STORE); return valid(v) ? v : 'auto'; } catch { return 'auto'; }
}

export const isDark = (): boolean => document.documentElement.dataset.theme === 'dark';

function apply(): void {
  const mode = themeMode();
  const dark = mode === 'dark' || (mode === 'auto' && query.matches);
  document.documentElement.dataset.theme = dark ? 'dark' : 'light';
  document.documentElement.style.backgroundColor = ''; // set in index.html for the first paint only; from here the stylesheet decides
  document.querySelector('meta[name="theme-color"]')?.setAttribute('content', dark ? '#0a2f29' : '#0b3f37');
}

export function setTheme(mode: ThemeMode): void {
  try { localStorage.setItem(STORE, mode); } catch { /* private mode */ }
  const u = new URL(window.location.href);
  if (u.searchParams.has('theme')) { u.searchParams.delete('theme'); window.history.replaceState(window.history.state, '', u); } // or the next reload would bring the old look back
  apply();
  tellApp('theme', mode);
}

export function initTheme(): void {
  const url = new URLSearchParams(window.location.search).get('theme');
  if (valid(url)) { try { localStorage.setItem(STORE, url); } catch { /* private mode */ } }
  apply();
  query.addEventListener('change', apply);
  window.addEventListener('storage', (e) => { if (e.key === STORE) apply(); }); // changed in another tab
}
