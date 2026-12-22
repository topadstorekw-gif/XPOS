interface NativeBridge { postMessage(message: string): void }

/** Inside the mobile app: the look and the language are the app's too, so a change on a page is handed to it. */
export function tellApp(type: 'theme' | 'lang', value: string): void {
  try { (window as unknown as { XposNative?: NativeBridge }).XposNative?.postMessage(JSON.stringify({ type, value })); } catch { /* an app without this message */ }
}
