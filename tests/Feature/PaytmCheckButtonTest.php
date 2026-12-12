<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\PaymentAccount;
use App\Models\User;
use App\Services\OrderService;
use App\Support\PaytmChecksum;
use Illuminate\Http\Client\Request as HttpRequest;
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
        $this->assertStringContainsString('Merchant Key', implode(' ', $this->press()->getSession()->get('paytm_check.lines')));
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

    private function officialAnswer(array $body, ?string $key = 'KEY_abc123'): array
    {
        $json = json_encode($body, JSON_UNESCAPED_SLASHES);

        return ['head' => ['signature' => $key ? PaytmChecksum::generate($json, $key) : null], 'body' => $body];
    }

    private function useMerchantKey(): void
    {
        $this->account->update(['credentials' => ['mid' => 'MIDTEST123', 'merchant_key' => 'KEY_abc123']]);
    }

    private function paidBody(array $extra = []): array
    {
        return array_merge([
            'resultInfo' => ['resultStatus' => 'TXN_SUCCESS', 'resultCode' => '01', 'resultMsg' => 'Txn Success'],
            'orderId' => $this->order->order_no, 'txnAmount' => '5.00', 'currency' => 'INR',
            'bankTxnId' => '634703071425', 'txnId' => '20261213836017', 'txnDate' => now('Asia/Kolkata')->format('Y-m-d H:i:s.0'),
        ], $extra);
    }

    public function test_with_a_merchant_key_payments_are_confirmed_by_the_official_signed_api(): void
    {
        $this->useMerchantKey();
        Http::fake(['securegw.paytm.in/v3/order/status' => Http::response($this->officialAnswer($this->paidBody()))]);

        $this->get(route('pay.status', $this->order))->assertOk();
        $this->assertSame(Order::PAID, $this->order->fresh()->status);
        $this->assertSame('634703071425', $this->order->fresh()->utr);

        Http::assertSent(function (HttpRequest $request) {
            $payload = json_decode($request->body(), true);

            return $request->url() === 'https://securegw.paytm.in/v3/order/status'
                && $payload['body'] === ['mid' => 'MIDTEST123', 'orderId' => $this->order->order_no]
                && PaytmChecksum::verify(json_encode($payload['body'], JSON_UNESCAPED_SLASHES), 'KEY_abc123', $payload['head']['signature']);
        });
        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), 'merchant-status'));
    }

    public function test_the_official_api_answer_must_match_amount_order_and_signature(): void
    {
        $this->useMerchantKey();
        foreach ([
            $this->officialAnswer($this->paidBody(['txnAmount' => '1.00'])),
            $this->officialAnswer($this->paidBody(['orderId' => 'ORDSOMEONEELSE000001'])),
            $this->officialAnswer($this->paidBody(), 'WRONG_KEY'),
            $this->officialAnswer($this->paidBody(['resultInfo' => ['resultStatus' => 'PENDING']])),
        ] as $answer) {
            Http::fake(['securegw.paytm.in/v3/order/status' => Http::response($answer)]);
            $result = $this->account->verifier()->check($this->order->fresh());
            $this->assertFalse($result->paid);
            Http::swap(new \Illuminate\Http\Client\Factory);
        }
        $this->assertSame(Order::PENDING, $this->order->fresh()->status);
    }

    public function test_the_button_uses_the_official_api_when_a_key_is_saved(): void
    {
        $this->useMerchantKey();
        Http::fake(['securegw.paytm.in/v3/order/status' => Http::response($this->officialAnswer($this->paidBody()))]);

        $lines = implode(' ', $this->press()->getSession()->get('paytm_check.lines'));
        $this->assertStringContainsString('official status API', $lines);
        $this->assertStringContainsString('now marked paid', $lines);
    }

    public function test_the_merchant_key_can_be_saved_after_a_password_check_and_is_logged(): void
    {
        $this->actingAs($this->merchant)->post(route('accounts.merchant-key', $this->account), ['merchant_key' => 'KEY_abc123'])
            ->assertRedirect(route('password.confirm'));

        $this->withSession(['auth.password_confirmed_at' => time()])->actingAs($this->merchant)
            ->from('/accounts')->post(route('accounts.merchant-key', $this->account), ['merchant_key' => 'KEY_abc123'])
            ->assertRedirect('/accounts')->assertSessionHas('status');

        $account = $this->account->fresh();
        $this->assertSame('KEY_abc123', $account->credential('merchant_key'));
        $this->assertSame('MIDTEST123', $account->credential('mid'));
        $this->assertSame('paytmqrabc@ptys', $account->upi_id);
        $this->assertDatabaseHas('payment_account_events', ['payment_account_id' => $account->id, 'action' => 'merchant_key_changed']);
        $this->assertStringNotContainsString('KEY_abc123', \App\Models\PaymentAccountEvent::where('action', 'merchant_key_changed')->first()->toJson());
    }

    public function test_another_merchant_cannot_save_a_key(): void
    {
        $other = User::create(['name' => 'Other', 'email' => 'other2@example.com', 'password' => 'password12345']);
        $this->withSession(['auth.password_confirmed_at' => time()])->actingAs($other)
            ->post(route('accounts.merchant-key', $this->account), ['merchant_key' => 'EVIL'])->assertForbidden();
        $this->assertNull($this->account->fresh()->credential('merchant_key'));
    }
}
