/**
 * Keeps every open page on the latest release.
 *
 * /version.json (written by the build, never cached) names the current build. When it differs from
 * the build this page runs:
 *   - screens with nothing typed yet (store page, login, apps) clear old caches and reload at once;
 *   - other screens (a cart, a form) show a bar: "نسخة جديدة — تحديث" and reload only when tapped.
 * Old caches = any Service Worker left by an earlier setup + the Cache Storage it filled.
 */
declare const __XPOS_BUILD__: string;

export const BUILD_ID: string = typeof __XPOS_BUILD__ === 'string' ? __XPOS_BUILD__ : 'dev';

const RELOADED = 'xpos.reloaded_for';
const SAFE = ['/', '/login', '/apps'];
const EVERY_MS = 5 * 60 * 1000;
let last = 0;

export async function clearClientCaches(): Promise<void> {
  try {
    if ('serviceWorker' in navigator) {
      for (const r of await navigator.serviceWorker.getRegistrations()) await r.unregister();
    }
    if ('caches' in window) {
      for (const k of await caches.keys()) await caches.delete(k);
    }
  } catch { /* private mode / unsupported: nothing cached there */ }
}

/** Latest build on the server, or null (offline, dev server). */
export async function serverBuild(): Promise<string | null> {
  try {
    const r = await fetch(`/version.json?t=${Date.now()}`, { cache: 'no-store' });
    if (!r.ok) return null;
    const v = (await r.json()) as { build?: string };
    return v.build ?? null;
  } catch {
    return null;
  }
}

export async function reloadFresh(build: string): Promise<void> {
  sessionStorage.setItem(RELOADED, build);
  await clearClientCaches();
  location.reload();
}

async function check(force = false): Promise<void> {
  if (import.meta.env.DEV || BUILD_ID === 'dev') return;
  if (!force && Date.now() - last < EVERY_MS) return;
  last = Date.now();
  const build = await serverBuild();
  if (!build || build === BUILD_ID) return;
  if (SAFE.includes(location.pathname) && sessionStorage.getItem(RELOADED) !== build) {
    await reloadFresh(build); // once per build: never a reload loop if a cache in between still serves old files
    return;
  }
  window.dispatchEvent(new CustomEvent('xpos:new-build', { detail: build }));
}

export function watchForNewBuild(): void {
  void check(true);
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') void check(); });
  window.addEventListener('focus', () => void check());
}
