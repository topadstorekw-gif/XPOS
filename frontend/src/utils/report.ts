import { dir, lang, tt } from '../i18n';
/** Minimal A4 report document (RTL / LTR by language, system-ui, solid borders) for printHtml(). */
export function a4Report(title: string, subtitle: string, body: string): string {
  const esc = (s: string) => s.replace(/[&<>]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' }[c]!));
  return `<!doctype html><html dir="${dir}" lang="${lang}"><head><meta charset="utf-8"><title>${esc(title)}</title><style>
  @page{size:A4;margin:14mm}
  body{font-family:system-ui,-apple-system,"Segoe UI",Tahoma,sans-serif;color:#0f1111;font-size:12px;margin:0}
  h1{font-size:20px;margin:0 0 2px}h2{font-size:14px;margin:16px 0 6px;border-bottom:2px solid #0f1111;padding-bottom:3px}
  .sub{color:#565959;margin-bottom:12px}
  .cards{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin:8px 0}
  .card{border:1px solid #0f1111;padding:8px}.card span{display:block;color:#565959;font-size:11px}.card b{font-size:16px}
  table{width:100%;border-collapse:collapse;margin-top:4px}th,td{border:1px solid #888c8c;padding:4px 6px;text-align:start}
  th{background:#eaeded}td.n,th.n{text-align:end;direction:ltr;white-space:nowrap}
  tfoot td{font-weight:800;background:#f7fafa}
  .foot{margin-top:16px;color:#565959;font-size:10px}
  </style></head><body><h1>${esc(title)}</h1><div class="sub">${esc(subtitle)}</div>${body}
  <div class="foot">XPOS · ${tt('طُبع في {0}', new Date().toLocaleString('en-GB'))}</div></body></html>`;
}

export const escHtml = (s: string | null | undefined) => String(s ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]!));
