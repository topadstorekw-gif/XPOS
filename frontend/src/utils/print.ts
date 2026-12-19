interface NativeBridge { postMessage(message: string): void }

/** Inside the XPOS iPhone / Android app (WKWebView has no window.print): the app shows a PDF preview + AirPrint / share. */
export function nativeBridge(): NativeBridge | null {
  const b = (window as unknown as { XposNative?: NativeBridge }).XposNative;
  return b && typeof b.postMessage === 'function' ? b : null;
}

/** Prints server-rendered HTML through a hidden iframe (no pop-up blockers), or through the app when inside it. */
export function printHtml(html: string): void {
  const app = nativeBridge();
  if (app) {
    const title = new DOMParser().parseFromString(html, 'text/html').title.trim() || document.title;
    const roll = /@page\s*\{[^}]*size:\s*(80|58)mm/i.exec(html)?.[1];
    app.postMessage(JSON.stringify({ type: 'print', html, title, format: roll ? `${roll}mm` : 'a4' }));
    return;
  }
  const frame = document.createElement('iframe');
  frame.setAttribute('aria-hidden', 'true');
  frame.style.cssText = 'position:fixed;inset-inline-end:0;bottom:0;width:0;height:0;border:0;';
  frame.onload = () => {
    frame.contentWindow?.focus();
    frame.contentWindow?.print();
    setTimeout(() => frame.remove(), 60_000);
  };
  frame.srcdoc = html;
  document.body.appendChild(frame);
}

/** Local calendar date as YYYY-MM-DD (not UTC). */
export function isoDate(d: Date): string {
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
}
