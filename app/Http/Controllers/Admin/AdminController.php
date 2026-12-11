<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\Order;
use App\Models\PaymentAccountEvent;
use App\Models\User;
use App\Services\OrderService;
use App\Services\SubscriptionManager;
use App\Services\WebhookHistoryService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AdminController extends Controller
{
    public function manualPaymentOverride(Request $request, Order $order, OrderService $orders)
    {
        $this->authorize('manual-payment-override');

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01'],
            'verification_reference' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9_\-]{6,80}$/'],
            'reason' => ['required', 'string', 'min:20', 'max:500'],
        ]);

        if (number_format((float) $data['amount'], 2, '.', '') !== number_format((float) $order->amount, 2, '.', '')) {
            throw ValidationException::withMessages(['amount' => 'The confirmed amount must match the order amount exactly.']);
        }

        $orders->adminOverridePaid($order, $request->user(), strtoupper($data['verification_reference']), $data['reason'], (string) $request->ip(), (string) $data['amount']);

        return back()->with('status', 'Administrator payment override recorded and audited.');
    }

    /**
     * Every change to any merchant's payment (UPI) accounts, newest first.
     */
    public function accountEvents()
    {
        return view('admin.account-events', [
            'events' => PaymentAccountEvent::with('user', 'actor')->latest('id')->paginate(50),
        ]);
    }

    public function merchants()
    {
        $merchants = User::where('role', 'merchant')
            ->withCount([
                'orders' => fn ($q) => $q->where('environment', Order::LIVE),
                'orders as paid_orders_count' => fn ($q) => $q
                    ->where('environment', Order::LIVE)->where('status', Order::PAID),
            ])
            ->withSum(['orders as paid_amount' => fn ($q) => $q
                ->where('environment', Order::LIVE)->where('status', Order::PAID)], 'amount')
            ->orderByRaw("CASE WHEN approval_status = 'pending' THEN 0 ELSE 1 END")
            ->latest()
            ->paginate(25);

        return view('admin.merchants', compact('merchants'));
    }

    public function createMerchant()
    {
        return view('admin.merchants-create');
    }

    public function storeMerchant(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'business_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255', 'unique:users'],
            'phone' => ['nullable', 'string', 'max:20'],
            'password' => ['required', 'confirmed', Password::min(10)],
            'subscription_ends_at' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
        ]);

        $merchant = DB::transaction(function () use ($data, $request) {
            $merchant = User::create([
                'name' => $data['name'],
                'business_name' => $data['business_name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'password' => $data['password'],
                'role' => 'merchant',
                'approval_status' => 'approved',
                'approved_at' => now(),
                'subscription_ends_at' => isset($data['subscription_ends_at'])
                    ? Carbon::createFromFormat('Y-m-d', $data['subscription_ends_at'])->endOfDay()
                    : null,
            ]);
            $merchant->regenerateApiCredentials();
            app(SubscriptionManager::class)->startTrial($merchant, $request->user(), 'Admin created merchant');

            AdminAuditLog::create([
                'admin_id' => $request->user()->id,
                'action' => 'merchant_created',
                'subject_type' => 'user',
                'subject_id' => $merchant->id,
                'meta' => ['email' => $merchant->email],
                'ip' => $request->ip(),
            ]);

            return $merchant;
        });

        return redirect()->route('admin.merchants')->with('status', "{$merchant->displayName()} created.");
    }

    public function updateMerchantAccess(Request $request, User $user)
    {
        abort_if($user->isAdmin(), 403);
        $data = $request->validate([
            'subscription_ends_at' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'reason' => ['nullable', 'string', 'min:10', 'max:500'],
        ]);

        DB::transaction(function () use ($request, $user, $data) {
            $merchant = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_if($merchant->isAdmin(), 403);
            $before = ['subscription_ends_at' => $merchant->subscription_ends_at?->toDateString()];
            $merchant->update([
                'subscription_ends_at' => isset($data['subscription_ends_at'])
                    ? Carbon::createFromFormat('Y-m-d', $data['subscription_ends_at'])->endOfDay()
                    : null,
            ]);
            $sub = $merchant->subscriptions()->latest('id')->lockForUpdate()->first();
            if ($sub) {
                $from = $sub->status;
                $sub->update(['ends_at' => $merchant->subscription_ends_at] + ($sub->status === 'trialing' && $merchant->subscription_ends_at ? ['trial_ends_at' => $merchant->subscription_ends_at] : []) + ($merchant->subscription_ends_at === null ? ['status' => 'legacy_grandfathered'] : []));
                app(SubscriptionManager::class)->event($sub, $request->user(), 'expiry_changed', $from, $data['reason'] ?? 'Administrator changed legacy access date');
            }
            AdminAuditLog::create([
                'admin_id' => $request->user()->id,
                'action' => 'merchant_access_updated',
                'subject_type' => 'user',
                'subject_id' => $merchant->id,
                'meta' => ['before' => $before, 'after' => ['subscription_ends_at' => $merchant->subscription_ends_at?->toDateString()]],
                'ip' => $request->ip(),
            ]);
        });

        return back()->with('status', 'Merchant access updated.');
    }

    public function approveMerchant(Request $request, User $user)
    {
        abort_if($user->isAdmin(), 403);

        DB::transaction(function () use ($request, $user) {
            $merchant = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($merchant->approval_status, ['pending', 'rejected'], true), 409);
            $merchant->update([
                'approval_status' => 'approved',
                'approved_at' => now(),
            ]);
            app(SubscriptionManager::class)->startTrial($merchant, $request->user(), 'Admin approved merchant');
            AdminAuditLog::create([
                'admin_id' => $request->user()->id,
                'action' => 'merchant_approved',
                'subject_type' => 'user',
                'subject_id' => $merchant->id,
                'meta' => ['email' => $merchant->email],
                'ip' => $request->ip(),
            ]);
        });

        return back()->with('status', 'Merchant approved.');
    }

    public function rejectMerchant(Request $request, User $user)
    {
        abort_if($user->isAdmin(), 403);

        DB::transaction(function () use ($request, $user) {
            $merchant = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless($merchant->approval_status === 'pending', 409);
            $merchant->update(['approval_status' => 'rejected']);
            AdminAuditLog::create([
                'admin_id' => $request->user()->id,
                'action' => 'merchant_rejected',
                'subject_type' => 'user',
                'subject_id' => $merchant->id,
                'meta' => ['email' => $merchant->email],
                'ip' => $request->ip(),
            ]);
        });

        return back()->with('status', 'Merchant signup rejected.');
    }

    public function toggleMerchant(Request $request, User $user)
    {
        abort_if($user->isAdmin(), 403);

        $user->update(['is_active' => ! $user->is_active]);

        // Audit log
        AdminAuditLog::create([
            'admin_id' => $request->user()->id,
            'action' => $user->is_active ? 'merchant_enabled' : 'merchant_disabled',
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'meta' => ['email' => $user->email],
            'ip' => $request->ip(),
        ]);

        return back()->with('status', "{$user->displayName()} ".($user->is_active ? 'enabled.' : 'disabled.'));
    }

    public function orders(Request $request)
    {
        $query = Order::with('user', 'paymentAccount')->latest();

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        return view('admin.orders', ['orders' => $query->paginate(30)->withQueryString()]);
    }

    public function showMerchantOrder(Request $request, User $merchant, Order $order)
    {
        abort_unless($merchant->role === 'merchant', 404);

        return $this->showOrder($request, $order)->with('merchantPreview', $merchant);
    }

    /**
     * Admin view of a specific merchant order — read-only.
     * Logs the access for audit trail.
     */
    public function showOrder(Request $request, Order $order)
    {
        AdminAuditLog::create([
            'admin_id' => $request->user()->id,
            'action' => 'order_viewed',
            'subject_type' => 'order',
            'subject_id' => $order->id,
            'meta' => ['order_no' => $order->order_no, 'merchant_id' => $order->user_id],
            'ip' => $request->ip(),
        ]);

        $order->load('paymentAccount', 'user');
        $order->setRelation('webhookLogs', app(WebhookHistoryService::class)->getAllLogsForOrder($order));

        return view('orders.show', [
            'order' => $order,
            'readOnly' => true,
        ]);
    }
}
