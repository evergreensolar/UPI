# UPI Gateway (Node.js, personal)

A small, personal UPI payment gateway built on **Paytm for Business**:

- Every payment gets its **own QR** with your UPI ID, the **exact amount** and a **unique order ID**.
- The customer pays from any UPI app (GPay, PhonePe, Paytm, BHIM…).
- The server asks Paytm (with your **MID**) whether that order was paid and marks it **Paid automatically**.
  It counts a payment only when the order ID, the exact amount and the currency all match.
- Money goes straight from the customer to the bank account linked to your Paytm for Business. This app never holds money.
- Admin page to create payment links, an API for your website, and a signed webhook when a payment is confirmed.

> Paytm's status check used here is not an official public API, so Paytm could change it. Test with ₹1 after setup and now and then.
> Paytm also refuses some servers outside India ("Access Denied"). Host the app on a server in India.

## Deploy on Hostinger (Node.js Web App)

1. **Websites → Add website → Node.js Web App** (or open your existing one) and connect this GitHub repo, **branch `node`**.
2. Build settings: framework **Express** (or "Other"), Node.js **22**, entry file **`server.js`**, start command `npm start`. No output directory is needed.
3. **Environment variables** — add only these (delete any old Laravel variables):

   | Name | Value |
   |---|---|
   | `UPI_ID` | your Paytm for Business UPI ID, e.g. `paytmqr…@ptys` |
   | `PAYEE_NAME` | the name customers see, e.g. `EVERGREEN SOLAR` |
   | `PAYTM_MID` | your Paytm for Business MID |
   | `ADMIN_PASSWORD` | a strong password (10+ characters) |
   | `API_KEY` | a long random secret (24+ characters) |
   | `PUBLIC_URL` | optional, e.g. `https://pay.yourdomain.com` |
   | `WEBHOOK_URL`, `WEBHOOK_SECRET` | optional, see below |

4. Deploy. Open `https://your-site/admin`, log in with username **`admin`** and your `ADMIN_PASSWORD`.
5. Create a ₹1 link, pay it from another phone, and check it turns **paid** by itself.

If a setting is missing, the site shows which one to add.

## API

Send your key as `Authorization: Bearer <API_KEY>`.

**Create a payment**

```bash
curl -X POST https://your-site/api/orders \
  -H "Authorization: Bearer $API_KEY" -H "Content-Type: application/json" \
  -d '{"amount":"499","note":"Invoice 101","client_order_id":"inv-101","redirect_url":"https://your-shop/thanks"}'
```

Returns `id`, `status` (`pending`), `pay_url` (send the customer here), `upi_link`, `qr_image` (PNG data URL) and `expires_at`.
`amount` is ₹1–₹1,00,000. `note`, `client_order_id` and `redirect_url` (https only) are optional.

**Check a payment**: `GET /api/orders/{id}` → `status` is `pending`, `paid` or `expired`, plus `utr` once paid.

**List payments**: `GET /api/orders?limit=50`

## Webhook

When a payment is confirmed, the app POSTs `{"event":"order.paid","order":{…}}` to `WEBHOOK_URL`
(retries a few times). Header `X-Signature: t=<unix time>,v1=<hex>` where
`v1 = HMAC-SHA256(WEBHOOK_SECRET, "<t>.<raw body>")`. Check it before trusting the webhook,
or simply call `GET /api/orders/{id}` to confirm.

## How long a QR stays valid

15 minutes by default (`ORDER_EXPIRY_MINUTES`, 2–60). The app keeps checking for 10 more minutes in case
someone paid at the last second; after that the order is `expired`. "Check now" on the admin page looks again.

## Data

Orders are saved in `data/orders.json` (or `DATA_DIR`). A fresh redeploy on some hosts can clear this folder,
so treat your webhook / your own database as the long-term record.

## Run locally

```bash
cp .env.example .env   # fill it in
npm install
npm start              # http://localhost:3000/admin
npm test
```
