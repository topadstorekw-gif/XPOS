/*
 * Opens every page and the main dialogs of the web app and reports: script / server errors, a page wider than the
 * screen, text cut or out of the screen, contrast under 4.5 (3 for large text), fields under 16px on phones.
 *
 *   scripts/qa/serve.sh                                                  (demo system: API :8000, web :4173)
 *   node scripts/qa/audit.cjs <user> <light|dark> <width> <ar|en> [filter]   e.g. owner dark 390 ar 'pos|sale'
 *
 * Screenshots: $OUT (default: <tmp>/xpos-qa). PASS = password, TABS = pages at a time, T = click timeout in ms.
 * "STEP … Timeout" is a button that was not there: hidden by permission, or no such row in the demo data.
 * "SPILL hbar" on the home page is by design: hour labels wider than their bar.
 * Run at most two at a time; more gives false timeouts.
 */
const { chromium } = require('playwright'); const fs = require('fs'); const path = require('path');
const OUT = process.env.OUT || path.join(require('os').tmpdir(), 'xpos-qa'); fs.mkdirSync(OUT, { recursive: true });
const [user, theme, w, lang, only] = process.argv.slice(2);
const B = process.env.BASE || 'http://127.0.0.1:4173', W = +w, H = W < 700 ? 844 : W < 1100 ? 1024 : 900, phone = W < 700;
const top = '.dialog:last-of-type ';
const S = [
  ['home', '/apps'], ['home-user', '/apps', ['.usermenu__btn']], ['home-bell', '/apps', ['.bell__btn']], ['home-search', '/apps', ['.appbar__find:visible, .appbar__btn--narrow:visible']],
  ['pos', '/pos'], ['pos-cart', '/pos', ['ADD', 'CART']], ['pos-cust', '/pos', ['ADD', 'CART', '.cust--add']], ['pos-disc', '/pos', ['ADD', 'CART', '.cart__tool:not(.cart__back) >> nth=0']],
  ['pos-price', '/pos', ['ADD', 'CART', '.line__price']], ['pos-split', '/pos', ['ADD', 'CART', '.paym__btn >> nth=-1', '.cart__collect']], ['pos-cash', '/pos', ['ADD', 'CART', '.cart__collect']],
  ['pos-knet', '/pos', ['ADD', 'CART', '.paym__btn >> nth=1']], ['pos-imei', '/pos', ['.pcard:has(.pcard__tag:not(.pcard__tag--used)):not(:has(.pcard__tag--used)) >> nth=0']], ['pos-last', '/pos', ['.pos__tools .btn >> nth=0']], ['pos-drawer', '/pos', ['.pos__tools .btn >> nth=1']],
  ['products', '/products'], ['prod-panel', '/products', [phone || W < 900 ? '.plcard >> nth=3' : '.pcell__name >> nth=3']], ['prod-new', '/products', ['.ptop .btn--primary']], ['prod-labels', '/products', ['.ptop button.btn--secondary >> nth=0']],
  ['prod-prices', '/products?price_history=1'], ['prod-trace', '/products?search=356938035640003'],
  ['media', '/products', ['.ptop .btn--primary', top + '.mbtn, .dialog button:has-text("المجلدات"), .dialog button:has-text("older")']],
  ['sales', '/sales'], ['sale-det', '/sales', [W < 900 ? '.scard >> nth=0' : '.srow__open >> nth=0']], ['sale-view', '/sales', [W < 900 ? '.scard-wrap .sact .btn >> nth=0' : '.stable .sact .btn >> nth=0']], ['sale-edit', '/sales', [(W < 900 ? '.scard-wrap' : '.stable') + ' .sact .btn >> nth=3']], ['sale-void', '/sales', [(W < 900 ? '.scard-wrap' : '.stable') + ' .sact .btn--danger >> nth=0']], ['sale-wa', '/sales', [(W < 900 ? '.scard-wrap' : '.stable') + ' .sact__wa >> nth=0']],
  ...(phone ? [['sales-filter', '/sales', ['.sfilters__toggle']]] : []),
  ['customers', '/customers'], ['cust-new', '/customers', ['.cust__top .btn--primary']], ['customer', '/customers/1'], ['customer2', '/customers/2'], ['cust-items', '/customers/2', ['.ptab >> nth=1']], ['cust-stmt', '/customers/2', ['.ptab >> nth=3']], ['cust-collect', '/customers/2', ['.pdue .btn--primary']],
  ['used', '/used'], ['used-new', '/used', ['.used__bar .btn--primary']], ['used-edit', '/used', ['.ucard .btn >> nth=0']],
  ['stocktakes', '/stocktakes'], ['stk-new', '/stocktakes', ['.stk__bar .btn--primary']], ['stocktake', '/stocktakes/1'],
  ['repairs', '/repairs'], ['rep-new', '/repairs', ['.used__bar .btn--primary']], ['rep-ticket', '/repairs', ['.rtc__btn']], ['rep-deliver', '/repairs', ['.rtc__btn', '.rtk__actions .btn--primary']], ['rep-scrap', '/repairs', ['.rep__view .seg__btn >> nth=1']],
  ['warranty', '/warranty'], ['warranty-hit', '/warranty', ['FILL:.wq__form .input=0001', '.wq__form .btn']],
  ['suppliers', '/suppliers'], ['sup-new', '/suppliers', ['.cust__top .btn--primary']], ['supplier', '/suppliers/3'], ['sup-pay', '/suppliers/2', ['.sbal__box--pay .btn']], ['sup-inv', '/suppliers/3', ['.ptab >> nth=1']], ['sup-items', '/suppliers/3', ['.ptab >> nth=2']],
  ['purchases', '/purchases'], ['pur-det', '/purchases', [W < 900 ? '.scard >> nth=-1' : '.stable tbody tr >> nth=-1']], ['pur-new', '/purchases/new'], ['pur-line', '/purchases/new', ['FILL:.psearch .input=iPhone', 'WAIT', '.psearch__hits button >> nth=0']],
  ['branches', '/branches'], ['br-new', '/branches', ['.cust__top .btn--primary, .cust__add.btn--primary']], ['br-transfer', '/branches', ['.cust__add.btn--secondary']],
  ['users', '/users'], ['usr-new', '/users', ['.cust__add.btn--primary']], ['usr-perms', '/users', [(W < 900 ? '.scards' : '.stable') + ' .sact .btn >> nth=1']], ['usr-pwd', '/users', [(W < 900 ? '.scards' : '.stable') + ' .sact .btn >> nth=2']], ['roles', '/users', ['.ptab >> nth=1']],
  ['reports', '/reports'], ['rep-profit', '/reports', ['.ptab >> nth=1']], ['rep-repairs', '/reports', ['.ptab >> nth=2']], ['rep-exp', '/reports', ['.ptab >> nth=1', '.pbox .btn--primary']],
  ['license', '/license-admin'], ['lic-new', '/license-admin', ['.cust__add.btn--primary']], ['lic-audit', '/license-admin', ['.ptab >> nth=1']],
  ['returns', '/returns'], ['ret-hit', '/returns', ['FILL:#rt_q=900004', '.rbar .btn--primary', 'WAIT', '.rline input[type=checkbox]']], ['ret-log', '/returns', ['.ptab >> nth=1']], ['ret-sup', '/returns', ['.ptab >> nth=2']], ['ret-war', '/returns', ['.ptab >> nth=3']],
  ['shifts', '/shifts'], ['shift-det', '/shifts', ['.stable .btn >> nth=0']], ['orders', '/app-orders'], ['audit', '/audit'], ['audit-det', '/audit', ['.stable .btn >> nth=1']],
  ['settings', '/settings'], ['set-wa', '/settings', ['.ptab >> nth=1']], ['set-bak', '/settings', ['.ptab >> nth=2']], ['set-upd', '/settings', ['.ptab >> nth=3']],
  ['store', '/'], ['store-end', '/', ['END']], ['login', '/login', [], 1], ['setup', '/setup', [], 1],
].filter((s) => !only || new RegExp(only).test(s[0]));

function check(W) {
  const out = []; const cv = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
  const rgba = (c) => { cv.clearRect(0, 0, 1, 1); cv.fillStyle = '#000'; cv.fillStyle = c; cv.fillRect(0, 0, 1, 1); const d = cv.getImageData(0, 0, 1, 1).data; return [d[0], d[1], d[2], d[3] / 255]; };
  const over = (a, b) => [0, 1, 2].map((i) => a[i] * a[3] + b[i] * (1 - a[3])).concat(1);
  const lum = (c) => { const f = [0, 1, 2].map((i) => { const v = c[i] / 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }); return 0.2126 * f[0] + 0.7152 * f[1] + 0.0722 * f[2]; };
  const root = [...document.querySelectorAll('.dialog')].pop() || document.body;
  if (document.documentElement.scrollWidth > W) out.push('PAGE WIDER ' + document.documentElement.scrollWidth);
  const name = (e) => (e.className?.baseVal ?? e.className ?? '').toString().split(' ').slice(0, 2).join('.') || e.tagName;
  const seen = new Set();
  const tw = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
  while (tw.nextNode()) {
    const n = tw.currentNode, t = n.textContent.trim(); if (!t) continue; const e = n.parentElement; if (!e || e.closest('script,style,noscript,option,.visually-hidden,.cart__words,iframe')) continue;
    const cs = getComputedStyle(e); if (cs.visibility === 'hidden') continue; const r = document.createRange(); r.selectNodeContents(n); const b = r.getBoundingClientRect(); if (b.width < 2 || b.height < 2) continue;
    // clipped / out of the screen
    let sc = false, op = 1, layers = [], img = false, clip = null;
    for (let p = e; p; p = p.parentElement) { const s = getComputedStyle(p); op *= +s.opacity; if (/auto|scroll/.test(s.overflowX) && p.scrollWidth > p.clientWidth + 1) sc = true; if (s.display === 'none') sc = true;
      if (!clip && /hidden|clip/.test(s.overflowX) && p !== document.body && s.textOverflow !== 'ellipsis' && !p.closest('.pswitch') && !s.webkitLineClamp.match(/\d/)) clip = p;
      if (!layers.done) { if (s.backgroundImage !== 'none' && !/SELECT/.test(p.tagName)) { img = /gradient/.test(s.backgroundImage) ? img : true; } const c = rgba(s.backgroundColor); if (c[3] > 0) { layers.push(c); if (c[3] > 0.99) layers.done = 1; } } }
    if (op === 0 || (e.closest('.logo') && e.closest('.auth'))) continue;
    if (!sc && (b.right > W + 1 || b.left < -1)) out.push(`OFFSCREEN ${name(e)} "${t.slice(0, 24)}" ${Math.round(b.left)}..${Math.round(b.right)}`);
    else if (!sc && clip) { const c = clip.getBoundingClientRect(); if (b.right > c.right + 2 || b.left < c.left - 2) out.push(`CLIPPED ${name(e)} in ${name(clip)} "${t.slice(0, 24)}"`); }
    const pr = e.getBoundingClientRect(); if (cs.whiteSpace === 'nowrap' && !sc && e.parentElement) { const q = e.parentElement.getBoundingClientRect(); if (b.width > q.width + 3 && cs.textOverflow !== 'ellipsis' && q.width > 4 && getComputedStyle(e).position !== 'absolute') out.push(`SPILL ${name(e)} in ${name(e.parentElement)} "${t.slice(0, 24)}"`); }
    if (e.closest(':disabled,[aria-disabled=true]') || img || op < 0.95) continue;
    let bg = [255, 255, 255, 1]; for (const l of layers.reverse()) bg = over(l, bg);
    const fg = over(rgba(cs.color), bg), a = lum(fg), z = lum(bg), ratio = (Math.max(a, z) + 0.05) / (Math.min(a, z) + 0.05);
    const px = parseFloat(cs.fontSize), big = px >= 24 || (px >= 18.6 && +cs.fontWeight >= 700);
    if (ratio < (big ? 3 : 4.5)) { const k = name(e) + ratio.toFixed(1); if (!seen.has(k)) { seen.add(k); out.push(`CONTRAST ${ratio.toFixed(2)} ${name(e)} "${t.slice(0, 20)}"`); } }
  }
  document.querySelectorAll('input,select,textarea').forEach((i) => { const b = i.getBoundingClientRect(); if (b.width > 1 && phoneZoom && parseFloat(getComputedStyle(i).fontSize) < 16 && !/checkbox|radio|file/.test(i.type)) out.push('ZOOM ' + name(i) + ' ' + getComputedStyle(i).fontSize); });
  return [...new Set(out)].slice(0, 14);
}
(async () => {
  const f = `${OUT}/ses-${user}.json`;
  if (!fs.existsSync(f)) { const r = await fetch('http://127.0.0.1:8000/api/v1/auth/login', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ username: user, password: process.env.PASS || (user === 'owner' ? 'Showcase@123' : 'password123'), device_name: 'x' }) }); const j = await r.json(); if (!r.ok) throw new Error('login: ' + j.message); fs.writeFileSync(f, JSON.stringify(j.data)); }
  const dir = `${OUT}/${user}-${theme}-${W}-${lang}`; fs.mkdirSync(dir, { recursive: true });
  const b = await chromium.launch(); const opt = { viewport: { width: W, height: H }, timezoneId: 'Asia/Kuwait', isMobile: phone, hasTouch: phone, reducedMotion: 'reduce' };
  const init = ([s, t, l]) => { if (s) localStorage.setItem('xpos.session', s); localStorage.setItem('xpos.theme', t); localStorage.setItem('xpos.lang', l); };
  const c = await b.newContext(opt); await c.addInitScript(init, [fs.readFileSync(f, 'utf8'), theme, lang]);
  const g = await b.newContext(opt); await g.addInitScript(init, [null, theme, lang]);
  await c.route(/example\.com/, (r) => r.abort());
  let i = 0, bad = 0; const q = [...S];
  await Promise.all(Array.from({ length: +(process.env.TABS || 5) }, async () => {
    while (i < q.length) {
      const [name, route, steps = [], guest] = q[i++]; const p = await (guest ? g : c).newPage(); p.setDefaultTimeout(+(process.env.T || 6000)); const msg = [];
      p.on('pageerror', (e) => msg.push('ERROR ' + e.message.slice(0, 160))); p.on('dialog', (d) => { msg.push('NATIVE'); d.dismiss(); });
      p.on('response', (r) => { if (r.url().includes('/api/') && r.status() >= 500) msg.push(r.status() + r.url()); });
      p.on('console', (m) => { if (m.type() === 'error' && !/Failed to load|ERR_/.test(m.text())) msg.push('CONSOLE ' + m.text().slice(0, 140)); });
      try {
        await p.goto(B + route); await p.waitForLoadState('networkidle').catch(() => {});
        for (const s of steps) {
          if (s === 'ADD') { const plain = p.locator('.pcard:not(:disabled):not(:has(.pcard__tag))'); await plain.first().click(); await plain.last().click(); }
          else if (s === 'CART') { if (await p.locator('.pos__bar-btn').isVisible()) await p.click('.pos__bar-btn'); }
          else if (s === 'WAIT') await p.waitForTimeout(700); else if (s === 'END') await p.evaluate(() => scrollTo(0, 1e6));
          else if (s.startsWith('FILL:')) { const k = s.slice(5), j = k.lastIndexOf('='); await p.fill(k.slice(0, j), k.slice(j + 1)); }
          else await p.locator(s).first().click();
          await p.waitForTimeout(120);
        }
        await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(250);
      } catch (e) { msg.push('STEP ' + e.message.split('\n')[0].slice(0, 120)); }
      msg.push(...await p.evaluate(`(() => { const phoneZoom = ${phone}; return (${check})(${W}); })()`).catch((e) => ['EVAL ' + e.message.slice(0, 100)]));
      await p.screenshot({ path: `${dir}/${name}.png` }); await p.close();
      if (msg.length) { bad++; console.log(`[${user} ${theme} ${W} ${lang}] ${name}: ` + msg.join(' | ')); }
    }
  }));
  await b.close(); console.log(`done ${user} ${theme} ${W} ${lang}: ${S.length} screens, ${bad} with notes`);
})();
