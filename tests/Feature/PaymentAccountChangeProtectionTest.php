<?php

namespace Tests\Feature;

use App\Mail\PaymentAccountChanged;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use LogicException;
use Tests\TestCase;

/**
 * Changing where customer payments go needs a recent password confirmation,
 * is recorded in an append-only history and sends an email alert.
 */
class PaymentAccountChangeProtectionTest extends TestCase
{
    use RefreshDatabase;

    private User $merchant;

    private User $admin;

    private PaymentAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'password123', 'role' => 'admin',
        ]);
        $this->merchant = User::create([
            'name' => 'Ravi', 'business_name' => 'Ravi Store', 'email' => 'ravi@example.com', 'password' => 'password123',
        ]);
        $this->account = $this->merchant->paymentAccounts()->create([
            'provider' => 'manual', 'label' => 'GPay', 'upi_id' => 'ravi@okaxis', 'payee_name' => 'Ravi', 'is_default' => true,
        ]);
    }

    private function confirmed(?User $user = null): static
    {
        // A fresh session per user, as a separate browser would have.
        $this->flushSession();

        return $this->actingAs($user ?? $this->merchant)->withSession(['auth.password_confirmed_at' => time()]);
    }

    private function newAccount(): array
    {
        return ['provider' => 'manual', 'label' => 'Other', 'upi_id' => 'thief@ybl', 'payee_name' => 'Thief'];
    }

    public function test_a_session_without_recent_password_confirmation_cannot_change_accounts(): void
    {
        $limit = $this->account->fresh()->daily_limit;
        $other = $this->merchant->paymentAccounts()->create([
            'provider' => 'manual', 'label' => 'Second', 'upi_id' => 'second@okaxis', 'payee_name' => 'Ravi',
        ]);

        $this->actingAs($this->merchant)->get(route('accounts.create'))->assertRedirect(route('password.confirm'));
        $this->post(route('accounts.store'), $this->newAccount())->assertRedirect(route('password.confirm'));
        $this->post(route('accounts.default', $other))->assertRedirect(route('password.confirm'));
        $this->post(route('accounts.toggle', $this->account))->assertRedirect(route('password.confirm'));
        $this->post(route('accounts.limit', $this->account), ['daily_limit' => 1])->assertRedirect(route('password.confirm'));
        $this->delete(route('accounts.destroy', $other))->assertRedirect(route('password.confirm'));

        $this->assertDatabaseMissing('payment_accounts', ['upi_id' => 'thief@ybl']);
        $this->assertTrue($this->account->fresh()->is_default);
        $this->assertTrue($this->account->fresh()->is_active);
        $this->assertSame($limit, $this->account->fresh()->daily_limit);
        $this->assertNotNull($other->fresh());
        $this->assertSame(0, PaymentAccountEvent::count());
        Mail::assertNothingSent();
    }

    public function test_an_expired_confirmation_is_not_accepted(): void
    {
        $this->actingAs($this->merchant)->withSession(['auth.password_confirmed_at' => time() - 901])
            ->post(route('accounts.store'), $this->newAccount())
            ->assertRedirect(route('password.confirm'));

        $this->assertDatabaseMissing('payment_accounts', ['upi_id' => 'thief@ybl']);
    }

    public function test_the_accounts_list_stays_open_without_confirmation(): void
    {
        $this->actingAs($this->merchant)->get(route('accounts.index'))->assertOk()->assertSee('ravi@okaxis');
    }

    public function test_after_confirming_the_merchant_returns_to_the_accounts_page(): void
    {
        $this->actingAs($this->merchant)->get(route('accounts.index'))->assertOk();
        $this->post(route('accounts.toggle', $this->account))->assertRedirect(route('password.confirm'));

        $this->post(route('password.confirm'), ['password' => 'password123'])
            ->assertRedirect(route('accounts.index'));

        $this->post(route('accounts.toggle', $this->account))->assertRedirect();
        $this->assertFalse($this->account->fresh()->is_active);
    }

    public function test_adding_an_account_is_recorded_and_alerts_the_merchant_and_admin(): void
    {
        $this->confirmed()->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post(route('accounts.store'), $this->newAccount())
            ->assertRedirect(route('accounts.index'));

        $account = PaymentAccount::where('upi_id', 'thief@ybl')->firstOrFail();
        $event = PaymentAccountEvent::sole();
        $this->assertSame('account_added', $event->action);
        $this->assertSame($this->merchant->id, $event->user_id);
        $this->assertSame($this->merchant->id, $event->actor_user_id);
        $this->assertSame($account->id, $event->payment_account_id);
        $this->assertSame('thief@ybl', $event->meta['upi_id']);
        $this->assertSame('203.0.113.9', $event->ip);

        Mail::assertSent(PaymentAccountChanged::class, fn ($mail) => $mail->hasTo('ravi@example.com') && ! $mail->forAdmin);
        Mail::assertSent(PaymentAccountChanged::class, fn ($mail) => $mail->hasTo('admin@example.com') && $mail->forAdmin);
        Mail::assertSentCount(2);
    }

    public function test_the_alert_names_the_new_upi_id(): void
    {
        $this->confirmed()->post(route('accounts.store'), $this->newAccount());

        $mail = new PaymentAccountChanged(PaymentAccountEvent::sole(), $this->merchant);
        $mail->assertSeeInText('thief@ybl');
        $mail->assertSeeInText('UPI account added');
        $mail->assertSeeInText('If you did not make this change');
    }

    public function test_default_change_disable_enable_and_delete_are_recorded_and_alerted(): void
    {
        $other = $this->merchant->paymentAccounts()->create([
            'provider' => 'manual', 'label' => 'Second', 'upi_id' => 'second@okaxis', 'payee_name' => 'Ravi',
        ]);

        $this->confirmed()->post(route('accounts.default', $other))->assertRedirect();
        $this->post(route('accounts.toggle', $this->account))->assertRedirect();
        $this->post(route('accounts.toggle', $this->account))->assertRedirect();
        $this->delete(route('accounts.destroy', $this->account))->assertRedirect();

        $this->assertSame(
            ['default_changed', 'account_disabled', 'account_enabled', 'account_deleted'],
            PaymentAccountEvent::orderBy('id')->pluck('action')->all(),
        );
        $default = PaymentAccountEvent::where('action', 'default_changed')->sole();
        $this->assertSame($other->id, $default->payment_account_id);
        $this->assertSame('GPay · ravi@okaxis', $default->meta['previous_default']);
        $deleted = PaymentAccountEvent::where('action', 'account_deleted')->sole();
        $this->assertSame('ravi@okaxis', $deleted->meta['upi_id']);
        $this->assertNull(PaymentAccount::find($this->account->id));

        // 4 alerting changes × (merchant + admin)
        Mail::assertSentCount(8);
    }

    public function test_a_daily_limit_change_is_recorded_without_an_alert(): void
    {
        $limit = $this->account->fresh()->daily_limit;
        $this->confirmed()->post(route('accounts.limit', $this->account), ['daily_limit' => 5000])->assertRedirect();

        $event = PaymentAccountEvent::sole();
        $this->assertSame('daily_limit_changed', $event->action);
        $this->assertSame($limit === null ? null : (string) $limit, $event->meta['from']);
        $this->assertSame('5000.00', $event->meta['to']);
        Mail::assertNothingSent();
    }

    public function test_a_rejected_change_leaves_no_history_and_sends_no_alert(): void
    {
        $this->confirmed()->post(route('accounts.store'), ['provider' => 'manual', 'label' => 'Bad', 'upi_id' => 'not-a-upi-id', 'payee_name' => 'X'])
            ->assertSessionHasErrors('upi_id');

        $this->assertSame(0, PaymentAccountEvent::count());
        Mail::assertNothingSent();
    }

    public function test_the_admin_is_alerted_once_about_their_own_account_changes(): void
    {
        $account = $this->admin->paymentAccounts()->create([
            'provider' => 'manual', 'label' => 'Admin UPI', 'upi_id' => 'admin@okaxis', 'payee_name' => 'Admin', 'is_default' => true,
        ]);

        $this->confirmed($this->admin)->post(route('accounts.toggle', $account))->assertRedirect();

        Mail::assertSent(PaymentAccountChanged::class, fn ($mail) => $mail->hasTo('admin@example.com'));
        Mail::assertSentCount(1);
    }

    public function test_a_mail_failure_does_not_undo_the_change(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP down'));

        $this->confirmed()->post(route('accounts.toggle', $this->account))->assertRedirect();

        $this->assertFalse($this->account->fresh()->is_active);
        $this->assertSame('account_disabled', PaymentAccountEvent::sole()->action);
    }

    public function test_history_is_append_only(): void
    {
        $this->confirmed()->post(route('accounts.toggle', $this->account));
        $event = PaymentAccountEvent::sole();

        try {
            $event->update(['action' => 'account_enabled']);
            $this->fail('History rows must not be editable.');
        } catch (LogicException) {
        }

        try {
            $event->delete();
            $this->fail('History rows must not be deletable.');
        } catch (LogicException) {
        }

        $this->assertSame('account_disabled', DB::table('payment_account_events')->value('action'));
    }

    public function test_merchants_see_only_their_own_recent_changes(): void
    {
        $other = User::create(['name' => 'Other', 'email' => 'other@example.com', 'password' => 'password123']);
        $otherAccount = $other->paymentAccounts()->create([
            'provider' => 'manual', 'label' => 'Other', 'upi_id' => 'other-secret@okaxis', 'payee_name' => 'O', 'is_default' => true,
        ]);
        $this->confirmed($other)->post(route('accounts.toggle', $otherAccount));
        $this->confirmed()->post(route('accounts.toggle', $this->account));

        $this->get(route('accounts.index'))->assertOk()
            ->assertSee('Recent changes')
            ->assertSee('UPI account disabled')
            ->assertDontSee('other-secret@okaxis');
    }

    public function test_admin_change_log_lists_all_merchants_and_is_admin_only(): void
    {
        $this->confirmed()->post(route('accounts.store'), $this->newAccount());

        $this->get(route('admin.account-events'))->assertForbidden();

        $this->confirmed($this->admin)->get(route('admin.account-events'))
            ->assertOk()
            ->assertSee('UPI account added')
            ->assertSee('thief@ybl')
            ->assertSee('ravi@example.com');
    }
}
