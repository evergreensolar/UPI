<?php

namespace App\Mail;

use App\Models\PaymentAccountEvent;
use App\Models\User;
use Illuminate\Mail\Mailable;

class PaymentAccountChanged extends Mailable
{
    public function __construct(
        public PaymentAccountEvent $event,
        public User $merchant,
        public bool $forAdmin = false,
    ) {}

    public function build(): self
    {
        return $this->subject(config('app.name').' · Security alert: '.$this->event->label())
            ->text('mail.payment-account-changed');
    }
}
