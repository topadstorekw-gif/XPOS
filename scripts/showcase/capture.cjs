#!/usr/bin/env node
/**
 * XPOS store page screenshots — run on every release so "/" always shows the current system.
 *
 *   WEB=http://127.0.0.1:4173 API=http://127.0.0.1:8000 APP=http://127.0.0.1:8090 \
 *   XPOS_USER=manager XPOS_PASS=password123 CASHIER_USER=cashier1 VERSION=1.0.5 \
 *   OUT=frontend/public/showcase node scripts/showcase/capture.cjs
 *
 * Pages are found from the system itself: the tiles on /apps (every module the user can open).
 * APP (Flutter web build of mobile/) is optional. Writes OUT/showcase.json + OUT/web/*.jpg + OUT/app/*.jpg.
 *
 * Cache busting: every image is saved under a content-hashed name (pos-d.3f9a1c2b7e10.jpg), so a new
 * release never reuses an old URL (browser, LiteSpeed, CDN and the app all fetch the new file), and
 * showcase.json carries media_version (hash of all images) + updated_at.
 */
const { chromium } = require('playwright');
const fs = require('fs');
const crypto = require('crypto');
const path = require('path');

const WEB = (process.env.WEB || 'http://127.0.0.1:4173').replace(/\/$/, '');
const API = (process.env.API || WEB).replace(/\/$/, '') + '/api/v1';
const APP = process.env.APP && process.env.APP.replace(/\/$/, '');
const OUT = path.resolve(process.env.OUT || 'frontend/public/showcase');
const USER = process.env.XPOS_USER || 'manager';
const PASS = process.env.XPOS_PASS || 'password123';
const CASHIER = process.env.CASHIER_USER || '';
const CASHIER_PASS = process.env.CASHIER_PASS || PASS;
const ICON = process.env.APP_ICON || path.resolve(__dirname, '../../mobile/ios/Runner/Assets.xcassets/AppIcon.appiconset/Icon-App-1024x1024@1x.png');

const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const hashes = [];
/** Renames OUT/<rel> to a content-hashed name and returns the new relative path. */
function hashed(rel) {
  const full = path.join(OUT, rel);
  const h = crypto.createHash('sha256').update(fs.readFileSync(full)).digest('hex').slice(0, 12);
  const ext = path.extname(rel);
  const out = rel.slice(0, -ext.length) + '.' + h + ext;
  fs.renameSync(full, path.join(OUT, out));
  hashes.push(h);
  return out;
}

async function login(username, password) {
  const r = await fetch(API + '/auth/login', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ username, password, app: 'manager', device_name: 'showcase' }) });
  const j = await r.json();
  if (!r.ok || !j.data?.token) throw new Error('login failed for ' + username + ': ' + JSON.stringify(j).slice(0, 200));
  return j.data;
}

/** SEED_DEMO=1: buy stock, open a shift and sell, so the screens show real-looking data (fresh CI database only). */
async function seedDemo(session) {
  const token = session.token;
  const branch_id = session.branch?.id;
  const call = async (method, url, body) => {
    const r = await fetch(API + url, { method, headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: 'Bearer ' + token,
      'Idempotency-Key': Math.random().toString(36).slice(2) + Date.now() }, body: body ? JSON.stringify(body) : undefined });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) console.warn('seed', method, url, r.status, j.message);
    return j.data;
  };
  const list = (await call('GET', '/products?per_page=50'))?.data ?? (await call('GET', '/products?per_page=50')) ?? [];
  const by = (bc) => (Array.isArray(list) ? list : []).find((p) => p.barcode === bc)?.id;
  const [iphone, samsung, charger, kase] = ['1000000000001', '1000000000002', '2000000000001', '2000000000002'].map(by);
  if (!iphone) return console.warn('seed: demo products not found');
  const sup = await call('POST', '/suppliers', { name: 'شركة الخليج للهواتف', phone: '55500011' });
  const im = (p, n) => Array.from({ length: n }, (_, i) => p + String(i + 1).padStart(4, '0'));
  await call('POST', '/purchases', { branch_id, supplier_id: sup?.id, paid_amount: 1500, items: [
    { product_id: iphone, quantity: 6, unit_cost: 330, imeis: im('35693803564', 6) },
    { product_id: samsung, quantity: 4, unit_cost: 300, imeis: im('35212311000', 4) },
    { product_id: charger, quantity: 8, unit_cost: 2 }, { product_id: kase, quantity: 40, unit_cost: 0.8 }] });
  await call('POST', '/cash-sessions/open', { branch_id, opening_cash: 50 });
  const cust = await call('POST', '/customers', { name: 'أحمد الكندري', phone: '99887766' });
  await call('POST', '/sales', { branch_id, items: [{ product_id: iphone, imeis: [im('35693803564', 1)[0]] }, { product_id: kase, quantity: 2 }], payments: [{ method: 'cash', amount: 385 }] });
  await call('POST', '/sales', { branch_id, customer_id: cust?.id, items: [{ product_id: samsung, imeis: [im('35212311000', 1)[0]] }], payments: [{ method: 'knet', amount: 200 }] });
  await call('POST', '/sales', { branch_id, items: [{ product_id: charger, quantity: 3 }], payments: [{ method: 'knet', amount: 15 }] });
}

async function main() {
  fs.rmSync(OUT, { recursive: true, force: true });
  fs.mkdirSync(OUT + '/web', { recursive: true });
  fs.mkdirSync(OUT + '/app', { recursive: true });
  const session = await login(USER, PASS);
  if (process.env.SEED_DEMO) await seedDemo(session);
  const b = await chromium.launch();
  const manifest = { version: process.env.VERSION || null, generated_at: new Date().toISOString(), web: [], app: [] };

  // ---------------------------------------------------------------- web: desktop + phone
  const desktop = await b.newContext({ viewport: { width: 1366, height: 820 }, locale: 'ar' });
  const phone = await b.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true, locale: 'ar' });
  for (const ctx of [desktop, phone]) {
    await ctx.addInitScript((s) => localStorage.setItem('xpos.session', s), JSON.stringify(session));
  }
  const pd = await desktop.newPage();
  const pm = await phone.newPage();

  await pd.goto(WEB + '/apps');
  await pd.waitForSelector('a.tile');
  const pages = [{ id: 'apps', title: 'شاشة التطبيقات', route: '/apps' }].concat(
    await pd.$$eval('a.tile', (as) => as.map((a) => ({ route: new URL(a.href).pathname, title: a.textContent.trim() }))
      .map((t) => ({ ...t, id: t.route.replace(/^\//, '') })).filter((t) => t.id !== 'license-admin')),
  );

  for (const pg of pages) {
    const item = { id: pg.id, title: pg.title };
    for (const [p, kind] of [[pd, 'desktop'], [pm, 'mobile']]) {
      await p.goto(WEB + pg.route);
      await p.waitForLoadState('networkidle').catch(() => {});
      await wait(900);
      const file = `web/${pg.id.replace(/\W+/g, '-')}-${kind === 'desktop' ? 'd' : 'm'}.jpg`;
      await p.screenshot({ path: path.join(OUT, file), type: 'jpeg', quality: 78 });
      item[kind] = hashed(file);
    }
    manifest.web.push(item);
    console.log('web', pg.route);
  }

  // ---------------------------------------------------------------- Flutter app (web build of mobile/)
  if (APP) {
    const enc = (s) => Buffer.from(JSON.stringify(s)).toString('base64url');
    const shots = [{ id: 'login', title: 'تسجيل الدخول', q: '' }, { id: 'home', title: 'الرئيسية · المدير', q: '?session=' + enc(session) }];
    if (CASHIER) shots.push({ id: 'home-cashier', title: 'الرئيسية · الكاشير', q: '?session=' + enc(await login(CASHIER, CASHIER_PASS)) });
    const ctx = await b.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true });
    for (const s of shots) {
      const p = await ctx.newPage();
      await p.goto(APP + '/' + s.q);
      await wait(6000);
      const file = `app/${s.id}.jpg`;
      await p.screenshot({ path: path.join(OUT, file), type: 'jpeg', quality: 80 });
      manifest.app.push({ id: s.id, title: s.title, image: hashed(file) });
      await p.close();
      console.log('app', s.id);
    }
    const tab = await b.newContext({ viewport: { width: 1180, height: 820 }, deviceScaleFactor: 1 });
    const p = await tab.newPage();
    await p.goto(APP + '/?session=' + enc(session));
    await wait(6000);
    await p.screenshot({ path: path.join(OUT, 'app/home-tablet.jpg'), type: 'jpeg', quality: 80 });
    manifest.app.push({ id: 'home-tablet', title: 'الرئيسية · آيباد', image: hashed('app/home-tablet.jpg') });
  }
  if (fs.existsSync(ICON)) {
    fs.copyFileSync(ICON, path.join(OUT, 'app/icon.png'));
    manifest.app_icon = hashed('app/icon.png');
  }
  manifest.media_version = crypto.createHash('sha256').update(hashes.join(',')).digest('hex').slice(0, 12);
  manifest.updated_at = new Date().toISOString();

  fs.writeFileSync(path.join(OUT, 'showcase.json'), JSON.stringify(manifest, null, 2));
  await b.close();
  console.log(`showcase: ${manifest.web.length} web pages, ${manifest.app.length} app screens → ${OUT}`);
}

main().catch((e) => { console.error(e); process.exit(1); });
