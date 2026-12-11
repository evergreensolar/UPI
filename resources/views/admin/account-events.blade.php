@extends('layouts.app')
@section('title', 'UPI account changes')
@section('subtitle', 'Every UPI account added, removed, enabled, disabled or made default, by any merchant. Newest first.')

@section('content')
    <div class="card overflow-x-auto">
        @if ($events->isEmpty())
            <x-empty icon="lock" title="No changes yet" text="When a merchant changes a UPI account, it will appear here." />
        @else
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-4 py-3 font-medium">Time</th>
                        <th class="px-4 py-3 font-medium">Merchant</th>
                        <th class="px-4 py-3 font-medium">Change</th>
                        <th class="px-4 py-3 font-medium">Account</th>
                        <th class="px-4 py-3 font-medium">Done by</th>
                        <th class="px-4 py-3 font-medium">IP address</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($events as $event)
                        @php($alert = in_array($event->action, \App\Services\PaymentAccountAudit::ALERT_ACTIONS, true))
                        <tr>
                            <td class="px-4 py-3 whitespace-nowrap text-slate-600"><time datetime="{{ $event->created_at?->toIso8601String() }}">{{ $event->created_at?->format('d M Y, H:i T') }}</time></td>
                            <td class="px-4 py-3">
                                <div class="font-medium text-slate-900">{{ $event->user?->displayName() ?? 'Deleted user #'.$event->user_id }}</div>
                                <div class="text-xs text-slate-500">{{ $event->user?->email }}</div>
                            </td>
                            <td class="px-4 py-3"><span @class(['font-medium', 'text-amber-700' => $alert, 'text-slate-700' => ! $alert])>{{ $event->label() }}</span>
                                @if ($event->action === 'daily_limit_changed')
                                    <div class="text-xs text-slate-500">{{ $event->meta['from'] ?? 'No limit' }} → {{ $event->meta['to'] ?? 'No limit' }}</div>
                                @elseif (! empty($event->meta['previous_default']))
                                    <div class="text-xs text-slate-500">Previously: {{ $event->meta['previous_default'] }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-3 font-mono text-xs text-slate-700">{{ $event->accountSummary() }}</td>
                            <td class="px-4 py-3 text-slate-600">{{ $event->actor?->email ?? ($event->actor_user_id ? 'User #'.$event->actor_user_id : '—') }}</td>
                            <td class="px-4 py-3 font-mono text-xs text-slate-600">{{ $event->ip ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if ($events->hasPages())
                <div class="px-5 py-3 border-t border-slate-100">{{ $events->links() }}</div>
            @endif
        @endif
    </div>
@endsection
