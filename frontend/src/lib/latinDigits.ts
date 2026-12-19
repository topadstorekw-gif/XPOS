/**
 * iPhone/Android keyboards in Arabic type ٠-٩ (or ۰-۹) and "٫" as the decimal mark.
 * Number('١٠') is NaN, so every numeric field (inputMode decimal/numeric) is rewritten to 0-9 and "." as the user types.
 */
const MAP: Record<string, string> = { '٫': '.', '٬': '', '،': '.', ',': '.' };
for (let i = 0; i < 10; i++) {
  MAP[String.fromCharCode(0x660 + i)] = String(i);
  MAP[String.fromCharCode(0x6f0 + i)] = String(i);
}

export function toLatinDigits(v: string): string {
  return v.replace(/[\u0660-\u0669\u06f0-\u06f9٫٬،,]/g, (c) => MAP[c] ?? c);
}

const setValue = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!;

export function installLatinDigits(): void {
  window.addEventListener('input', (e) => {
    const el = e.target;
    if (!(el instanceof HTMLInputElement)) return;
    const mode = el.inputMode || el.getAttribute('inputmode');
    if (mode !== 'decimal' && mode !== 'numeric') return;
    const fixed = toLatinDigits(el.value);
    if (fixed === el.value) return;
    const pos = el.selectionStart;
    setValue.call(el, fixed); // native setter: React still sees the change and fires onChange with the fixed value
    if (pos != null) el.setSelectionRange(pos, pos);
  }, true);
}
