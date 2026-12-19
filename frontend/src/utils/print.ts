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

/**
 * Invoice as a PDF file to keep or send.
 * In the app: the iOS share sheet with a real PDF (Save to Files, WhatsApp, Mail…); an older app opens its print sheet (Share → PDF).
 * In the browser: the print dialog, named after the invoice, where "Save as PDF" downloads it.
 */
export function savePdf(html: string, name: string, format: 'a4' | '80mm'): 'app' | 'dialog' {
  // the file name is the document title
  const named = /<title>[\s\S]*?<\/title>/i.test(html) ? html.replace(/<title>[\s\S]*?<\/title>/i, `<title>${escapeHtml(name)}</title>`) : html;
  const app = nativeBridge();
  if (app && (window as unknown as { XposApp?: { share?: boolean } }).XposApp?.share) {
    // a roll is one continuous page: drop the on-screen margin / outline around it
    const doc = format === '80mm' ? named.replace('</head>', '<style>@media screen{body{margin:0!important;outline:0!important}}</style></head>') : named;
    app.postMessage(JSON.stringify({ type: 'share', html: doc, title: name, format }));
    return 'app';
  }
  const before = document.title;
  document.title = name;
  printHtml(named);
  setTimeout(() => { document.title = before; }, 2000);
  return app ? 'app' : 'dialog';
}

/** Opens an outside link (wa.me, tel:…): the app hands it to WhatsApp / the phone, the browser opens a new tab. */
export function openExternal(url: string): void {
  if (nativeBridge()) window.location.href = url;
  else window.open(url, '_blank', 'noopener');
}

function escapeHtml(s: string): string {
  return s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c] as string);
}

/** Local calendar date as YYYY-MM-DD (not UTC). */
export function isoDate(d: Date): string {
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
}
