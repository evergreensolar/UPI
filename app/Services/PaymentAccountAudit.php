<?php

namespace App\Services;

use App\Mail\PaymentAccountChanged;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Records every change to a merchant's payment accounts and emails a
 * security alert for the changes that decide where customers' money goes.
 */
class PaymentAccountAudit
{
    /** Actions that send an email alert. Daily limit changes are only logged. */
    public const ALERT_ACTIONS = [
        'account_added', 'account_deleted', 'account_enabled', 'account_disabled', 'default_changed',
    ];

    public function record(PaymentAccount $account, string $action, Request $request, array $extra = []): PaymentAccountEvent
    {
        $event = PaymentAccountEvent::create([
            'user_id' => $account->user_id,
            'actor_user_id' => $request->user()?->id,
            'payment_account_id' => $account->id,
            'action' => $action,
            'meta' => array_filter([
                'label' => $account->label,
                'upi_id' => $account->upi_id,
                'payee_name' => $account->payee_name,
                'provider' => $account->provider,
                'provider_label' => $account->providerLabel(),
            ], fn ($value) => $value !== null && $value !== '') + $extra,
            'ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255) ?: null,
        ]);

        if (in_array($action, self::ALERT_ACTIONS, true)) {
            // Send only once the change is committed, so a rolled-back change
            // never produces an alert.
            DB::afterCommit(fn () => $this->alert($event));
        }

        return $event;
    }

    private function alert(PaymentAccountEvent $event): void
    {
        $merchant = User::find($event->user_id);
        if (! $merchant) {
            return;
        }

        $this->send($merchant->email, new PaymentAccountChanged($event, $merchant));

        $admin = $this->primaryAdmin();
        if ($admin && $admin->id !== $merchant->id
            && strcasecmp((string) $admin->email, (string) $merchant->email) !== 0) {
            $this->send($admin->email, new PaymentAccountChanged($event, $merchant, forAdmin: true));
        }
    }

    private function primaryAdmin(): ?User
    {
        $id = DB::table('installation_guards')->where('name', 'primary_admin')->value('user_id');

        return User::where('role', 'admin')->where('is_active', true)
            ->when($id, fn ($query) => $query->whereKey($id))
            ->orderBy('id')->first();
    }

    private function send(?string $email, PaymentAccountChanged $mail): void
    {
        if (! $email) {
            return;
        }

        try {
            Mail::to($email)->send($mail);
        } catch (Throwable $e) {
            // The change itself is already saved; a mail outage must not undo it.
            Log::error('Payment account security alert could not be sent', [
                'event_id' => $mail->event->id,
                'action' => $mail->event->action,
                'exception' => $e::class,
            ]);
        }
    }
}
