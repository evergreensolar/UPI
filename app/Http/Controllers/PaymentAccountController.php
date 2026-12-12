<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountEvent;
use App\Models\User;
use App\Services\MerchantEntitlements;
use App\Services\OrderService;
use App\Services\PaymentAccountAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class PaymentAccountController extends Controller
{
    public function index(Request $request)
    {
        return view('accounts.index', [
            'accounts' => $request->user()->paymentAccounts()->withCount('orders')->withUsageToday()->oldest()->get(),
            'rotation' => $request->user()->rotation_mode,
            'events' => PaymentAccountEvent::where('user_id', $request->user()->id)->latest('id')->limit(10)->get(),
        ]);
    }

    public function create()
    {
        $providers = PaymentAccount::PROVIDERS;
        if (! (bool) config('gateway.enable_paytm_business', true)) {
            unset($providers['paytm_business']);
        }

        return view('accounts.create', ['providers' => $providers]);
    }

    public function store(Request $request)
    {
        $provider = $request->input('provider');
        if ($provider === 'paytm_business' && ! (bool) config('gateway.enable_paytm_business', true)) {
            throw ValidationException::withMessages([
                'provider' => 'Paytm for Business integration is disabled by platform policy.',
            ]);
        }

        $hosted = PaymentAccount::PROVIDERS[$provider]['hosted'] ?? false;

        $data = $request->validate([
            'provider' => ['required', Rule::in(array_keys(PaymentAccount::PROVIDERS))],
            'label' => ['required', 'string', 'max:60'],
            // PG accounts have no UPI ID of their own; customers pay on the PG's checkout.
            'upi_id' => [Rule::requiredIf(! $hosted), 'nullable', 'string', 'max:100', 'regex:/^[a-zA-Z0-9.\-_]{2,256}@[a-zA-Z]{2,64}$/'],
            'payee_name' => ['required', 'string', 'max:60'],
            'daily_limit' => ['nullable', 'numeric', 'min:1', 'max:10000000'],
            'mid' => ['required_if:provider,paytm_business,paytm_pg', 'nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9]+$/'],
            'merchant_key' => ['required_if:provider,paytm_pg', 'nullable', 'string', 'max:100'],
            'website_name' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_]+$/'],
            'client_id' => ['required_if:provider,phonepe_pg', 'nullable', 'string', 'max:150'],
            'client_secret' => ['required_if:provider,phonepe_pg', 'nullable', 'string', 'max:200'],
            'client_version' => ['required_if:provider,phonepe_pg', 'nullable', 'string', 'max:10'],
            'environment' => [Rule::requiredIf($hosted), 'nullable', Rule::in(['sandbox', 'production'])],
        ], [
            'upi_id.regex' => 'Enter a valid UPI ID, e.g. yourname@paytm.',
            'upi_id.required' => 'UPI ID is required for this account type.',
            'mid.required_if' => 'Paytm MID is required.',
            'merchant_key.required_if' => 'Paytm Merchant Key is required.',
            'client_id.required_if' => 'PhonePe Client ID is required.',
            'client_secret.required_if' => 'PhonePe Client Secret is required.',
            'client_version.required_if' => 'PhonePe Client Version is required.',
        ]);

        $credentials = match ($data['provider']) {
            'paytm_business' => array_filter(['mid' => $data['mid'], 'merchant_key' => $data['merchant_key'] ?? null]),
            'paytm_pg' => [
                'mid' => $data['mid'],
                'merchant_key' => $data['merchant_key'],
                'website_name' => ($data['website_name'] ?? null) ?: ($data['environment'] === 'production' ? 'DEFAULT' : 'WEBSTAGING'),
                'environment' => $data['environment'],
            ],
            'phonepe_pg' => [
                'client_id' => $data['client_id'],
                'client_secret' => $data['client_secret'],
                'client_version' => $data['client_version'],
                'environment' => $data['environment'],
            ],
            default => null,
        };

        $user = $request->user();
        DB::transaction(function () use ($request, $user, $data, $credentials, $hosted) {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            app(MerchantEntitlements::class)->assertCanAddAccount($user);
            $account = $user->paymentAccounts()->create([
                'provider' => $data['provider'],
                'label' => $data['label'],
                'upi_id' => $hosted ? null : $data['upi_id'],
                'payee_name' => $data['payee_name'],
                'credentials' => $credentials,
                'is_default' => ! $user->paymentAccounts()->exists(),
                'daily_limit' => $data['daily_limit'] ?? null,
            ]);
            app(MerchantEntitlements::class)->record($user, 'payment_accounts', 'account', (string) $account->id);
            app(PaymentAccountAudit::class)->record($account, 'account_added', $request, ['is_default' => (bool) $account->is_default]);
        });

        return redirect()->route('accounts.index')->with('status', 'UPI account added.');
    }

    public function updateLimit(Request $request, PaymentAccount $account)
    {
        $this->authorizeOwner($request, $account);

        $data = $request->validate(['daily_limit' => ['nullable', 'numeric', 'min:1', 'max:10000000']]);
        DB::transaction(function () use ($request, $account, $data) {
            $before = $account->daily_limit;
            $account->update(['daily_limit' => $data['daily_limit'] ?? null]);
            app(PaymentAccountAudit::class)->record($account, 'daily_limit_changed', $request, [
                'from' => $before === null ? null : (string) $before,
                'to' => $account->daily_limit === null ? null : (string) $account->daily_limit,
            ]);
        });

        return back()->with('status', $account->daily_limit === null
            ? "{$account->label}: daily limit removed."
            : "{$account->label}: daily limit set to ₹".number_format((float) $account->daily_limit).'.');
    }

    public function toggle(Request $request, PaymentAccount $account)
    {
        $this->authorizeOwner($request, $account);
        DB::transaction(function () use ($request, $account) {
            $merchant = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $account = PaymentAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            if (! $account->is_active) {
                app(MerchantEntitlements::class)->assertCanAddAccount($merchant);
            }
            $account->update(['is_active' => ! $account->is_active]);
            app(PaymentAccountAudit::class)->record($account, $account->is_active ? 'account_enabled' : 'account_disabled', $request);
        });
        $account->refresh();

        return back()->with('status', $account->is_active ? 'Account enabled.' : 'Account disabled.');
    }

    public function makeDefault(Request $request, PaymentAccount $account)
    {
        $this->authorizeOwner($request, $account);

        DB::transaction(function () use ($request, $account) {
            $previous = $request->user()->paymentAccounts()->where('is_default', true)->whereKeyNot($account->id)->first();
            $request->user()->paymentAccounts()->update(['is_default' => false]);
            $account->update(['is_default' => true]);
            app(PaymentAccountAudit::class)->record($account, 'default_changed', $request, array_filter([
                'previous_default' => $previous ? trim($previous->label.' · '.($previous->upi_id ?? $previous->providerLabel())) : null,
            ]));
        });

        return back()->with('status', 'Default account updated.');
    }

    public function destroy(Request $request, PaymentAccount $account)
    {
        $this->authorizeOwner($request, $account);

        if ($account->manualInvoices()->exists()) {
            return back()->withErrors(['account' => 'This account has subscription invoices. Disable it instead of deleting.']);
        }
        if ($account->orders()->exists()) {
            return back()->withErrors(['account' => 'This account has orders. Disable it instead of deleting.']);
        }

        DB::transaction(function () use ($request, $account) {
            app(PaymentAccountAudit::class)->record($account, 'account_deleted', $request);
            $account->delete();
        });

        return back()->with('status', 'Account deleted.');
    }

    /**
     * Asks Paytm about this account's latest order straight from the server and
     * shows the answer, so the merchant can see why a payment was not confirmed.
     * If everything matches, it runs the normal check so the order is marked paid.
     */
    public function paytmCheck(Request $request, PaymentAccount $account)
    {
        $this->authorizeOwner($request, $account);
        abort_unless($account->provider === 'paytm_business', 404);

        $order = $account->orders()->where('environment', Order::LIVE)->latest('id')->first();
        if (! $order) {
            return back()->with('paytm_check', ['title' => 'No payments yet', 'lines' => ['Create a payment for this account first, pay it, then press the button again.']]);
        }

        $lines = ["Order {$order->order_no}: ₹".number_format((float) $order->amount, 2).", status {$order->status}."];
        $title = 'Paytm check';

        if ($account->credential('merchant_key')) {
            $lines[] = 'Using Paytm\'s official status API (Merchant Key saved).';
            try {
                $result = $account->verifier()->check($order);
                if (! $result->paid) {
                    $raw = $result->raw;
                    $lines[] = 'Paytm says: '.mb_substr(strip_tags((string) ($raw['STATUS'] ?? $raw['error'] ?? 'not paid')), 0, 60)
                        .(isset($raw['RESPMSG']) ? ' – '.mb_substr(strip_tags((string) $raw['RESPMSG']), 0, 120) : '')
                        .(isset($raw['RESPCODE']) ? ' (code '.mb_substr((string) $raw['RESPCODE'], 0, 10).')' : '');
                    if (($raw['RESPCODE'] ?? null) === '501' || ($raw['RESPCODE'] ?? null) === '2005') {
                        $lines[] = 'This usually means the Merchant Key or MID is wrong. Copy both again from the Paytm dashboard (Developer settings → API keys, Production).';
                    }

                    return back()->with('paytm_check', compact('title', 'lines'));
                }
                $order = app(OrderService::class)->check($order, true);
                $lines[] = $order->status === Order::PAID
                    ? 'Confirmed: the order is now marked paid.'
                    : "Paytm confirms the payment, but the order is still {$order->status}. Press the button again in a minute.";
            } catch (Throwable $e) {
                report($e);
                $lines[] = 'The check failed with an error ('.class_basename($e).'). Details are in storage/logs/laravel.log.';
            }

            return back()->with('paytm_check', compact('title', 'lines'));
        }

        try {
            $response = Http::timeout(15)->acceptJson()->get(config('gateway.paytm_status_url'), [
                'JsonData' => json_encode(['MID' => $account->credential('mid'), 'ORDERID' => $order->order_no]),
            ]);
            $data = $response->json();
        } catch (Throwable) {
            return back()->with('paytm_check', ['title' => 'Could not reach Paytm', 'lines' => array_merge($lines, [
                'Your server could not connect to Paytm (timeout or connection error). Try again in a minute; if it keeps failing, ask Hostinger support whether outgoing HTTPS to securegw.paytm.in is allowed.',
            ])]);
        }

        if (! is_array($data)) {
            $text = trim(preg_replace('/\s+/', ' ', strip_tags((string) $response->body())));
            $blocked = stripos($text, 'access denied') !== false;

            return back()->with('paytm_check', ['title' => $blocked ? 'Paytm is blocking your server' : 'Unexpected answer from Paytm', 'lines' => array_merge($lines, [
                'Paytm answered with HTTP '.$response->status().' and not with payment data.',
                $blocked
                    ? 'Paytm refuses this check from your server ("Access Denied"). Fix: save your Paytm Merchant Key on this account (Paytm dashboard → Developer settings → API keys → Production). The app then uses Paytm\'s official status API, which is not blocked.'
                    : 'Answer: '.mb_substr($text, 0, 160),
            ])]);
        }

        $status = (string) ($data['STATUS'] ?? '');
        $lines[] = 'Paytm says: '.($status ?: 'no status').(isset($data['RESPMSG']) ? ' – '.mb_substr(strip_tags((string) $data['RESPMSG']), 0, 120) : '').(isset($data['RESPCODE']) ? ' (code '.mb_substr((string) $data['RESPCODE'], 0, 10).')' : '');

        if ($status !== 'TXN_SUCCESS') {
            $lines[] = 'Paytm has no successful payment for this order number. Check that the payment went to the UPI ID of this account and that this account\'s MID is the MID of the same Paytm for Business account.';

            return back()->with('paytm_check', compact('title', 'lines'));
        }

        $lines[] = 'Paid amount: ₹'.(is_numeric($data['TXNAMOUNT'] ?? null) ? number_format((float) $data['TXNAMOUNT'], 2) : 'missing')
            .', order number '.(($data['ORDERID'] ?? null) === $order->order_no ? 'matches' : 'does NOT match')
            .', bank reference '.(trim((string) ($data['BANKTXNID'] ?? $data['TXNID'] ?? '')) !== '' ? 'present' : 'missing')
            .', time '.(isset($data['TXNDATE']) ? mb_substr((string) $data['TXNDATE'], 0, 30) : 'missing').'.';

        try {
            $result = $account->verifier()->check($order);
            if (! $result->paid) {
                $lines[] = 'The app did not accept it: '.($result->raw['error'] ?? 'unknown reason').'.';

                return back()->with('paytm_check', compact('title', 'lines'));
            }
            $order = app(OrderService::class)->check($order, true);
            $lines[] = $order->status === Order::PAID
                ? 'Confirmed: the order is now marked paid.'
                : "Paytm confirms the payment, but the order is still {$order->status}. Press the button again in a minute.";
        } catch (Throwable $e) {
            report($e);
            $lines[] = 'Paytm confirms the payment, but the app hit an error while saving it ('.class_basename($e).'). Details are in storage/logs/laravel.log.';
        }

        return back()->with('paytm_check', compact('title', 'lines'));
    }

    /**
     * Saves the Merchant Key used for Paytm's official status API.
     * It only changes how payments are checked, never where money goes.
     */
    public function updateMerchantKey(Request $request, PaymentAccount $account)
    {
        $this->authorizeOwner($request, $account);
        abort_unless($account->provider === 'paytm_business', 404);
        $data = $request->validate(['merchant_key' => ['required', 'string', 'max:100', 'not_regex:/\s/']]);

        $credentials = $account->credentials ?? [];
        $hadKey = ! empty($credentials['merchant_key']);
        $credentials['merchant_key'] = $data['merchant_key'];

        DB::transaction(function () use ($request, $account, $credentials, $hadKey) {
            $account->update(['credentials' => $credentials]);
            app(PaymentAccountAudit::class)->record($account, 'merchant_key_changed', $request, ['replaced' => $hadKey]);
        });

        return back()->with('status', 'Merchant Key saved. Payments are now checked with Paytm\'s official API.');
    }

    private function authorizeOwner(Request $request, PaymentAccount $account): void
    {
        abort_unless($account->user_id === $request->user()->id, 404);
    }
}
