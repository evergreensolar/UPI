<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\PaymentAccount;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The "Check with Paytm" button shows what Paytm answers for the latest order.
 */
class PaytmCheckButtonTest extends TestCase
{
    use RefreshDatabase;

    private User $merchant;

    private PaymentAccount $account;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->merchant = User::create(['name' => 'Shop', 'email' => 'shop@example.com', 'password' => 'password12345']);
        $this->merchant->regenerateApiCredentials();
        $this->account = $this->merchant->paymentAccounts()->create([
            'provider' => 'paytm_business', 'label' => 'Paytm', 'payee_name' => 'Shop',
            'upi_id' => 'paytmqrabc@ptys', 'credentials' => ['mid' => 'MIDTEST123'], 'is_default' => true, 'is_active' => true,
        ]);
        $this->order = app(OrderService::class)->create($this->merchant, ['amount' => 5.00, 'payment_account_id' => $this->account->id]);
    }

    private function press()
    {
        return $this->actingAs($this->merchant)->from('/accounts')->post(route('accounts.paytm-check', $this->account));
    }

    public function test_it_explains_when_paytm_blocks_the_server(): void
    {
        Http::fake(['securegw.paytm.in/*' => Http::response('<HTML><TITLE>Access Denied</TITLE></HTML>', 403)]);

        $this->press()->assertRedirect('/accounts')->assertSessionHas('paytm_check.title', 'Paytm is blocking your server');
        $this->assertSame(Order::PENDING, $this->order->fresh()->status);
    }

    public function test_it_shows_paytm_status_when_not_paid(): void
    {
        Http::fake(['securegw.paytm.in/*' => Http::response(['STATUS' => 'TXN_FAILURE', 'RESPMSG' => 'Invalid Order Id.', 'RESPCODE' => '334'])]);

        $lines = $this->press()->assertSessionHas('paytm_check')->getSession()->get('paytm_check.lines');
        $this->assertStringContainsString('TXN_FAILURE – Invalid Order Id. (code 334)', implode(' ', $lines));
        $this->assertSame(Order::PENDING, $this->order->fresh()->status);
    }

    public function test_it_marks_the_order_paid_when_paytm_confirms_it(): void
    {
        Http::fake(['securegw.paytm.in/*' => Http::response([
            'STATUS' => 'TXN_SUCCESS', 'ORDERID' => $this->order->order_no, 'TXNAMOUNT' => '5.00', 'CURRENCY' => 'INR',
            'BANKTXNID' => '634703071425', 'TXNID' => 'T1', 'TXNDATE' => now('Asia/Kolkata')->format('Y-m-d H:i:s'),
        ])]);

        $lines = $this->press()->getSession()->get('paytm_check.lines');
        $this->assertStringContainsString('now marked paid', implode(' ', $lines));
        $this->assertSame(Order::PAID, $this->order->fresh()->status);
    }

    public function test_another_merchant_cannot_use_it(): void
    {
        $other = User::create(['name' => 'Other', 'email' => 'other@example.com', 'password' => 'password12345']);
        $this->actingAs($other)->post(route('accounts.paytm-check', $this->account))->assertForbidden();
    }
}
