/** Internal EAN-13 (prefix 20 = in-store use) with a valid check digit. */
export function generateEan13(): string {
  let d = '20';
  for (let i = 0; i < 10; i++) d += Math.floor(Math.random() * 10);
  const sum = [...d].reduce((s, c, i) => s + Number(c) * (i % 2 ? 3 : 1), 0);
  return d + ((10 - (sum % 10)) % 10);
}

/** Split a pasted / scanned list of IMEIs or serials (newline, comma, space, ;). */
export function parseCodes(text: string): string[] {
  return text.split(/[\s,;،]+/).map((s) => s.trim().toUpperCase()).filter(Boolean);
}

export function duplicates(list: string[]): string[] {
  const seen = new Set<string>();
  const dup = new Set<string>();
  list.forEach((x) => (seen.has(x) ? dup.add(x) : seen.add(x)));
  return [...dup];
}
