#!/usr/bin/env node
/**
 * i18n catalogue + missing-keys check (runs before every build).
 *   - collects every tt("…") key in src/ → src/i18n/ar.json (the Arabic catalogue, key = text)
 *   - fails if a key has no English text in src/i18n/en.json, or its {0} {1}… placeholders differ
 *   --stub : also writes src/i18n/missing.json (missing keys with empty values) to translate
 */
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const ts = createRequire(import.meta.url)('typescript');
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const SRC = path.join(ROOT, 'src');
const DIR = path.join(SRC, 'i18n');

const walk = (d) => fs.readdirSync(d, { withFileTypes: true }).flatMap((e) => {
  const p = path.join(d, e.name);
  return e.isDirectory() ? walk(p) : /\.tsx?$/.test(e.name) && !e.name.endsWith('.d.ts') ? [p] : [];
});

const keys = new Map();
for (const file of walk(SRC)) {
  const src = fs.readFileSync(file, 'utf8');
  if (!src.includes('tt(')) continue;
  const sf = ts.createSourceFile(file, src, ts.ScriptTarget.Latest, true, file.endsWith('.tsx') ? ts.ScriptKind.TSX : ts.ScriptKind.TS);
  (function visit(n) {
    if (ts.isCallExpression(n) && ts.isIdentifier(n.expression) && n.expression.text === 'tt' && n.arguments[0]
      && (ts.isStringLiteral(n.arguments[0]) || ts.isNoSubstitutionTemplateLiteral(n.arguments[0]))) {
      const k = n.arguments[0].text;
      if (!keys.has(k)) keys.set(k, `${path.relative(SRC, file)}:${sf.getLineAndCharacterOfPosition(n.getStart(sf)).line + 1}`);
    }
    n.forEachChild(visit);
  })(sf);
}

const sorted = [...keys.keys()].sort();
fs.writeFileSync(path.join(DIR, 'ar.json'), JSON.stringify(Object.fromEntries(sorted.map((k) => [k, k])), null, 1) + '\n');

const en = JSON.parse(fs.readFileSync(path.join(DIR, 'en.json'), 'utf8'));
const ph = (s) => (s.match(/\{\d+\}/g) ?? []).sort().join();
const missing = sorted.filter((k) => !en[k] || !String(en[k]).trim());
const badPh = sorted.filter((k) => en[k] && ph(k) !== ph(en[k]));
const unused = Object.keys(en).filter((k) => !keys.has(k));

if (process.argv.includes('--stub')) {
  fs.writeFileSync(path.join(DIR, 'missing.json'), JSON.stringify(Object.fromEntries(missing.map((k) => [k, ''])), null, 1) + '\n');
}
console.log(`i18n: ${sorted.length} keys · English ${sorted.length - missing.length}/${sorted.length}` + (unused.length ? ` · ${unused.length} unused in en.json` : ''));
if (badPh.length) console.error('Placeholders differ:\n  ' + badPh.map((k) => `${keys.get(k)}  ${k}  →  ${en[k]}`).join('\n  '));
if (missing.length) console.error(`Missing English (${missing.length}):\n  ` + missing.slice(0, 40).map((k) => `${keys.get(k)}  ${k}`).join('\n  ') + (missing.length > 40 ? '\n  …' : ''));
process.exit(missing.length || badPh.length ? 1 : 0);
