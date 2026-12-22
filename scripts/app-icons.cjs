/*
 * Draws the mobile app's pictures from the web app's own drawings (frontend/src/lib/appIcons.ts and the XPOS mark),
 * so both always look the same. Run it after changing an icon:  node scripts/app-icons.cjs   (needs playwright)
 */
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const ROOT = path.resolve(__dirname, '..');
const ts = require(path.join(ROOT, 'frontend/node_modules/typescript'));
const src = fs.readFileSync(path.join(ROOT, 'frontend/src/lib/appIcons.ts'), 'utf8');
const mod = { exports: {} };
new Function('module', 'exports', ts.transpileModule(src, { compilerOptions: { module: 'CommonJS' } }).outputText)(mod, mod.exports);
const { ICON_GROUP, appIconBody } = mod.exports;

const svg = (size, box, body, extra = '') => `<svg xmlns="http://www.w3.org/2000/svg" width="${size}" height="${size}" viewBox="0 0 ${box} ${box}" style="display:block;${extra}">${body}</svg>`;
const MARK = '<path d="M0 9a9 9 0 0 1 9-9h22a9 9 0 0 1 9 9v31l-5-4-5 4-5-4-5 4-5-4-5 4-5-4-5 4z" fill="#ff8a24"/><path d="M12.5 10.500l15 16M27.500 10.500l-15 16" stroke="#0b3f37" stroke-width="5.5" stroke-linecap="round"/>';
/** the mark centred on the green of the app; [part] = how much of the width it takes */
const launcher = (size, part) => { const w = 40 / part, o = (w - 40) / 2; return svg(size, w, `<rect width="${w}" height="${w}" fill="#0b3f37"/><g transform="translate(${o} ${o})">${MARK}</g>`); };

(async () => {
  const b = await chromium.launch();
  const p = await b.newPage();
  const shot = async (markup, size, file, solid) => {
    await p.setViewportSize({ width: size, height: size });
    await p.setContent(`<body style="margin:0;background:transparent">${markup}`);
    fs.mkdirSync(path.dirname(file), { recursive: true });
    await p.screenshot({ path: file, omitBackground: !solid });
  };
  const m = path.join(ROOT, 'mobile');
  for (const id of Object.keys(ICON_GROUP)) {
    await shot(svg(216, 96, appIconBody(id, 'x')), 216, `${m}/assets/icons/${id}.png`);
    // the management family is dark green: on a dark page it needs a lighter plate (same values as theme.css)
    if (ICON_GROUP[id] === 'admin') await shot(svg(216, 96, appIconBody(id, 'x'), '--ic-admin:#41705f;--ic-admin-2:#2b5246'), 216, `${m}/assets/icons/${id}-dark.png`);
  }
  await shot(svg(160, 40, MARK), 160, `${m}/assets/icons/mark.png`);

  const ios = `${m}/ios/Runner/Assets.xcassets`;
  for (const f of fs.readdirSync(`${ios}/AppIcon.appiconset`).filter((x) => x.endsWith('.png'))) {
    const [, pt, x] = f.match(/-([\d.]+)x[\d.]+@(\d)x/);
    const px = Math.round(pt * x);
    await shot(launcher(px, 0.56), px, `${ios}/AppIcon.appiconset/${f}`, true);
  }
  for (const [s, x] of [['', 1], ['@2x', 2], ['@3x', 3]]) await shot(svg(96 * x, 40, MARK), 96 * x, `${ios}/LaunchImage.imageset/LaunchImage${s}.png`);
  for (const [d, px] of [['mdpi', 48], ['hdpi', 72], ['xhdpi', 96], ['xxhdpi', 144], ['xxxhdpi', 192]]) await shot(launcher(px, 0.6), px, `${m}/android/app/src/main/res/mipmap-${d}/ic_launcher.png`, true);
  for (const [f, px, part] of [['favicon.png', 32, 0.7], ['icons/Icon-192.png', 192, 0.56], ['icons/Icon-512.png', 512, 0.56], ['icons/Icon-maskable-192.png', 192, 0.5], ['icons/Icon-maskable-512.png', 512, 0.5]]) await shot(launcher(px, part), px, `${m}/web/${f}`, true);
  await b.close();
})();
