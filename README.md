# UPI Gateway SaaS

A self-hosted UPI gateway for platforms that sell payment tools to Indian merchants. Customers pay into the merchant’s configured account. Merchants pay their platform subscription into the administrator’s designated receiving account.

<p align="center">
  <img src="https://img.shields.io/badge/Laravel-12-FF2D20?style=for-the-badge&logo=laravel&logoColor=white" alt="Laravel 12"/>
  <img src="https://img.shields.io/badge/PHP-8.2+-777BB4?style=for-the-badge&logo=php&logoColor=white" alt="PHP 8.2+"/>
  <img src="https://img.shields.io/badge/MySQL-8.0-4479A1?style=for-the-badge&logo=mysql&logoColor=white" alt="MySQL"/>
  <img src="https://img.shields.io/badge/License-MIT-16A34A?style=for-the-badge" alt="MIT License"/>
</p>

[Admin screenshots](#admin-screenshots) · [Quick installation](#quick-installation) · [Live SaaS demo](https://upisaas.appnk.site/demo) · [Subscription billing](#subscription-billing) · [Payment integrations](#supported-payment-integrations) · [Merchant API](#api-reference)

## Admin screenshots

These screens were captured from the running application using sample merchants, payments and plan prices. Select an image to view it at full size.

### Dashboard

The signed-in administrator can see their collections for the last seven days, pending orders and payments awaiting review. The sidebar opens platform-wide tools such as **Merchants**, **All Orders** and **Billing**.

[![Admin dashboard showing collection totals, pending orders and a seven-day chart](screenshots/admin-dashboard.png)](screenshots/admin-dashboard.png)

| Plans | Subscriptions |
| --- | --- |
| [![Plan catalog with monthly and yearly prices, account limits and order quotas](screenshots/admin-plans.png)](screenshots/admin-plans.png) | [![Merchant subscriptions showing plan, status and trial end dates](screenshots/admin-subscriptions.png)](screenshots/admin-subscriptions.png) |
| Set prices and choose which features and limits each plan includes. | Review each merchant’s plan, access status and trial end date. |

### Billing overview

Compare billed and verified amounts, open an invoice or review a merchant’s payment reference.

[![Billing overview with collection totals, a pending verification and the invoice register](screenshots/admin-billing.png)](screenshots/admin-billing.png)

## Quick installation

1. Download and extract the [SaaS repository ZIP](https://github.com/mynkdev-21/UPI-Gateway-saas/archive/refs/heads/main.zip). It includes the production PHP dependencies in `vendor/` and the compiled frontend in `public/build/`.
2. Use PHP 8.2 or newer with the required extensions and create an empty MySQL or MariaDB database. Give the application’s database user permission to create and alter tables.
3. Enable HTTPS and point the site’s document root at Laravel’s `public/` directory. Keep the project root and private storage outside the public web root.
4. Open `/install` and complete the requirements check. The database step asks for a private setup token. Copy the 64 characters before the colon in `storage/installer-setup-token`, or run `php artisan installer:token` from the application directory.
5. Confirm the application URL and licence, test the database connection, run the migrations and create the first administrator. The wizard locks after setup.
6. Configure the scheduler and queue worker for payment checks and webhook delivery. Configure outgoing mail for subscription reminders.

| Guide | Use it for |
| --- | --- |
| [Installation wizard](docs/INSTALLATION.md) | PHP extensions, permissions, setup token and installer troubleshooting |
| [cPanel](docs/CPANEL.md) | Shared hosting, file placement, cron and queue processing |
| [Ubuntu VPS](docs/VPS.md) | Nginx, PHP-FPM, MySQL, TLS and worker setup |

## Live demo

[Open the SaaS admin demo](https://upisaas.appnk.site/demo)

---

## Subscription billing

1. **Configure the platform.** In **Admin → Plans**, set a positive monthly or yearly price for each paid plan. Under **Billing → Payment and tax settings**, enter the seller identity, address, contact email, payment instructions and any applicable tax details. In **UPI Accounts**, the primary administrator chooses an active default receiving account for subscriptions.
2. **Onboard a merchant.** Public signups await administrator approval. When trials are enabled, approval starts a trial on an eligible plan. Merchants can see their access, expiry and usage in **Subscription**, then choose a plan and billing interval in **Billing**.
3. **Verify the payment.** A supported live provider opens gateway checkout. A matching provider-confirmed payment settles the invoice and activates or extends access. With a manual UPI account, the merchant pays, submits the UTR and waits for an administrator to match it against the receiving account’s bank record.
4. **Handle renewals.** Merchants can download invoice PDFs and pay for the next term. The scheduler sends expiry reminders when outgoing mail is configured. Each renewal requires a payment.

[Plan and access rules](docs/SAAS.md) · [Billing operations and reconciliation](docs/BILLING_OPERATIONS.md)

## Merchant and customer screens

| Merchant tools | Customer checkout |
| --- | --- |
| [Homepage](screenshots/1-home.png) · [Platform features](screenshots/2-features.png) | [Payment page](screenshots/6-payment-page.png) |
| [API documentation](screenshots/3-docs.png) | [Payment verification](screenshots/7-verifying-payment.png) |
| [Payment account setup](screenshots/5-add-payment-account.png) | [Successful payment](screenshots/8-payment-success.png) |

## <img src="docs/icons/sparkles.svg" width="18" height="18" alt=""/> Features

### <img src="docs/icons/building.svg" width="18" height="18" alt=""/> Multi-Merchant Management
- Independent merchant accounts.
- Merchant-specific API credentials.
- Individual UPI payment account configuration.
- Centralized administration and monitoring.
- UPI account change protection: adding, deleting, enabling, disabling or re-ordering a UPI account needs a fresh password confirmation (15 minutes by default, `AUTH_ACCOUNT_CHANGE_PASSWORD_TIMEOUT`), is kept in an append-only history and emails a security alert to the merchant and the primary administrator. Administrators see every change under **UPI account changes**.

### <img src="docs/icons/smartphone.svg" width="18" height="18" alt=""/> Dynamic UPI Payments
- Dynamic UPI payment QR generation.
- Unique transaction reference for every order.
- Hosted checkout and payment pages.
- UPI intent integration.

### <img src="docs/icons/refresh.svg" width="18" height="18" alt=""/> Payment Verification
- Paytm for Business verification integration.
- Paytm Payment Gateway integration.
- PhonePe Payment Gateway integration.
- Manual UTR verification and review fallback.

### <img src="docs/icons/scale.svg" width="18" height="18" alt=""/> UPI Account Rotation
- Configure multiple UPI accounts.
- Distribute payment requests across configured accounts for operational load balancing and redundancy.
- Account-level daily limits with automatic rollover to available accounts.
- Strict validation when `payment_account_id` is explicitly requested (never silently falls back to another account).
- Rotation is intended for legitimate load distribution across registered business accounts and must not be used to bypass bank-imposed velocity caps or regulatory limits.

### 🧪 Live & Sandbox Environments
- Separate Live and Sandbox credentials.
- Isolated test and live transactions.
- Sandbox transactions do not represent real payments.

### 🔔 Webhook Notifications
- Timestamped HMAC-SHA256 request signatures (`t=...,v1=...`) with a five-minute default tolerance.
- Separate encrypted Live and Sandbox webhook signing secrets.
- `order.paid` and `order.expired` events, plus supported review and Sandbox events.
- Durable webhook outbox, delivery logs, and queue retry handling.
- At-least-once delivery with event IDs and sequence numbers for merchant-side idempotency and ordering.

### Platform administration

- Approve merchant signups, manage subscription access and review billing records.
- Open **Contact messages** to read enquiries submitted through the public contact form. The public site also includes Privacy Policy and Terms and Conditions pages.

- API key and secret authentication.
- Merchant isolation.
- Transaction monitoring.
- Admin dashboard.
- Payment verification history.
- Installation lock after successful setup.

---

## <img src="docs/icons/architecture.svg" width="18" height="18" alt=""/> System Architecture

```mermaid
flowchart TD
    A[Customer Application] --> B[Merchant Backend]
    B --> C[UPI Gateway API]
    C --> D[Order Creation]
    D --> E[UPI QR / Hosted Checkout]
    E --> F[Customer UPI App]
    F --> G[Merchant UPI Account]
    G --> H[Payment Verification]
    H --> I[Provider Integration]
    I --> J[Order Status Update]
    J --> K[Signed Webhook]
    K --> L[Merchant Backend]
```

### Payment Lifecycle

1. Merchant creates a payment order through the API.
2. Gateway generates a unique order reference and payment URL.
3. Customer scans the QR code or opens a UPI intent.
4. Customer completes the payment using their UPI application.
5. Gateway checks payment status through the configured verification integration.
6. Order status is updated after successful verification.
7. Merchant receives a signed webhook notification.

---

## <img src="docs/icons/settings.svg" width="18" height="18" alt=""/> Technology Stack

<p align="center">
  <img src="https://skillicons.dev/icons?i=laravel,php,mysql,js,tailwind,html,css&theme=light" alt="Technology Stack"/>
</p>

| Component | Technology |
|---|---|
| Backend Framework | Laravel 12 |
| Programming Language | PHP 8.2+ |
| Database | MySQL driver with MySQL 8.x or MariaDB 10.x/11.x (mandatory in production) |
| Frontend | Blade / JavaScript |
| Queue Processing | Laravel Queue |
| API Authentication | API Key & Secret |
| Webhook Security | HMAC-SHA256 |
| Web Server | Nginx / Apache-compatible PHP hosting |
| Build Tools | Composer, Node.js, NPM |

---

## <img src="docs/icons/lock.svg" width="18" height="18" alt=""/> Environment Configuration

For command-line or development deployments, configure the following variables in your `.env` file. The browser installer configures the application during guided installation.

| Variable | Description | Example |
|---|---|---|
| `APP_NAME` | Application name | UPI Gateway |
| `APP_ENV` | Application environment | production |
| `APP_DEBUG` | Debug mode | false |
| `ALLOW_REGISTRATION` | Public merchant signup. New merchants require approval. | true |
| `APP_URL` | Application URL | https://example.com |
| `DB_CONNECTION` | Database driver | mysql |
| `DB_HOST` | Database host | 127.0.0.1 |
| `DB_DATABASE` | Database name | upi_gateway |
| `DB_USERNAME` | Database username | db_user |
| `DB_PASSWORD` | Database password | Strong password |
| `QUEUE_CONNECTION` | Queue driver | database |
| `SESSION_DRIVER` | Session driver | database |
| `SESSION_ENCRYPT` | Encrypt session payloads at rest in database | true |
| `APP_PREVIOUS_KEYS` | Comma-separated previous keys for zero-downtime key rotation | base64:... |

Never commit production credentials or API secrets to GitHub.

### Session Encryption at Rest & Key Management

- **Encrypted Session Payloads (`SESSION_ENCRYPT=true`):** New installations set `SESSION_ENCRYPT=true` in `.env.example`. When enabled, session data written to the database `sessions` table is encrypted with AES-256-CBC using `APP_KEY`. This ensures database administrators, storage backups, or query logs cannot read session attributes, CSRF tokens, or authentication states.
- **Toggling Encryption on Existing Deployments:** Enabling `SESSION_ENCRYPT=true` on an existing deployment where sessions were previously stored in plaintext invalidates active sessions on their next HTTP request. Laravel catches decryption failures gracefully without throwing an HTTP 500 error, clearing the unencrypted session so users simply log in again.
- **Cluster Node Consistency:** If deploying across multiple web servers behind a load balancer, all nodes must share the exact same `APP_KEY` (and `APP_PREVIOUS_KEYS`), otherwise nodes cannot decrypt session cookies or database payloads created by sibling nodes.
- **Zero-Downtime Key Rotation (`APP_PREVIOUS_KEYS`):** When rotating `APP_KEY`, append the previous key to `APP_PREVIOUS_KEYS` in `.env` (comma-separated, e.g. `APP_PREVIOUS_KEYS=base64:oldKey...`). Laravel attempts decryption with the primary `APP_KEY` first, falling back to previous keys. On each request, active sessions are automatically re-encrypted with the new primary key upon write. Once all sessions have expired (after `SESSION_LIFETIME` minutes, default 120), remove the old key from `APP_PREVIOUS_KEYS`.
- **Safe Migration Procedure for Existing Installations:**
  1. Notify active merchants or schedule a maintenance window if you wish to avoid unannounced logouts.
  2. In your server's `.env`, set `SESSION_ENCRYPT=true`.
  3. Clear and recache configuration: `php artisan config:cache`.
  4. Active users will be gracefully redirected to the login screen on their next request; all new sessions will be stored encrypted.

Public `/register` GET and POST requests return 404 while `ALLOW_REGISTRATION=false`, and the login page hides its signup link. An administrator who intentionally wants public signup can set `ALLOW_REGISTRATION=true` in the server's private `.env` file. If configuration is cached, run `php artisan config:cache` afterward using the server's PHP CLI. Set it back to `false` and refresh the cache to close signup. Existing merchant login and administrator merchant controls remain available while signup is closed.

---

## <img src="docs/icons/database.svg" width="18" height="18" alt=""/> MySQL Configuration

MySQL is required for installation and production runtime. SQLite is used only by the automated test suite.

Example MySQL environment configuration for deployments managed through the command line:

```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=upi_gateway
DB_USERNAME=db_user
DB_PASSWORD=your_password
```

---

## Supported payment integrations

| Provider | Integration Type | Verification | Status |
|---|---|---|---|
| Paytm for Business | UPI QR | Auto-polling via status endpoint | Unofficial / Experimental |
| Paytm PG | Hosted Checkout | Merchant-key-signed order status request | Official API |
| PhonePe PG | Hosted Checkout | OAuth-authenticated order status request | Official API |
| Generic UPI ID | UPI QR | Manual UTR submission & review | Available |

**Integration details & security distinction:**

- **Official Paytm PG (`paytm_pg`):** Uses official Paytm Payment Gateway APIs (`secure.paytmpayments.com`), signing checkout and status requests with the configured merchant key.
- **Paytm for Business (`paytm_business`):** An unofficial integration that polls Paytm's legacy web status endpoint (`/merchant-status/getTxnStatus`). It does not verify cryptographic signatures or response checksums, and Paytm provides no SLA or API stability guarantees. Upstream changes by Paytm may degrade or terminate status checks without notice.
- **Feature Flag (`GATEWAY_ENABLE_PAYTM_BUSINESS`):** The unofficial Paytm Business integration is governed by `GATEWAY_ENABLE_PAYTM_BUSINESS` in `.env` (defaults to `true` for backward compatibility). When set to `false`:
  - New Paytm Business accounts and configuration updates are blocked.
  - Existing Paytm Business accounts and encrypted credentials remain securely preserved.
  - Ongoing verification checks return a safe disabled/pending status and will not mark orders as `PAID`.
  - No orders or accounts are silently switched to other providers.
- **Compliance & Account Advisory:** For commercial payment collections, merchants are strongly advised to use registered merchant/current-account VPAs or official Payment Gateway providers (Paytm PG, PhonePe PG). Personal savings-account UPI handles may be subject to bank-policy restrictions, velocity checks, and payment blocks. The gateway does not independently verify VPA ownership or legal account classification (Savings vs. Current).

---

## API reference

All merchant API requests require:

```http
X-Api-Key: key_xxx
X-Api-Secret: sec_xxx
```

### Available Endpoints

| Method | Endpoint | Description |
|---|---|---|
| POST | `/api/v1/orders` | Create payment order |
| GET | `/api/v1/orders/{id}` | Retrieve order status |
| GET | `/api/v1/accounts` | List configured UPI accounts |

Full API documentation is available at `/docs` when the application is running.

Sandbox credentials use the `test_key_...` / `test_sec_...` pair and create internal TEST transactions only. Live and Sandbox credentials, orders, account lists, webhook URLs, and financial totals are isolated.

### Create Payment Order

**Request:**

```bash
curl -X POST https://yourdomain.com/api/v1/orders \
  -H "X-Api-Key: key_xxx" \
  -H "X-Api-Secret: sec_xxx" \
  -H "Content-Type: application/json" \
  -d '{
    "amount": 199,
    "client_order_id": "INV1001"
  }'
```

**Example Response:**

```json
{
  "success": true,
  "data": {
    "order_id": "ORDAB12CD34EF56GH78",
    "client_order_id": "INV1001",
    "amount": "199.00",
    "currency": "INR",
    "status": "pending",
    "environment": "live",
    "test": false,
    "payment_url": "https://yourdomain.com/pay/ORDAB12CD34EF56GH78",
    "upi_intent": "upi://pay?pa=merchant@upi&am=199.00&tr=ORDAB12CD34EF56GH78",
    "expires_at": "2026-01-01T12:15:00+05:30"
  }
}
```

The response is illustrative; actual values depend on the application configuration.

---

## 🔔 Webhook Integration

Merchants can configure their webhook endpoint through:

**Dashboard → API & Webhooks**

Webhook events:

- `order.paid`
- `order.expired`
- `order.under_review`
- `order.failed` (Sandbox)
- `order.pending` (Sandbox)
- `order.timeout` (Sandbox)

Each delivery includes `X-Signature: t=<unix-seconds>,v1=<hex-hmac>`, `X-Event-Id`, and `X-Event`. The HMAC-SHA256 input is the timestamp, a period, and the exact raw request body. Use the separate Live or Sandbox webhook signing secret shown in the dashboard for the corresponding environment. Reject timestamps outside a five-minute window. Only timestamped `X-Signature` is sent and verified; legacy body-only signatures (`X-Signature-Legacy`) are retired and are neither sent nor accepted.

Delivery is **at least once** and may arrive out of order. Store the signed body's `event_id` with a unique constraint and process each event only once. Use `event_sequence` to avoid applying an older order state after a newer one. A valid signature and recent timestamp alone do not prevent duplicate processing.

### PHP Verification Example

```php
$body = file_get_contents('php://input');

$secret = getenv('PAYMENT_WEBHOOK_SECRET'); // Select Live or Sandbox secret for this endpoint.
$header = $_SERVER['HTTP_X_SIGNATURE'] ?? '';
if (!preg_match('/^t=(\d+),v1=([a-f0-9]{64})$/', $header, $matches)
    || abs(time() - (int) $matches[1]) > 300
    || !is_string($secret)
    || $secret === ''
    || !hash_equals(hash_hmac('sha256', $matches[1].'.'.$body, $secret), $matches[2])) {
    http_response_code(401);
    exit;
}

$event = json_decode($body, true);
$eventId = $event['event_id'] ?? null;
// Insert $eventId into a table with a unique constraint before applying effects.
// Treat a duplicate insert as an already processed delivery.

switch ($event['event'] ?? '') {
    case 'order.paid':
        // Process successful payment
        break;

    case 'order.expired':
        // Process expired payment
        break;
}
```

---

## <img src="docs/icons/shield.svg" width="18" height="18" alt=""/> Production Security Checklist

Before accepting production traffic:

- Set `APP_ENV=production` and `APP_DEBUG=false`.
- Use HTTPS and a valid TLS certificate.
- Use a strong, unique administrator password.
- Configure outgoing mail, so merchants and the administrator receive UPI account change alerts.
- Review **Admin → UPI account changes** regularly for UPI IDs nobody expected.
- Keep database credentials and provider secrets private.
- Point the public document root only to Laravel's `public/` directory.
- Never expose `.env`, application source, or private storage files.
- Keep `storage/` and `bootstrap/cache/` writable only as required by the application user. Do not use `777` as a permanent permission setting.
- Keep the installation lock enabled after successful setup.
- Configure database backups and periodically verify that they can be restored.
- Configure queue processing and scheduled tasks as required by the deployment.
- Keep the operating system, PHP, and application dependencies updated.
- Verify webhook signatures and handle duplicate webhook deliveries safely.
- Keep session encryption enabled at rest (`SESSION_ENCRYPT=true`) in production.
- Ensure all cluster nodes share the identical `APP_KEY` and maintain `APP_PREVIOUS_KEYS` during key rotation.

---

## <img src="docs/icons/factory.svg" width="18" height="18" alt=""/> Production Deployment

### Release checklist

Set `APP_ENV=production`, `APP_DEBUG=false`, a generated `APP_KEY`, an HTTPS `APP_URL`, secure session cookies, and separate Live/Sandbox webhook URLs. Do not include `.env`, database files, logs, sessions, or development archives in a release package. Take a database backup before running migrations.

The expiry compatibility migration keeps `orders.expires_at` nullable for forward compatibility. Its rollback intentionally stops with an actionable error when NULL rows exist; it never guesses an expiry or alters payment history. Resolve those rows under an approved data policy, verify them, and then rerun the rollback.

Expired Live orders with supported provider status verification have a configurable **24-hour late-payment recovery window after `expires_at`**. The `orders:check-pending` scheduler executes in independent, bounded dual phases: Phase 1 verifies due pending orders (bounded by `GATEWAY_PENDING_VERIFICATION_BATCH_SIZE`, default 100), and Phase 2 independently recovers due expired orders (bounded by `GATEWAY_LATE_PAYMENT_BATCH_SIZE`, default 100). Both phases use fair round-robin ordering (`last_checked_at ASC NULLS FIRST, id ASC`) and isolated error boundaries, ensuring a large pending backlog or query failures cannot starve late-payment recovery. Distributed command locking (`GATEWAY_SCHEDULER_LOCK_SECONDS=300`) prevents overlapping scheduler executions. Only validated provider success bound to the order's original expiry window can change expired orders to paid. Merchants must handle a signed `order.paid` event even after an earlier `order.expired` event. Manual UTR matching and Sandbox simulations cannot recover Live payments. Beyond the configured window there are no automatic checks; investigate with the bank/provider. See [configuration, provider limitations and recovery behavior](docs/INSTALLATION.md#payments-received-after-expiry).

New order events are persisted transactionally in a [durable webhook outbox](docs/WEBHOOK-OUTBOX.md). The scheduler dispatches up to 100 due events per minute by default. Payloads are immutable and include `event_id`, `event_sequence`, and `occurred_at`; HMAC signing is unchanged. Delivery is at least once and can be out of order: consumers must deduplicate by the signed event ID and prevent older sequences from reverting newer state. Queue outages retain the intent for retry; queued does not mean delivered.

For server configuration, queue worker, scheduler, permissions, and SSL instructions, follow the dedicated [cPanel](docs/CPANEL.md) or [Ubuntu VPS](docs/VPS.md) guide.

---

## <img src="docs/icons/plus.svg" width="18" height="18" alt=""/> Adding a Payment Provider

The platform supports extending payment verification through provider-specific verifier implementations.

### Step 1: Create Verifier

Create:

`app/Services/Verifiers/YourProviderVerifier.php`

```php
class YourProviderVerifier implements Verifier
{
    public function check(Order $order): VerificationResult
    {
        // Call the provider's official API.

        // Return a verified payment result:
        // VerificationResult::paid(
        //     utr: '...',
        //     txnId: '...'
        // );

        // Or return a pending result:
        // VerificationResult::pending();
    }
}
```

### Step 2: Register Provider

Register the provider in `PaymentAccount::PROVIDERS`:

```php
'your_provider' => [
    'label'    => 'Your Provider',
    'verifier' => YourProviderVerifier::class,
    'hosted'   => false,
],
```

Use the provider's official API documentation and authentication requirements when implementing a new integration.

---

## 🧪 Running Tests

In a development checkout, install the development dependencies and run the application test suite.

```bash
composer install
composer run test
```

---

## <img src="docs/icons/folder.svg" width="18" height="18" alt=""/> Project Structure

```text
upi-gateway/
│
├── app/
│   ├── Http/
│   ├── Models/
│   ├── Services/
│   │   └── Verifiers/
│   └── Jobs/
│
├── bootstrap/
├── config/
├── database/
├── docs/
│   └── images/
│       └── installation/
├── public/
├── resources/
│   ├── views/
│   ├── css/
│   └── js/
├── routes/
├── screenshots/
├── storage/
├── tests/
├── .env.example
├── artisan
├── composer.json
└── package.json
```

---

## Free installation support

Need help? We provide free installation guidance for UPI Gateway users.

- **[WhatsApp Installation Support](https://wa.me/916388401024)**
- **[Open a GitHub issue](https://github.com/mynkdev-21/UPI-Gateway-saas/issues)**

When asking for help, share your hosting provider, PHP version, deployment type (main domain, subdomain, or subdirectory), and a screenshot of the error.

**Never share hosting/SSH passwords, database passwords, API secrets, or your `.env` file.**

---

## ❤️ Support My Work

If you find my projects useful, enjoy using my work, or appreciate the time and effort behind these open-source contributions, consider supporting me with a small donation.

Your support, no matter how small, motivates me to keep building, maintaining, and improving open-source projects and creating more useful tools for the developer community.

Every contribution is genuinely appreciated. Thank you for being part of this journey!

<p align="center">
  <img src="./screenshots/donation_upi_qr.jpeg" width="200" alt="UPI Donation QR Code"/>
</p>

<p align="center">
  <strong>UPI ID</strong> <code>6388401024@digikhata</code>
</p>


<p align="center">
  <sub>Scan the QR code with your preferred UPI app.</sub>
</p>

**Thank you for supporting independent developers and open source!** 🙌

---

## <img src="docs/icons/file.svg" width="18" height="18" alt=""/> License

Distributed under the MIT License.

See the [license text](LICENSE) for details.

---

## <img src="docs/icons/mail.svg" width="18" height="18" alt=""/> Contact & Connect

Have a question, collaboration idea, business inquiry, or technical discussion? Feel free to get in touch.

<p align="center">
  <a href="mailto:mayanksingh3132@gmail.com">
    <img src="https://img.shields.io/badge/Email-Contact_Me-EA4335?style=for-the-badge&logo=gmail&logoColor=white" alt="Email"/>
  </a>
  <a href="https://linkedin.com/in/mynk-dev">
    <img src="https://img.shields.io/badge/LinkedIn-Connect-0A66C2?style=for-the-badge&logo=linkedin&logoColor=white" alt="LinkedIn"/>
  </a>
  <a href="https://t.me/mayankdeveloper">
    <img src="https://img.shields.io/badge/Telegram-Message-26A5E4?style=for-the-badge&logo=telegram&logoColor=white" alt="Telegram"/>
  </a>
  <a href="https://github.com/mynkdev-21">
    <img src="https://img.shields.io/badge/GitHub-Follow-181717?style=for-the-badge&logo=github&logoColor=white" alt="GitHub"/>
  </a>
</p>

### <img src="docs/icons/globe.svg" width="18" height="18" alt=""/> Professional Links

| Platform | Details |
|---|---|
| <img src="docs/icons/mail.svg" width="18" height="18" alt=""/> Email | mayanksingh3132@gmail.com |
| <img src="docs/icons/globe.svg" width="18" height="18" alt=""/> Portfolio | [mayankdeveloper.site](https://mayankdeveloper.site) |
| <img src="docs/icons/briefcase.svg" width="18" height="18" alt=""/> LinkedIn | [linkedin.com/in/mynk-dev](https://linkedin.com/in/mynk-dev) |
| <img src="docs/icons/building.svg" width="18" height="18" alt=""/> Company | [amtechinfo.online](https://amtechinfo.online) |
| <img src="docs/icons/plane.svg" width="18" height="18" alt=""/> Telegram | [@mayankdeveloper](https://t.me/mayankdeveloper) |
| <img src="docs/icons/github.svg" width="18" height="18" alt=""/> GitHub | [@mynkdev-21](https://github.com/mynkdev-21) |

---

<p align="center">
  <b>Have an idea? Let's build something great together.</b>
  <br/>
  <sub>Mayank Singh · Full Stack Developer · Founder @ AmTech INFO</sub>
</p>

<p align="center">
  <b>Built with <img src="docs/icons/heart.svg" width="18" height="18" alt=""/> for Indian merchants.</b>
</p>
