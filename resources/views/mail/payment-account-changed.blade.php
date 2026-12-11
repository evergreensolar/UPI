Security alert: {{ $event->label() }}

@if ($forAdmin)
Merchant: {{ $merchant->displayName() }} ({{ $merchant->email }})
@endif
Account: {{ $event->accountSummary() }}
@if (! empty($event->meta['payee_name']))
Payee name: {{ $event->meta['payee_name'] }}
@endif
Time: {{ $event->created_at?->toDayDateTimeString() }} (UTC)
IP address: {{ $event->ip ?? 'unknown' }}

Customer payments go to the UPI IDs on this account list. If you did not make this change, someone else may have access to the account:
1. Sign in and change the password.
2. Open UPI Accounts and disable or delete any UPI ID you do not recognise.
3. Contact the platform administrator.

{{ $forAdmin ? route('admin.account-events') : route('accounts.index') }}
