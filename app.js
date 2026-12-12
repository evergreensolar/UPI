// Small personal UPI gateway (the app itself; server.js starts it).
// Each payment gets its own QR (your Paytm for Business UPI ID + exact amount + a unique order ID).
// The server then asks Paytm, with your MID, whether that order ID was paid, and marks it paid by itself.
import crypto from 'node:crypto';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import express from 'express';
import QRCode from 'qrcode';
import { Store } from './lib/store.js';
import { checkPaytm, toPaise, DEFAULT_STATUS_URL } from './lib/paytm.js';
import { payPage, adminPage, messagePage } from './lib/views.js';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const CHECK_EVERY_MS = 4_000; // never ask Paytm about one order more often than this
const GRACE_MS = 10 * 60_000; // keep checking for 10 minutes after the QR expires (late payments)

export function loadConfig(env = process.env) {
  return {
    upiId: (env.UPI_ID || '').trim(),
    payeeName: (env.PAYEE_NAME || 'Merchant').trim().slice(0, 50),
    mid: (env.PAYTM_MID || '').trim(),
    adminPassword: env.ADMIN_PASSWORD || '',
    apiKey: env.API_KEY || '',
    publicUrl: (env.PUBLIC_URL || '').trim().replace(/\/+$/, ''),
    webhookUrl: (env.WEBHOOK_URL || '').trim(),
    webhookSecret: env.WEBHOOK_SECRET || '',
    expiryMinutes: Math.min(Math.max(parseInt(env.ORDER_EXPIRY_MINUTES || '15', 10) || 15, 2), 60),
    statusUrl: env.PAYTM_STATUS_URL || DEFAULT_STATUS_URL,
    dataDir: env.DATA_DIR || path.join(HERE, 'data'),
  };
}

// Returns a list of what is missing, so the site can say exactly what to set.
export function configProblems(c) {
  const problems = [];
  if (!/^[a-zA-Z0-9.\-_]{2,256}@[a-zA-Z]{2,64}$/.test(c.upiId)) problems.push('UPI_ID');
  if (!/^[A-Za-z0-9]{5,40}$/.test(c.mid)) problems.push('PAYTM_MID');
  if (c.adminPassword.length < 10) problems.push('ADMIN_PASSWORD (at least 10 characters)');
  if (c.apiKey.length < 24) problems.push('API_KEY (at least 24 characters)');
  return problems;
}

function sameSecret(given, expected) {
  // Compare hashes so the comparison takes the same time whatever the input.
  const a = crypto.createHash('sha256').update(String(given)).digest();
  const b = crypto.createHash('sha256').update(String(expected)).digest();
  return crypto.timingSafeEqual(a, b);
}

function newOrderId() {
  const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
  const bytes = crypto.randomBytes(16);
  return 'ORD' + [...bytes].map((b) => chars[b % chars.length]).join('');
}

function parseAmount(value) {
  const s = String(value ?? '').trim();
  if (!/^\d{1,6}(\.\d{1,2})?$/.test(s)) return null;
  const paise = toPaise(s);
  if (paise < 100 || paise > 100_000_00) return null; // ₹1 to ₹1,00,000
  return { amount: (paise / 100).toFixed(2), paise };
}

function cleanNote(value) {
  // UPI apps dislike unusual characters in the note.
  return String(value ?? '').replace(/[^A-Za-z0-9 .,_\-/#]/g, '').trim().slice(0, 50);
}

function validRedirect(value) {
  if (!value) return null;
  try {
    const u = new URL(String(value));
    return u.protocol === 'https:' && String(value).length <= 500 ? u.toString() : undefined;
  } catch {
    return undefined;
  }
}

export function upiLink(order, config) {
  const q = new URLSearchParams({
    pa: config.upiId,
    pn: config.payeeName,
    am: order.amount,
    cu: 'INR',
    tr: order.id,
    tn: order.note || order.id,
  });
  return `upi://pay?${q.toString().replace(/\+/g, '%20')}`;
}

function publicOrder(order, baseUrl) {
  return {
    id: order.id,
    client_order_id: order.client_order_id,
    amount: order.amount,
    currency: 'INR',
    note: order.note,
    status: order.status,
    utr: order.utr,
    paytm_txn_id: order.txn_id,
    created_at: order.created_at,
    expires_at: order.expires_at,
    paid_at: order.paid_at,
    pay_url: `${baseUrl}/pay/${order.id}`,
  };
}

export function createApp({ config, store, checker = checkPaytm, fetchImpl = fetch, now = () => Date.now() }) {
  const app = express();
  app.set('trust proxy', 1);
  app.disable('x-powered-by');
  const csrfToken = crypto.createHmac('sha256', config.adminPassword || 'x').update('csrf').digest('hex');
  const inFlight = new Map();

  const baseUrlOf = (req) => config.publicUrl || `${req.protocol}://${req.get('host')}`;

  app.use((req, res, next) => {
    res.locals.nonce = crypto.randomBytes(16).toString('base64');
    res.set({
      'Content-Security-Policy': `default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; script-src 'nonce-${res.locals.nonce}'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'`,
      'X-Content-Type-Options': 'nosniff',
      'Referrer-Policy': 'no-referrer',
      'X-Frame-Options': 'DENY',
      'Cache-Control': 'no-store',
    });
    next();
  });

  // ---------- Payment checking ----------

  async function deliverWebhook(order, baseUrl) {
    if (!config.webhookUrl) return;
    const body = JSON.stringify({ event: 'order.paid', order: publicOrder(order, baseUrl) });
    const t = Math.floor(now() / 1000);
    const sig = config.webhookSecret
      ? crypto.createHmac('sha256', config.webhookSecret).update(`${t}.${body}`).digest('hex')
      : '';
    for (const wait of [0, 5_000, 30_000, 120_000]) {
      if (wait) await new Promise((r) => setTimeout(r, wait));
      try {
        const res = await fetchImpl(config.webhookUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-Event': 'order.paid', 'X-Signature': `t=${t},v1=${sig}` },
          body,
          signal: AbortSignal.timeout(10_000),
        });
        if (res.ok) {
          order.webhook = 'delivered';
          await store.put(order);
          return;
        }
      } catch { /* retry */ }
    }
    order.webhook = 'failed';
    await store.put(order);
  }

  // Checks one pending order with Paytm (at most once every few seconds) and updates it.
  async function refresh(order, baseUrl, { force = false } = {}) {
    if (order.status !== 'pending') return order;
    if (!force && order.last_checked_at && now() - order.last_checked_at < CHECK_EVERY_MS) return order;
    if (inFlight.has(order.id)) return inFlight.get(order.id);

    const job = (async () => {
      order.last_checked_at = now();
      const result = await checker(order, { mid: config.mid, statusUrl: config.statusUrl });
      if (order.status !== 'pending') return order;
      if (result.paid) {
        Object.assign(order, {
          status: 'paid',
          paid_at: new Date(now()).toISOString(),
          utr: result.utr,
          txn_id: result.txn_id,
          txn_date: result.txn_date,
          last_check_reason: null,
        });
        await store.put(order);
        deliverWebhook(order, baseUrl || config.publicUrl).catch(() => {});
        return order;
      }
      order.last_check_reason = result.reason;
      if (result.reason === 'paytm_blocked_server') {
        console.warn('Paytm refused this server ("Access Denied"). Host the app on a server in India.');
      }
      if (now() > Date.parse(order.expires_at) + GRACE_MS) order.status = 'expired';
      await store.put(order);
      return order;
    })().finally(() => inFlight.delete(order.id));

    inFlight.set(order.id, job);
    return job;
  }

  async function createOrder(input, baseUrl) {
    const amt = parseAmount(input.amount);
    if (!amt) return { error: 'amount must be between 1 and 100000, with at most 2 decimals' };
    const redirect = validRedirect(input.redirect_url);
    if (redirect === undefined) return { error: 'redirect_url must be a valid https:// URL' };
    const clientRef = input.client_order_id == null ? null : String(input.client_order_id);
    if (clientRef !== null && !/^[A-Za-z0-9_\-]{1,64}$/.test(clientRef)) {
      return { error: 'client_order_id may only use letters, numbers, _ and - (max 64)' };
    }
    const created = now();
    const order = {
      id: newOrderId(),
      client_order_id: clientRef,
      amount: amt.amount,
      amount_paise: amt.paise,
      note: cleanNote(input.note),
      redirect_url: redirect,
      status: 'pending',
      created_at: new Date(created).toISOString(),
      expires_at: new Date(created + config.expiryMinutes * 60_000).toISOString(),
      paid_at: null,
      utr: null,
      txn_id: null,
    };
    await store.put(order);
    const link = upiLink(order, config);
    return {
      order,
      json: {
        ...publicOrder(order, baseUrl),
        upi_link: link,
        qr_image: await QRCode.toDataURL(link, { margin: 1, width: 300 }),
      },
    };
  }

  // Background loop: keeps checking pending orders even if the customer closed the page.
  async function sweep() {
    for (const order of store.pending()) {
      try { await refresh(order); } catch (err) { console.error('Check failed:', err.message); }
    }
  }

  // ---------- Setup check ----------

  const problems = configProblems(config);
  app.use((req, res, next) => {
    if (!problems.length) return next();
    res.status(503).type('html').send(messagePage(
      'Almost ready',
      `Set these environment variables in Hostinger, then restart the app: ${problems.join(', ')}.`,
      res.locals.nonce,
    ));
  });

  // ---------- Customer payment page ----------

  app.get('/', (req, res) => res.type('html').send(messagePage(config.payeeName, 'Payments page.', res.locals.nonce)));

  app.get('/pay/:id', async (req, res) => {
    const order = store.get(req.params.id);
    if (!order) return res.status(404).type('html').send(messagePage('Not found', 'This payment link does not exist.', res.locals.nonce));
    const link = upiLink(order, config);
    const qr = await QRCode.toDataURL(link, { margin: 1, width: 300 });
    res.type('html').send(payPage({ order, payeeName: config.payeeName, qr, upiLink: link, nonce: res.locals.nonce }));
  });

  app.get('/pay/:id/status', async (req, res) => {
    let order = store.get(req.params.id);
    if (!order) return res.status(404).json({ error: 'not_found' });
    order = await refresh(order, baseUrlOf(req));
    res.json({
      status: order.status,
      qr_expired: order.status === 'pending' && now() > Date.parse(order.expires_at),
      utr: order.status === 'paid' ? order.utr : null,
      redirect_url: order.status === 'paid' ? order.redirect_url : null,
    });
  });

  // ---------- API (for your website or app) ----------

  const api = express.Router();
  api.use(express.json({ limit: '10kb' }));
  api.use((req, res, next) => {
    const header = req.get('authorization') || '';
    const key = header.startsWith('Bearer ') ? header.slice(7) : req.get('x-api-key') || '';
    if (!key || !sameSecret(key, config.apiKey)) return res.status(401).json({ error: 'invalid_api_key' });
    next();
  });

  api.post('/orders', async (req, res) => {
    const result = await createOrder(req.body || {}, baseUrlOf(req));
    if (result.error) return res.status(422).json({ error: result.error });
    res.status(201).json(result.json);
  });

  api.get('/orders/:id', async (req, res) => {
    let order = store.get(req.params.id);
    if (!order) return res.status(404).json({ error: 'not_found' });
    order = await refresh(order, baseUrlOf(req));
    res.json(publicOrder(order, baseUrlOf(req)));
  });

  api.get('/orders', (req, res) => {
    const limit = Math.min(Math.max(parseInt(req.query.limit, 10) || 50, 1), 200);
    res.json(store.list(limit).map((o) => publicOrder(o, baseUrlOf(req))));
  });

  app.use('/api', api);

  // ---------- Admin page (username: admin) ----------

  const admin = express.Router();
  admin.use((req, res, next) => {
    const [scheme, encoded] = (req.get('authorization') || '').split(' ');
    const [user, ...rest] = scheme === 'Basic' && encoded ? Buffer.from(encoded, 'base64').toString().split(':') : [];
    if (user === 'admin' && sameSecret(rest.join(':'), config.adminPassword)) return next();
    res.set('WWW-Authenticate', 'Basic realm="UPI admin", charset="UTF-8"').status(401).send('Login required');
  });
  admin.use(express.urlencoded({ extended: false, limit: '10kb' }));
  admin.use((req, res, next) => {
    if (req.method === 'POST' && !sameSecret(req.body?.csrf || '', csrfToken)) return res.status(403).send('Bad form token. Reload the page.');
    next();
  });

  const showAdmin = (req, res, extra = {}) => {
    const blocked = store.list(20).some((o) => o.last_check_reason === 'paytm_blocked_server');
    res.type('html').send(adminPage({
      orders: store.list(100),
      baseUrl: baseUrlOf(req),
      csrf: csrfToken,
      nonce: res.locals.nonce,
      warning: blocked ? 'Paytm is refusing to answer this server ("Access Denied"). Payments cannot be confirmed until the app runs on a server in India.' : null,
      ...extra,
    }));
  };

  admin.get('/', (req, res) => showAdmin(req, res, { created: /^ORD[A-Z0-9]{16}$/.test(req.query.created || '') ? req.query.created : null }));

  admin.post('/orders', async (req, res) => {
    const result = await createOrder({ amount: req.body.amount, note: req.body.note }, baseUrlOf(req));
    if (result.error) return res.status(422).type('html').send(messagePage('Could not create link', result.error, res.locals.nonce));
    res.redirect(303, `/admin?created=${result.order.id}`);
  });

  admin.post('/orders/:id/check', async (req, res) => {
    const order = store.get(req.params.id);
    if (order) {
      if (order.status === 'expired') order.status = 'pending'; // one more look for a late payment
      await refresh(order, baseUrlOf(req), { force: true });
      if (order.status === 'pending' && now() > Date.parse(order.expires_at) + GRACE_MS) {
        order.status = 'expired';
        await store.put(order);
      }
    }
    res.redirect(303, '/admin');
  });

  app.use('/admin', admin);

  app.use((req, res) => res.status(404).json({ error: 'not_found' }));
  app.use((err, req, res, next) => { // eslint-disable-line no-unused-vars
    console.error(err);
    res.status(err.status || 500).json({ error: err.status === 400 ? 'bad_request' : 'server_error' });
  });

  app.locals.sweep = sweep;
  app.locals.problems = problems;
  return app;
}
