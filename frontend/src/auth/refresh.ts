import { request } from '../api/client';
import type { AuthSession } from '../types/auth';
import { getSession, saveSession } from './session';

/** Fired after the saved profile changed (new permissions after an update, role or branch changed by the manager). */
export const SESSION_EVENT = 'xpos:session';

let last = 0;
let running: Promise<void> | null = null;

/**
 * Re-read the signed-in profile (GET /auth/me) and keep the same token.
 * Permissions are saved on the device at login, so without this a section added by an update
 * (e.g. قسم المستعمل, the folders picker) stays hidden until the user signs out and in again.
 * The iOS app does the same at startup (main.dart → Session.refreshed).
 */
export function refreshSession(minGapMs = 0): Promise<void> {
  const s = getSession();
  if (!s || running || Date.now() - last < minGapMs) return running ?? Promise.resolve();
  last = Date.now();
  running = request<Omit<AuthSession, 'token' | 'token_type'>>('/auth/me')
    .then((p) => {
      const cur = getSession();
      if (!cur || cur.token !== s.token) return; // signed out / another user meanwhile
      const next: AuthSession = { ...cur, ...p, token: cur.token, token_type: cur.token_type };
      if (JSON.stringify(next) === JSON.stringify(cur)) return;
      saveSession(next);
      window.dispatchEvent(new Event(SESSION_EVENT));
    })
    .catch(() => { /* offline / locked license: keep the saved profile */ })
    .finally(() => { running = null; });
  return running;
}

/** At start, and again when the tab comes back (at most every 5 minutes). */
export function watchSession(): void {
  void refreshSession();
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') void refreshSession(5 * 60_000);
  });
}
