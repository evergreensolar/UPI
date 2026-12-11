<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\Plan;
use App\Models\SubscriptionEvent;
use App\Models\User;
use App\Services\MerchantEntitlements;
use App\Services\SubscriptionManager;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SubscriptionEngineTest extends TestCase
{
    use RefreshDatabase;

    private function merchant(): User
    {
        $user = User::factory()->create(['role' => 'merchant', 'approval_status' => 'approved', 'subscription_ends_at' => null]);
        $user->regenerateApiCredentials();
        $user->regenerateSandboxApiCredentials();
        $user->paymentAccounts()->create(['provider' => 'manual', 'label' => 'Main', 'upi_id' => 'shop@upi', 'payee_name' => 'Shop', 'is_default' => true]);

        return $user;
    }

    private function order(User $user, string $id)
    {
        return $this->postJson('/api/v1/orders', ['amount' => 100, 'client_order_id' => $id], ['X-Api-Key' => $user->api_key, 'X-Api-Secret' => $user->api_secret]);
    }

    public function test_trial_starts_once_and_expiry_blocks_live_orders_but_keeps_history(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $merchant = $this->merchant();
        $manager = app(SubscriptionManager::class);
        $first = $manager->startTrial($merchant, $admin);
        $second = $manager->startTrial($merchant, $admin);
        $this->assertSame($first->id, $second->id);
        $this->order($merchant, 'TRIAL1')->assertCreated();
        $this->travel(15)->days();
        $this->order($merchant, 'TRIAL2')->assertUnprocessable()->assertJsonValidationErrors('subscription');
        $this->actingAs($merchant)->get('/orders')->assertOk();
        $this->get('/subscription')->assertOk()->assertSee('Expired');
    }

    public function test_quota_is_atomic_with_order_creation_and_retry_is_not_counted(): void
    {
        $merchant = $this->merchant();
        app(SubscriptionManager::class)->startTrial($merchant);
        $plan = Plan::where('slug', 'full')->firstOrFail();
        $plan->entitlements()->where('feature_key', 'monthly_orders')->firstOrFail()->update(['value' => 1]);
        $this->order($merchant, 'QUOTA1')->assertCreated();
        $this->order($merchant, 'QUOTA2')->assertUnprocessable()->assertJsonValidationErrors('subscription');
        $this->assertSame(1, app(MerchantEntitlements::class)->monthUsage($merchant, 'monthly_orders'));
        $this->assertDatabaseCount('usage_events', 1);
    }

    public function test_quota_uses_utc_month_boundary_and_preserves_prior_usage(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-01-31 23:59:59', 'UTC'));
        $merchant = $this->merchant();
        app(SubscriptionManager::class)->startTrial($merchant);
        Plan::where('slug', 'full')->firstOrFail()->entitlements()->where('feature_key', 'monthly_orders')->firstOrFail()->update(['value' => 1]);
        $this->order($merchant, 'JAN-LAST')->assertCreated();
        $this->order($merchant, 'JAN-BLOCKED')->assertUnprocessable();
        $this->travelTo(CarbonImmutable::parse('2026-02-01 00:00:00', 'UTC'));
        $this->order($merchant, 'FEB-FIRST')->assertCreated();
        $this->order($merchant, 'FEB-BLOCKED')->assertUnprocessable();
        $this->assertSame(2, DB::table('usage_counters')->where('merchant_user_id', $merchant->id)->count());
        $this->assertSame(2, DB::table('usage_events')->where('merchant_user_id', $merchant->id)->count());
        $this->assertSame(1, app(MerchantEntitlements::class)->monthUsage($merchant, 'monthly_orders', CarbonImmutable::parse('2026-01-31 23:59:59', 'UTC')));
    }

    public function test_quota_period_is_independent_of_server_timezone(): void
    {
        $originalZone = date_default_timezone_get();
        date_default_timezone_set('America/Los_Angeles');
        try {
            $this->travelTo(CarbonImmutable::parse('2026-03-01 00:00:00', 'UTC'));
            $merchant = $this->merchant();
            app(SubscriptionManager::class)->startTrial($merchant);
            Plan::where('slug', 'full')->firstOrFail()->entitlements()->where('feature_key', 'monthly_orders')->firstOrFail()->update(['value' => 1]);
            $this->order($merchant, 'UTC-MARCH')->assertCreated();
            $this->order($merchant, 'UTC-MARCH-BLOCKED')->assertUnprocessable();
            $this->assertSame(1, app(MerchantEntitlements::class)->monthUsage($merchant, 'monthly_orders'));
        } finally {
            date_default_timezone_set($originalZone);
        }
    }

    public function test_duplicate_and_failed_order_do_not_consume_extra_quota(): void
    {
        $merchant = $this->merchant();
        app(SubscriptionManager::class)->startTrial($merchant);
        Plan::where('slug', 'full')->firstOrFail()->entitlements()->where('feature_key', 'monthly_orders')->firstOrFail()->update(['value' => 2]);
        $this->order($merchant, 'FIRST')->assertCreated();
        $this->order($merchant, 'FIRST')->assertUnprocessable()->assertJsonValidationErrors('client_order_id');
        $this->postJson('/api/v1/orders', ['amount' => 100, 'client_order_id' => 'FAILED', 'payment_account_id' => 999999], ['X-Api-Key' => $merchant->api_key, 'X-Api-Secret' => $merchant->api_secret])->assertUnprocessable();
        $this->assertSame(1, app(MerchantEntitlements::class)->monthUsage($merchant, 'monthly_orders'));
        $this->order($merchant, 'SECOND')->assertCreated();
        $this->assertDatabaseCount('usage_events', 2);
    }

    public function test_legacy_order_is_reconciled_into_first_counter_without_reset(): void
    {
        $merchant = $this->merchant();
        app(SubscriptionManager::class)->startTrial($merchant);
        Plan::where('slug', 'full')->firstOrFail()->entitlements()->where('feature_key', 'monthly_orders')->firstOrFail()->update(['value' => 2]);
        $this->order($merchant, 'PRECOUNTER')->assertCreated();
        DB::table('usage_events')->delete();
        DB::table('usage_counters')->delete();
        $this->assertSame(1, app(MerchantEntitlements::class)->monthUsage($merchant, 'monthly_orders'));
        $this->order($merchant, 'RECONCILED')->assertCreated();
        $this->assertSame(2, app(MerchantEntitlements::class)->monthUsage($merchant, 'monthly_orders'));
        $this->assertDatabaseHas('usage_counters', ['merchant_user_id' => $merchant->id, 'used' => 2]);
    }

    public function test_account_limit_applies_to_creation_and_reactivation(): void
    {
        $this->withSession(['auth.password_confirmed_at' => time()]); // UPI account changes need a recent password confirmation.
        $merchant = $this->merchant();
        app(SubscriptionManager::class)->startTrial($merchant);
        Plan::where('slug', 'full')->firstOrFail()->entitlements()->where('feature_key', 'active_accounts')->firstOrFail()->update(['value' => 1]);
        $this->actingAs($merchant)->post('/accounts', ['provider' => 'manual', 'label' => 'Second', 'upi_id' => 'second@upi', 'payee_name' => 'Shop'])->assertSessionHasErrors('subscription');
        $account = $merchant->paymentAccounts()->firstOrFail();
        $this->post(route('accounts.toggle', $account))->assertRedirect();
        $this->post('/accounts', ['provider' => 'manual', 'label' => 'Second', 'upi_id' => 'second@upi', 'payee_name' => 'Shop'])->assertRedirect();
        $this->post(route('accounts.toggle', $account))->assertSessionHasErrors('subscription');
    }

    public function test_legacy_backfill_is_explicit_and_idempotent(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email' => 'reviewer@example.test']);
        $merchant = $this->merchant();
        $this->artisan('saas:backfill-legacy')->assertExitCode(0);
        $this->assertDatabaseCount('subscriptions', 0);
        $this->artisan('saas:backfill-legacy', ['--apply' => true, '--reviewed-by' => $admin->email, '--reason' => 'Reviewed existing merchant'])->assertExitCode(0);
        $this->artisan('saas:backfill-legacy', ['--apply' => true, '--reviewed-by' => $admin->email, '--reason' => 'Reviewed existing merchant'])->assertExitCode(0);
        $this->assertSame('legacy_grandfathered', app(MerchantEntitlements::class)->status($merchant));
        $this->assertDatabaseCount('subscriptions', 1);
        $this->assertDatabaseHas('subscription_events', ['event_type' => 'legacy_backfill', 'actor_user_id' => $admin->id]);
    }

    public function test_admin_changes_are_audited_and_merchant_cannot_change_another_subscription(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $merchant = $this->merchant();
        $other = $this->merchant();
        app(SubscriptionManager::class)->startTrial($merchant, $admin);
        $this->actingAs($other)->post(route('admin.saas.subscription.change', $merchant), ['action' => 'suspend', 'reason' => 'A valid long reason'])->assertForbidden();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])->post(route('admin.saas.subscription.change', $merchant), ['action' => 'suspend', 'reason' => 'Administrator compliance review'])->assertRedirect();
        $this->assertSame('suspended', app(MerchantEntitlements::class)->status($merchant));
        $this->order($merchant, 'SUSPEND1')->assertUnprocessable();
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'subscription_suspend']);
        $this->assertDatabaseHas('subscription_events', ['event_type' => 'suspend', 'actor_user_id' => $admin->id]);
    }

    public function test_access_update_is_atomic_and_audited_only_on_success(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $merchant = $this->merchant();
        app(SubscriptionManager::class)->startTrial($merchant, $admin);
        $route = route('admin.merchants.access', $merchant);
        $payload = ['subscription_ends_at' => now()->addDays(30)->toDateString(), 'reason' => 'Approved synthetic access extension'];
        $this->actingAs($merchant)->post($route, $payload)->assertForbidden();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])->post($route, $payload)->assertRedirect();
        $this->assertSame($payload['subscription_ends_at'], $merchant->fresh()->subscription_ends_at->toDateString());
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'merchant_access_updated', 'subject_id' => $merchant->id]);
        $before = $merchant->fresh()->subscription_ends_at->toDateString();
        SubscriptionEvent::creating(function () {
            throw new \RuntimeException('Injected event write failure');
        });
        try {
            $this->withoutExceptionHandling()->post($route, ['subscription_ends_at' => now()->addDays(60)->toDateString(), 'reason' => 'Another synthetic access extension']);
            $this->fail('Injected failure did not propagate.');
        } catch (\RuntimeException $expected) {
            $this->assertSame('Injected event write failure', $expected->getMessage());
        }
        $this->assertSame($before, $merchant->fresh()->subscription_ends_at->toDateString());
        $this->assertSame($before, $merchant->subscriptions()->latest('id')->firstOrFail()->ends_at->toDateString());
        $this->assertSame(1, AdminAuditLog::where('action', 'merchant_access_updated')->where('subject_id', $merchant->id)->count());
    }

    public function test_grace_cancellation_extension_and_reactivation(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $merchant = $this->merchant();
        $manager = app(SubscriptionManager::class);
        $manager->startTrial($merchant, $admin);
        $manager->transition($merchant, $admin, 'extend', 'Extended after support review', null, now('UTC')->addDays(30)->toDateTimeString());
        $this->travel(15)->days();
        $this->assertSame('trialing', app(MerchantEntitlements::class)->status($merchant));
        $manager->transition($merchant, $admin, 'past_due', 'Manual grace for payment issue', null, now('UTC')->addDays(3)->toDateTimeString());
        $this->assertSame('grace', app(MerchantEntitlements::class)->status($merchant));
        $this->order($merchant, 'GRACE1')->assertCreated();
        $this->travel(4)->days();
        $this->order($merchant, 'GRACE2')->assertUnprocessable();
        $manager->transition($merchant, $admin, 'activate', 'Administrator manually activated');
        $this->assertSame('active', app(MerchantEntitlements::class)->status($merchant));
        $manager->transition($merchant, $admin, 'cancel', 'Merchant requested cancellation');
        $this->assertSame('cancelled', app(MerchantEntitlements::class)->status($merchant));
        $this->order($merchant, 'CANCEL1')->assertUnprocessable();
    }

    public function test_plan_feature_and_merchant_subscription_isolation(): void
    {
        $merchant = $this->merchant();
        $other = $this->merchant();
        app(SubscriptionManager::class)->startTrial($merchant);
        app(SubscriptionManager::class)->startTrial($other);
        Plan::where('slug', 'full')->firstOrFail()->entitlements()->where('feature_key', 'sandbox')->firstOrFail()->update(['value' => false]);
        $this->actingAs($merchant)->get('/subscription')->assertOk()->assertDontSee($other->email);
        $this->postJson('/api/v1/orders', ['amount' => 100, 'client_order_id' => 'SANDBOX1'], ['X-Api-Key' => $merchant->sandbox_api_key, 'X-Api-Secret' => $merchant->sandbox_api_secret])->assertUnprocessable();
    }

    public function test_admin_plan_configuration_and_price_versioning(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $merchant = $this->merchant();
        $payload = ['name' => 'Starter', 'slug' => 'starter', 'description' => 'Small merchant', 'monthly_price' => '499.00', 'yearly_price' => '4999.00', 'trial_eligible' => 1, 'is_active' => 1, 'sort_order' => 2, 'monthly_orders' => 10, 'active_accounts' => 2, 'api_requests_per_minute' => 60, 'webhook_history_days' => 30, 'analytics' => 0, 'sandbox' => 1, 'team_members' => 1];
        $this->actingAs($merchant)->post(route('admin.saas.plans.store'), $payload)->assertForbidden();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])->post(route('admin.saas.plans.store'), $payload)->assertRedirect();
        $plan = Plan::where('slug', 'starter')->firstOrFail();
        $this->assertSame(49900, $plan->prices()->where('interval', 'monthly')->firstOrFail()->amount_minor);
        $this->assertSame(10, $plan->fresh()->limit('monthly_orders'));
        $payload['monthly_price'] = '599.00';
        $this->post(route('admin.saas.plans.update', $plan), $payload)->assertRedirect();
        $this->assertSame(2, $plan->prices()->where('interval', 'monthly')->count());
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'plan_saved', 'subject_id' => $plan->id]);
    }

    public function test_unlimited_plan_limits_are_valid_json_null(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $payload = ['name' => 'Unlimited', 'slug' => 'unlimited', 'description' => 'Synthetic plan', 'monthly_price' => '100.00', 'yearly_price' => '1000.00', 'trial_eligible' => 1, 'is_active' => 1, 'sort_order' => 3, 'monthly_orders' => null, 'active_accounts' => null, 'api_requests_per_minute' => 60, 'webhook_history_days' => 30, 'analytics' => 1, 'sandbox' => 1, 'team_members' => 1];
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])->post(route('admin.saas.plans.store'), $payload)->assertRedirect();
        $plan = Plan::where('slug', 'unlimited')->firstOrFail();
        foreach (['monthly_orders', 'active_accounts'] as $feature) {
            $this->assertNull($plan->limit($feature));
            $raw = DB::table('plan_entitlements')->where('plan_id', $plan->id)->where('feature_key', $feature)->value('value');
            $this->assertSame('null', $raw);
        }
    }

    public function test_plan_api_rate_limit_is_shared_across_api_routes(): void
    {
        $merchant = $this->merchant();
        app(SubscriptionManager::class)->startTrial($merchant);
        Plan::where('slug', 'full')->firstOrFail()->entitlements()->where('feature_key', 'api_requests_per_minute')->firstOrFail()->update(['value' => 2]);
        $headers = ['X-Api-Key' => $merchant->api_key, 'X-Api-Secret' => $merchant->api_secret];
        $this->getJson('/api/v1/accounts', $headers)->assertOk();
        $this->order($merchant, 'RATE1')->assertCreated();
        $this->getJson('/api/v1/accounts', $headers)->assertStatus(429);
    }
}
