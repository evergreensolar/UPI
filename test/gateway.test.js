import { test } from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { createApp, loadConfig, upiLink } from '../app.js';
import { checkPaytm } from '../lib/paytm.js';
import { Store } from '../lib/store.js';

const API_KEY = 'k'.repeat(32);
const ADMIN = 'correct-horse-battery';
const env = {
  UPI_ID: 'paytmqr5kmsuw@ptys', PAYEE_NAME: 'EVERGREEN SOLAR', PAYTM_MID: 'TESTMID0001',
  API_KEY, ADMIN_PASSWORD: ADMIN, WEBHOOK_URL: 'https://hooks.example.test/paid', WEBHOOK_SECRET: 'whsec',
};

async function start({ paytm, envOverride = {}, store } = {}) {
  const sent = [];
  const fakeFetch = async (url, opts = {}) => {
    if (String(url).startsWith('https://hooks.example.test')) { sent.push(opts); return new Response('ok'); }
    return paytm(new URL(url));
  };
  const config = loadConfig({ ...env, ...envOverride });
  const app = createApp({
    config, store: store || new Store(null), fetchImpl: fakeFetch,
    checker: (order, o) => checkPaytm(order, { ...o, fetchImpl: fakeFetch }),
  });
  const server = await new Promise((r) => { const s = app.listen(0, () => r(s)); });
  const base = `http://127.0.0.1:${server.address().port}`;
  return { base, sent, close: () => server.close(), app };
}

const auth = { Authorization: `Bearer ${API_KEY}`, 'Content-Type': 'application/json' };
const create = (base, body) => fetch(`${base}/api/orders`, { method: 'POST', headers: auth, body: JSON.stringify(body) });
const paytmSays = (fields) => (url) => {
  const q = JSON.parse(url.searchParams.get('JsonData'));
  return Response.json({ ORDERID: q.ORDERID, CURRENCY: 'INR', BANKTXNID: '412345678901', TXNID: 'T1', TXNDATE: '2026-12-12 10:00:00', ...fields(q) });
};

test('creates an order with a QR and a UPI link carrying the exact amount and order ID', async () => {
  const s = await start({ paytm: paytmSays(() => ({ STATUS: 'PENDING' })) });
  const res = await create(s.base, { amount: '499', note: 'Invoice 101', client_order_id: 'inv-101' });
  assert.equal(res.status, 201);
  const o = await res.json();
  assert.match(o.id, /^ORD[A-Z0-9]{16}$/);
  assert.equal(o.amount, '499.00');
  assert.equal(o.status, 'pending');
  assert.match(o.qr_image, /^data:image\/png;base64,/);
  const link = new URL(o.upi_link.replace('upi://', 'https://'));
  assert.equal(link.searchParams.get('pa'), 'paytmqr5kmsuw@ptys');
  assert.equal(link.searchParams.get('am'), '499.00');
  assert.equal(link.searchParams.get('tr'), o.id);
  assert.equal(link.searchParams.get('pn'), 'EVERGREEN SOLAR');
  s.close();
});

test('marks paid only when Paytm confirms the same order and exact amount, then sends a signed webhook', async () => {
  const s = await start({ paytm: paytmSays(() => ({ STATUS: 'TXN_SUCCESS', TXNAMOUNT: '499.00' })) });
  const o = await (await create(s.base, { amount: 499, redirect_url: 'https://shop.example/thanks' })).json();
  const st = await (await fetch(`${s.base}/pay/${o.id}/status`)).json();
  assert.equal(st.status, 'paid');
  assert.equal(st.utr, '412345678901');
  assert.equal(st.redirect_url, 'https://shop.example/thanks');
  await new Promise((r) => setTimeout(r, 50));
  assert.equal(s.sent.length, 1);
  const [, t, v1] = s.sent[0].headers['X-Signature'].match(/^t=(\d+),v1=([a-f0-9]+)$/);
  assert.equal(v1, crypto.createHmac('sha256', 'whsec').update(`${t}.${s.sent[0].body}`).digest('hex'));
  assert.equal(JSON.parse(s.sent[0].body).order.status, 'paid');
  s.close();
});

test('stays pending on a wrong amount, a different order ID, a blocked server or a network error', async () => {
  const cases = [
    paytmSays(() => ({ STATUS: 'TXN_SUCCESS', TXNAMOUNT: '1.00' })),
    paytmSays(() => ({ STATUS: 'TXN_SUCCESS', TXNAMOUNT: '499.00', ORDERID: 'ORDSOMEONEELSE00001' })),
    paytmSays(() => ({ STATUS: 'TXN_SUCCESS', TXNAMOUNT: '499.00', BANKTXNID: '', TXNID: '' })),
    () => new Response('<HTML><TITLE>Access Denied</TITLE></HTML>', { status: 403 }),
    () => { throw new TypeError('fetch failed'); },
  ];
  for (const paytm of cases) {
    const s = await start({ paytm });
    const o = await (await create(s.base, { amount: '499' })).json();
    const st = await (await fetch(`${s.base}/pay/${o.id}/status`)).json();
    assert.equal(st.status, 'pending');
    assert.equal(s.sent.length, 0);
    s.close();
  }
});

test('the API needs the key and rejects bad input', async () => {
  const s = await start({ paytm: paytmSays(() => ({ STATUS: 'PENDING' })) });
  assert.equal((await fetch(`${s.base}/api/orders`, { method: 'POST', body: '{}', headers: { 'Content-Type': 'application/json' } })).status, 401);
  assert.equal((await fetch(`${s.base}/api/orders`, { method: 'POST', body: '{}', headers: { ...auth, Authorization: 'Bearer wrong' } })).status, 401);
  for (const bad of [{ amount: '0.5' }, { amount: '-5' }, { amount: '1e3' }, { amount: '100001' }, { amount: '10', redirect_url: 'javascript:alert(1)' }, { amount: '10', client_order_id: '<x>' }]) {
    assert.equal((await create(s.base, bad)).status, 422, JSON.stringify(bad));
  }
  s.close();
});

test('the admin page needs the password and a form token', async () => {
  const s = await start({ paytm: paytmSays(() => ({ STATUS: 'PENDING' })) });
  assert.equal((await fetch(`${s.base}/admin`)).status, 401);
  const bad = { Authorization: `Basic ${Buffer.from('admin:nope').toString('base64')}` };
  assert.equal((await fetch(`${s.base}/admin`, { headers: bad })).status, 401);
  const good = { Authorization: `Basic ${Buffer.from(`admin:${ADMIN}`).toString('base64')}` };
  const html = await (await fetch(`${s.base}/admin`, { headers: good })).text();
  const csrf = html.match(/name="csrf" value="([a-f0-9]+)"/)[1];
  const form = (body) => fetch(`${s.base}/admin/orders`, { method: 'POST', redirect: 'manual', headers: { ...good, 'Content-Type': 'application/x-www-form-urlencoded' }, body });
  assert.equal((await form('amount=10&csrf=bad')).status, 403);
  const ok = await form(`amount=10&note=Test&csrf=${csrf}`);
  assert.equal(ok.status, 303);
  assert.match(ok.headers.get('location'), /^\/admin\?created=ORD/);
  s.close();
});

test('the pay page escapes notes and shows the QR', async () => {
  const s = await start({ paytm: paytmSays(() => ({ STATUS: 'PENDING' })) });
  const o = await (await create(s.base, { amount: '10', note: '<script>x</script>' })).json();
  const html = await (await fetch(`${s.base}/pay/${o.id}`)).text();
  assert.ok(!html.includes('<script>x'));
  assert.ok(html.includes('data:image/png;base64,'));
  assert.equal((await fetch(`${s.base}/pay/ORDDOESNOTEXIST0000`)).status, 404);
  s.close();
});

test('shows a setup message until the settings are filled in', async () => {
  const s = await start({ paytm: () => {}, envOverride: { PAYTM_MID: '', API_KEY: 'short' } });
  const res = await fetch(`${s.base}/admin`);
  assert.equal(res.status, 503);
  const html = await res.text();
  assert.ok(html.includes('PAYTM_MID') && html.includes('API_KEY'));
  s.close();
});

test('orders survive a restart (saved to disk)', async () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'upi-'));
  const s = await start({ paytm: paytmSays(() => ({ STATUS: 'PENDING' })), store: new Store(dir) });
  const o = await (await create(s.base, { amount: '25' })).json();
  s.close();
  const again = new Store(dir);
  assert.equal(again.get(o.id).amount, '25.00');
});

test('upi link encodes spaces as %20', () => {
  const link = upiLink({ id: 'ORDX', amount: '1.00', note: 'a b' }, { upiId: 'x@ptys', payeeName: 'EVERGREEN SOLAR' });
  assert.ok(link.includes('pn=EVERGREEN%20SOLAR') && link.includes('tn=a%20b'));
});
