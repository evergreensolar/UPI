<?php

use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\BillingAdminController;
use App\Http\Controllers\Admin\SaasController;
use App\Http\Controllers\Admin\SystemHealthController;
use App\Http\Controllers\Admin\TransactionDebuggerController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\ChangePasswordController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\ConfirmPasswordController;
use App\Http\Controllers\ContactMessageController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InstallController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\PaymentAccountController;
use App\Http\Controllers\PublicStorageController;
use App\Http\Controllers\SandboxCheckoutController;
use App\Http\Controllers\SettingsController;
use App\Http\Middleware\RedirectIfInstalled;
use App\Models\Plan;
use App\Support\DeploymentUrl;
use App\Support\InstallationManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

// Public diagnostic metadata only; POST proves a session-bound CSRF round trip.
Route::get('/__upi_deployment_check', function (Request $request, InstallationManager $installer) {
    $probe = bin2hex(random_bytes(16));
    $diagnosticToken = bin2hex(random_bytes(16));
    $request->session()->put('deployment.probe', $probe);
    $request->session()->put('deployment.diagnostic', $diagnosticToken);

    $isInstalled = $installer->isInstalled();
    $basePath = $isInstalled
        ? rtrim((string) parse_url(config('app.url'), PHP_URL_PATH), '/')
        : DeploymentUrl::basePath($request->server->all());

    return response()->json([
        'application' => 'upi-gateway', 'routing' => true, 'runtime' => 'laravel',
        'base_path' => $basePath,
        'cookie_path' => config('session.path'), 'csrf_token' => csrf_token(), 'probe' => $probe, 'diagnostic_token' => $diagnosticToken,
        'secure' => $request->isSecure(),
        'php_fpm' => PHP_SAPI === 'fpm-fcgi',
        'php_handler' => $installer->detectPhpHandler($request->server('PHP_SAPI') ?: $request->server('HTTP_PHP_SAPI')),
        'login_url' => route('login'), 'dashboard_url' => route('dashboard'), 'installed' => $isInstalled,
    ])->header('Cache-Control', 'no-store');
});
Route::post('/__upi_deployment_check', function (Request $request, InstallationManager $installer) {
    if ($request->boolean('diagnostic_report')) {
        if ($installer->isInstalled()) {
            abort(403, 'Application is already installed.');
        }

        abort_unless(is_string($request->input('diagnostic_token'))
            && hash_equals((string) $request->session()->pull('deployment.diagnostic'), $request->input('diagnostic_token')), 403);
        $data = $request->validate([
            'stage' => ['required', 'string', 'max:40', 'regex:/^[a-z_]+$/'],
            'message' => ['required', 'string', 'max:500'],
        ]);
        $sanitizedMessage = preg_replace('/(?:\x1b\[[0-9;]*[a-zA-Z]|[\x00-\x1f\x7f])/', ' ', $data['message']);
        $sanitizedMessage = trim(preg_replace('/\s+/', ' ', (string) $sanitizedMessage));
        Log::warning('Installer browser readiness check failed', [
            'stage' => $data['stage'],
            'message' => mb_substr($sanitizedMessage, 0, 500),
            'url_prefix' => rtrim((string) parse_url(config('app.url'), PHP_URL_PATH), '/'),
        ]);

        return response()->json(['logged' => true])->header('Cache-Control', 'no-store');
    }

    abort_unless(is_string($request->input('probe')) && hash_equals((string) $request->session()->pull('deployment.probe'), $request->input('probe')), 403);

    return response()->json(['session' => true, 'csrf' => true])->header('Cache-Control', 'no-store');
});

// ── Installer ─────────────────────────────────────────────────────────────────
Route::any('/install.php', function () {
    http_response_code(200);
    $GLOBALS['__installer_location'] = null;
    @header_remove();
    ob_start();
    try {
        require base_path('install.php');
    } finally {
        $content = (string) ob_get_clean();
    }
    $code = http_response_code() ?: 200;
    if (! empty($GLOBALS['__installer_location'])) {
        return redirect($GLOBALS['__installer_location'], $code === 200 ? 302 : $code);
    }
    $response = response($content, $code);
    foreach (headers_list() as $header) {
        if (str_contains($header, ': ')) {
            [$name, $value] = explode(': ', $header, 2);
            if (in_array(strtolower($name), ['location', 'content-type', 'cache-control'], true)) {
                $response->header($name, $value);
            }
        }
    }
    @header_remove();

    return $response;
})->name('install.php');

Route::middleware(RedirectIfInstalled::class)->prefix('install')->name('install.')->group(function () {
    Route::get('/', [InstallController::class, 'index'])->name('index');
    Route::post('/recheck', [InstallController::class, 'recheck'])->name('recheck');
    Route::get('/database', [InstallController::class, 'database'])->name('database');
    Route::post('/database', [InstallController::class, 'databaseSave'])->name('database.save');
    Route::get('/migrate', [InstallController::class, 'migrate'])->name('migrate');
    Route::post('/migrate', [InstallController::class, 'migrateRun'])->name('migrate.run');
    Route::get('/admin', [InstallController::class, 'admin'])->name('admin');
    Route::post('/admin', [InstallController::class, 'adminSave'])->name('admin.save');
    Route::get('/done', [InstallController::class, 'done'])->name('done');
});

Route::get('/', function () {
    $plans = Plan::catalogue()->get();

    return view('welcome', ['plans' => $plans, 'trialPlan' => $plans->firstWhere('trial_eligible', true)]);
})->name('home');
Route::view('/docs', 'docs')->name('docs');
Route::view('/privacy-policy', 'info.privacy')->name('privacy');
Route::view('/terms-and-conditions', 'info.terms')->name('terms');
Route::view('/contact', 'info.contact')->name('contact');
Route::post('/contact', [ContactMessageController::class, 'store'])
    ->middleware('throttle:5,10,contact-send:')->name('contact.store');
Route::get('/storage/{path}', PublicStorageController::class)->where('path', '.*')->name('storage.public');

// ── Public checkout pages ─────────────────────────────────────────────────────
Route::get('/pay/{order}', [CheckoutController::class, 'show'])->name('pay.show');
Route::get('/pay/{order}/status', [CheckoutController::class, 'status'])->middleware('throttle:40,1')->name('pay.status');
Route::post('/pay/{order}/start', [CheckoutController::class, 'start'])->middleware('throttle:20,1')->name('pay.start');
Route::match(['get', 'post'], '/pay/{order}/return', [CheckoutController::class, 'return'])->middleware('throttle:30,1')->name('pay.return');
Route::post('/pay/{order}/utr', [CheckoutController::class, 'submitUtr'])->middleware('throttle:10,1')->name('pay.utr');
Route::get('/pay/{order}/qr.svg', [CheckoutController::class, 'qr'])->name('pay.qr');

Route::get('/sandbox/pay/{order}', [SandboxCheckoutController::class, 'show'])
    ->middleware('throttle:60,1')->name('sandbox.pay.show');
Route::post('/sandbox/pay/{order}/simulate', [SandboxCheckoutController::class, 'simulate'])
    ->middleware('throttle:20,1')->name('sandbox.pay.simulate');

// ── Guest auth ────────────────────────────────────────────────────────────────
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
    Route::get('/forgot-password', [PasswordResetController::class, 'requestForm'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'sendLink'])->middleware('throttle:5,1')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'resetForm'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:10,1')->name('password.update');
});

// ── Password confirmation (requires auth, no active check — even disabled accounts
//    should be able to confirm before being bounced by EnsureActive) ────────────
Route::middleware('auth')->group(function () {
    Route::get('/confirm-password', [ConfirmPasswordController::class, 'show'])->name('password.confirm');
    Route::post('/confirm-password', [ConfirmPasswordController::class, 'confirm']);
});

// ── Authenticated routes ──────────────────────────────────────────────────────
Route::middleware(['auth', 'active'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::get('/billing', [BillingController::class, 'index'])->name('billing.index');
    Route::post('/billing/invoices', [BillingController::class, 'requestInvoice'])->name('billing.invoices.request');
    Route::get('/billing/invoices/{invoice}', [BillingController::class, 'show'])->name('billing.show');
    Route::post('/billing/invoices/{invoice}/checkout', [BillingController::class, 'checkout'])->name('billing.checkout');
    Route::get('/billing/invoices/{invoice}/pdf', [BillingController::class, 'pdf'])->name('billing.pdf');
    Route::post('/billing/invoices/{invoice}/payments', [BillingController::class, 'submit'])->name('billing.payments.submit');
    Route::post('/billing/payments/{payment}/cancel', [BillingController::class, 'cancel'])->name('billing.payments.cancel');
    Route::get('/billing/payments/{payment}/receipt', [BillingController::class, 'receipt'])->name('billing.payments.receipt');
    Route::get('/subscription', [DashboardController::class, 'subscription'])->name('subscription');

    Route::get('/accounts', [PaymentAccountController::class, 'index'])->name('accounts.index');
    // Read-only: asks Paytm about the account's latest order and shows the answer.
    Route::post('/accounts/{account}/paytm-check', [PaymentAccountController::class, 'paytmCheck'])
        ->middleware('throttle:10,1')->name('accounts.paytm-check')->can('update', 'account');
    // Every change to where customer payments go needs a recent password
    // confirmation, is recorded in the account history and sends an alert.
    Route::middleware('account.password')->group(function () {
        Route::get('/accounts/create', [PaymentAccountController::class, 'create'])->name('accounts.create');
        Route::post('/accounts', [PaymentAccountController::class, 'store'])->name('accounts.store');
        // Scope account bindings to the authenticated user so Merchant B cannot
        // reach Merchant A's accounts even if they guess the numeric ID.
        Route::post('/accounts/{account}/merchant-key', [PaymentAccountController::class, 'updateMerchantKey'])->name('accounts.merchant-key')->can('update', 'account');
        Route::post('/accounts/{account}/limit', [PaymentAccountController::class, 'updateLimit'])->name('accounts.limit')->can('update', 'account');
        Route::post('/accounts/{account}/toggle', [PaymentAccountController::class, 'toggle'])->name('accounts.toggle')->can('update', 'account');
        Route::post('/accounts/{account}/default', [PaymentAccountController::class, 'makeDefault'])->name('accounts.default')->can('update', 'account');
        Route::delete('/accounts/{account}', [PaymentAccountController::class, 'destroy'])->name('accounts.destroy')->can('delete', 'account');
    });

    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
    Route::get('/orders/create', [OrderController::class, 'create'])->name('orders.create');
    Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
    Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
    Route::post('/orders/{order}/recheck', [OrderController::class, 'recheck'])->name('orders.recheck');
    Route::post('/orders/{order}/approve-utr', [OrderController::class, 'approveUtr'])->name('orders.approve-utr');
    Route::post('/orders/{order}/reject-utr', [OrderController::class, 'rejectUtr'])->name('orders.reject-utr');
    Route::post('/orders/{order}/mark-paid', [OrderController::class, 'markPaid'])->name('orders.mark-paid');

    Route::get('/settings', [SettingsController::class, 'index'])->name('settings');
    Route::post('/settings/profile', [SettingsController::class, 'updateProfile'])->name('settings.profile');
    Route::post('/settings/webhook', [SettingsController::class, 'updateWebhook'])->name('settings.webhook');
    Route::post('/settings/sandbox/webhook', [SettingsController::class, 'updateSandboxWebhook'])->name('settings.sandbox.webhook');
    Route::post('/settings/sandbox/regenerate-keys', [SettingsController::class, 'regenerateSandboxKeys'])->name('settings.sandbox.regenerate');
    Route::post('/settings/sandbox/revoke-keys', [SettingsController::class, 'revokeSandboxKeys'])->name('settings.sandbox.revoke');
    Route::post('/settings/rotation', [SettingsController::class, 'updateRotation'])->name('settings.rotation');
    Route::post('/settings/redirect-domains', [SettingsController::class, 'updateRedirectDomains'])->name('settings.redirect-domains');
    Route::post('/settings/regenerate-keys', [SettingsController::class, 'regenerateKeys'])->name('settings.regenerate');
    Route::post('/settings/regenerate-webhook-secret', [SettingsController::class, 'regenerateWebhookSecret'])->name('settings.regenerate-webhook-secret');
    Route::post('/settings/sandbox/regenerate-webhook-secret', [SettingsController::class, 'regenerateSandboxWebhookSecret'])->name('settings.sandbox.regenerate-webhook-secret');

    // Password change — uses Auth::logoutOtherDevices to sign out other sessions.
    Route::get('/settings/password', [ChangePasswordController::class, 'show'])->name('password.change.show');
    Route::put('/settings/password', [ChangePasswordController::class, 'update'])->name('password.change');

    // Admin routes — require password re-confirmation within the last 15 minutes.
    Route::prefix('admin')->name('admin.')->middleware(['admin', 'password.confirm:,900'])->group(function () {
        Route::get('/contact-messages', [ContactMessageController::class, 'index'])->name('contact-messages');
        Route::get('/account-changes', [AdminController::class, 'accountEvents'])->name('account-events');
        Route::get('/system-health', SystemHealthController::class)->name('system-health');
        Route::get('/billing', [BillingAdminController::class, 'index'])->name('billing.index');
        Route::get('/billing/settings', [BillingAdminController::class, 'settings'])->name('billing.settings');
        Route::post('/billing/settings', [BillingAdminController::class, 'saveSettings'])->name('billing.settings.save');
        Route::get('/billing/invoices/{invoice}', [BillingAdminController::class, 'show'])->name('billing.show');
        Route::get('/billing/invoices/{invoice}/pdf', [BillingAdminController::class, 'pdf'])->name('billing.pdf');
        Route::post('/billing/invoices/{invoice}/reconcile', [BillingAdminController::class, 'reconcile'])->name('billing.reconcile');
        Route::post('/billing/invoices/{invoice}/credit', [BillingAdminController::class, 'credit'])->name('billing.credit');
        Route::post('/billing/credit-notes/{creditNote}/verify-refund', [BillingAdminController::class, 'verifyRefund'])->name('billing.refunds.verify');
        Route::post('/billing/invoices/{invoice}/cancel', [BillingAdminController::class, 'cancelInvoice'])->name('billing.cancel');
        Route::post('/billing/payments/{payment}/approve', [BillingAdminController::class, 'approve'])->name('billing.payments.approve');
        Route::post('/billing/payments/{payment}/reject', [BillingAdminController::class, 'reject'])->name('billing.payments.reject');
        Route::get('/billing/payments/{payment}/receipt', [BillingAdminController::class, 'receipt'])->name('billing.payments.receipt');
        Route::get('/plans', [SaasController::class, 'plans'])->name('saas.plans');
        Route::post('/plans', [SaasController::class, 'savePlan'])->name('saas.plans.store');
        Route::post('/plans/{plan}', [SaasController::class, 'savePlan'])->name('saas.plans.update');
        Route::post('/plans/{plan}/toggle', [SaasController::class, 'togglePlan'])->name('saas.plans.toggle');
        Route::get('/subscriptions', [SaasController::class, 'subscriptions'])->name('saas.subscriptions');
        Route::get('/subscriptions/{merchant}', [SaasController::class, 'subscription'])->name('saas.subscription');
        Route::post('/subscriptions/{merchant}', [SaasController::class, 'changeSubscription'])->name('saas.subscription.change');
        Route::get('/merchants', [AdminController::class, 'merchants'])->name('merchants');
        Route::get('/merchants/create', [AdminController::class, 'createMerchant'])->name('merchants.create');
        Route::prefix('merchants/{merchant}')->name('merchants.')->scopeBindings()->group(function () {
            Route::get('/dashboard', DashboardController::class)->name('dashboard');
            Route::get('/subscription', [DashboardController::class, 'subscription'])->name('subscription');
            Route::get('/orders', [OrderController::class, 'index'])->name('orders');
            Route::get('/orders/{order}', [AdminController::class, 'showMerchantOrder'])->name('orders.show');
        });
        Route::post('/merchants', [AdminController::class, 'storeMerchant'])->name('merchants.store');
        Route::post('/merchants/{user}/toggle', [AdminController::class, 'toggleMerchant'])->name('merchants.toggle');
        Route::post('/merchants/{user}/access', [AdminController::class, 'updateMerchantAccess'])->name('merchants.access');
        Route::post('/merchants/{user}/approve', [AdminController::class, 'approveMerchant'])->name('merchants.approve');
        Route::post('/merchants/{user}/reject', [AdminController::class, 'rejectMerchant'])->name('merchants.reject');
        Route::get('/orders', [AdminController::class, 'orders'])->name('orders');
        Route::get('/orders/{order}', [AdminController::class, 'showOrder'])->name('order.show');
        Route::post('/orders/{order}/manual-payment-override', [AdminController::class, 'manualPaymentOverride'])
            ->can('manual-payment-override')->name('orders.manual-payment-override');
        Route::get('/transaction-debugger', [TransactionDebuggerController::class, 'index'])->name('transactions.index');
        Route::get('/transaction-debugger/{order}', [TransactionDebuggerController::class, 'show'])->name('transactions.show');
    });
});
