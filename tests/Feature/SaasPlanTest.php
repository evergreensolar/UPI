<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\User;
use App\Services\MerchantEntitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SaasPlanTest extends TestCase
{
    use RefreshDatabase;

    private function merchant(): User
    {
        $user = User::factory()->create(['role' => 'merchant']);
        $user->regenerateApiCredentials();
        $user->paymentAccounts()->create([
            'provider' => 'manual', 'label' => 'Main', 'upi_id' => 'shop@upi',
            'payee_name' => 'Shop', 'is_default' => true,
        ]);

        return $user;
    }

    public function test_home_billing_and_trial_follow_the_published_catalogue(): void
    {
        $plan = Plan::where('slug', 'full')->firstOrFail();
        $plan->update(['slug' => 'business', 'name' => 'Business Plus']);
        $plan->prices()->where('interval', 'monthly')->update(['amount_minor' => 27450]);
        $hidden = Plan::create(['name' => 'Hidden plan', 'slug' => 'hidden', 'is_active' => false, 'trial_eligible' => true]);
        $this->get('/')->assertOk()->assertSee('Business Plus')->assertSee('₹274.50')->assertDontSee($hidden->name);
        $this->get('/register')->assertOk()->assertSee('Business Plus trial');
        $merchant = $this->merchant();
        $merchant->update(['approval_status' => 'pending']);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('admin.merchants.approve', $merchant))->assertSessionHasNoErrors();
        $this->assertSame($plan->id, $merchant->subscriptions()->sole()->plan_id);
        $this->actingAs($merchant)->get('/billing')->assertOk()->assertSee('Business Plus')->assertSee('₹274.50')->assertDontSee($hidden->name);
    }

    public function test_approval_with_trials_disabled_allows_billing_without_granting_access(): void
    {
        Plan::query()->update(['trial_eligible' => false]);
        $this->get('/')->assertOk()->assertDontSee('Request trial');
        $this->get('/register')->assertOk()->assertDontSee('trial starts');
        $merchant = $this->merchant();
        $merchant->update(['approval_status' => 'pending', 'subscription_ends_at' => null]);
        $this->actingAs(User::factory()->create(['role' => 'admin']))->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('admin.merchants.approve', $merchant))->assertSessionHasNoErrors();
        $merchant->refresh();
        $this->assertSame('approved', $merchant->approval_status);
        $this->assertFalse(app(MerchantEntitlements::class)->canCreate($merchant));
        $this->actingAs($merchant)->get('/billing')->assertOk()->assertSee('No active plan');
    }

    public function test_public_self_signup_creates_a_full_access_trial(): void
    {
        $this->assertTrue(config('auth.allow_registration'));
        $this->get(route('register'))->assertOk()->assertSee('trial starts after administrator approval');

        $this->post(route('register'), [
            'name' => 'Asha',
            'business_name' => 'Asha Foods',
            'email' => 'asha@example.test',
            'password' => 'strong-password-123',
            'password_confirmation' => 'strong-password-123',
        ])->assertRedirect(route('dashboard'));

        $merchant = User::where('email', 'asha@example.test')->firstOrFail();
        $this->assertSame('merchant', $merchant->role);
        $this->assertSame('pending', $merchant->approval_status);
        $this->assertNull($merchant->subscription_ends_at);
        $this->assertNotEmpty($merchant->api_key);
        $this->assertSame($merchant->id, auth()->id());
        $this->get(route('dashboard'))->assertOk()->assertSee('awaiting approval');
    }

    public function test_expired_subscription_blocks_live_order_but_keeps_dashboard_access(): void
    {
        $merchant = $this->merchant();
        $merchant->update(['subscription_ends_at' => now()->subDay()]);

        $this->actingAs($merchant)->get('/dashboard')->assertOk()->assertSee('Full access');
        $this->postJson('/api/v1/orders', [
            'amount' => 100, 'client_order_id' => 'EXPIRED-1',
        ], ['X-Api-Key' => $merchant->api_key, 'X-Api-Secret' => $merchant->api_secret])
            ->assertUnprocessable()->assertJsonValidationErrors('subscription');
    }

    public function test_full_access_allows_multiple_payment_accounts(): void
    {
        $this->withSession(['auth.password_confirmed_at' => time()]); // UPI account changes need a recent password confirmation.
        $merchant = $this->merchant();
        $merchant->paymentAccounts()->create([
            'provider' => 'manual', 'label' => 'Second', 'upi_id' => 'shop2@upi',
            'payee_name' => 'Shop',
        ]);

        $this->actingAs($merchant)->post('/accounts', [
            'provider' => 'manual', 'label' => 'Third', 'upi_id' => 'shop3@upi',
            'payee_name' => 'Shop',
        ])->assertRedirect();
        $this->assertSame(3, $merchant->paymentAccounts()->count());
    }

    public function test_only_admin_can_change_merchant_access_date(): void
    {
        $merchant = $this->merchant();
        $other = User::factory()->create(['role' => 'merchant']);
        $this->actingAs($other)->post('/admin/merchants/'.$merchant->id.'/access', [
            'subscription_ends_at' => now()->addMonth()->toDateString(),
        ])->assertForbidden();

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
            ->post('/admin/merchants/'.$merchant->id.'/access', [
                'subscription_ends_at' => now()->addMonth()->toDateString(),
            ])->assertRedirect();
        $this->assertNotNull($merchant->fresh()->subscription_ends_at);
        $this->assertDatabaseHas('admin_audit_logs', ['subject_id' => $merchant->id, 'action' => 'merchant_access_updated']);
    }

    public function test_admin_can_onboard_a_merchant_with_full_access(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('admin.merchants.create'))->assertOk()
            ->assertSee('Create merchant');

        $this->post(route('admin.merchants.store'), [
            'name' => 'Ravi',
            'business_name' => 'Ravi Store',
            'email' => 'ravi@example.test',
            'phone' => '9999999999',
            'password' => 'strong-password-123',
            'password_confirmation' => 'strong-password-123',
            'subscription_ends_at' => now()->addWeek()->toDateString(),
        ])->assertRedirect(route('admin.merchants'));

        $merchant = User::where('email', 'ravi@example.test')->firstOrFail();
        $this->assertSame('merchant', $merchant->role);
        $this->assertTrue(Hash::check('strong-password-123', $merchant->password));
        $this->assertNotEmpty($merchant->api_key);
        $this->assertSame('23:59:59', $merchant->subscription_ends_at->format('H:i:s'));
        $this->assertDatabaseHas('admin_audit_logs', ['subject_id' => $merchant->id, 'action' => 'merchant_created']);
    }

    public function test_merchant_cannot_onboard_another_merchant(): void
    {
        $merchant = $this->merchant();
        $this->actingAs($merchant)->post(route('admin.merchants.store'), [
            'name' => 'Other', 'business_name' => 'Other Store',
            'email' => 'other@example.test', 'password' => 'strong-password-123',
            'password_confirmation' => 'strong-password-123',
        ])->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'other@example.test']);
    }

    public function test_admin_approval_starts_trial_and_allows_live_orders(): void
    {
        $merchant = $this->merchant();
        $merchant->update(['approval_status' => 'pending', 'subscription_ends_at' => null]);

        $this->postJson('/api/v1/orders', [
            'amount' => 100, 'client_order_id' => 'WAITING-1',
        ], ['X-Api-Key' => $merchant->api_key, 'X-Api-Secret' => $merchant->api_secret])
            ->assertUnprocessable()->assertJsonValidationErrors('subscription');

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('admin.merchants'))->assertOk()->assertSee('Pending approval')->assertSee('Signups awaiting approval');
        $this->post(route('admin.merchants.approve', $merchant))->assertRedirect();

        $this->get(route('admin.merchants'))->assertOk()->assertDontSee('Signups awaiting approval');

        $merchant->refresh();
        $this->assertSame('approved', $merchant->approval_status);
        $this->assertNotNull($merchant->approved_at);
        $this->assertTrue($merchant->subscription_ends_at->between(now()->addDays(14)->subMinute(), now()->addDays(14)->addMinute()));
        $this->postJson('/api/v1/orders', [
            'amount' => 100, 'client_order_id' => 'APPROVED-1',
        ], ['X-Api-Key' => $merchant->api_key, 'X-Api-Secret' => $merchant->api_secret])
            ->assertCreated();
        $this->assertDatabaseHas('admin_audit_logs', ['subject_id' => $merchant->id, 'action' => 'merchant_approved']);
    }

    public function test_admin_can_reject_pending_signup_and_later_approve_it(): void
    {
        $merchant = $this->merchant();
        $merchant->update(['approval_status' => 'pending']);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('admin.merchants.reject', $merchant))->assertRedirect();
        $this->assertSame('rejected', $merchant->fresh()->approval_status);
        $this->assertDatabaseHas('admin_audit_logs', ['subject_id' => $merchant->id, 'action' => 'merchant_rejected']);

        $this->post(route('admin.merchants.approve', $merchant))->assertRedirect();
        $this->assertSame('approved', $merchant->fresh()->approval_status);
    }

    public function test_merchant_cannot_approve_own_signup(): void
    {
        $merchant = $this->merchant();
        $merchant->update(['approval_status' => 'pending']);
        $this->actingAs($merchant)->post(route('admin.merchants.approve', $merchant))->assertForbidden();
        $this->assertSame('pending', $merchant->fresh()->approval_status);
    }
}
