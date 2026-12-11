@extends('layouts.base')

@section('body')
@php
    $user = auth()->user();
    $reviewCount = $user->orders()->where('status', \App\Models\Order::REVIEW)->count();
    $pendingMerchantCount = $user->isAdmin()
        ? \App\Models\User::where('role', 'merchant')->where('approval_status', 'pending')->count()
        : 0;
    $sections = [
        'Payments' => [
            ['dashboard', 'Dashboard', 'home', 'dashboard'],
            ['orders.index', 'Orders', 'receipt', 'orders.*'],
            ['accounts.index', 'UPI Accounts', 'qr', 'accounts.*'],
        ],
        'Subscription' => [
            ['subscription', 'Subscription', 'receipt', 'subscription'],
            ['billing.index', 'Billing', 'receipt', 'billing.*'],
        ],
        'Developers' => [
            ['settings', 'API & Webhooks', 'key', 'settings*'],
            ['docs', 'API Docs', 'book', 'docs'],
        ],
    ];
    if ($user->isAdmin()) {
        $dashboard = array_shift($sections['Payments']);
        unset($sections['Subscription']);
        $sections = ['Administration' => [
            $dashboard,
            ['admin.merchants', 'Merchants', 'users', 'admin.merchants*'],
            ['admin.saas.plans', 'Plans', 'star', 'admin.saas.plans*'],
            ['admin.saas.subscriptions', 'Subscriptions', 'clock', 'admin.saas.subscription*'],
            ['admin.billing.index', 'Billing', 'banknotes', 'admin.billing.*'],
            ['admin.orders', 'All Orders', 'chart', ['admin.orders', 'admin.order.show']],
            ['admin.transactions.index', 'Transaction Debugger', 'search', 'admin.transactions.*'],
            ['admin.system-health', 'System health', 'shield', 'admin.system-health'],
            ['admin.account-events', 'UPI account changes', 'lock', 'admin.account-events'],
            ['admin.contact-messages', 'Contact messages', 'envelope', 'admin.contact-messages'],
        ]] + (isset($merchantPreview) ? [] : $sections);
    } else {
        $sections['Support'] = [
            ['contact', 'Contact Us', 'envelope', 'contact'],
        ];
    }
@endphp
@if ($user->isAdmin())
    @push('head')
        <link rel="stylesheet" href="{{ asset('css/admin.css') }}">
    @endpush
@endif
<div @class(['min-h-full', 'admin-shell' => $user->isAdmin()])>
    {{-- Mobile top bar --}}
    <div class="workspace-mobile lg:hidden sticky top-0 z-30 flex items-center justify-between bg-white/90 backdrop-blur border-b border-slate-200 px-4 h-14">
        <a href="{{ route('dashboard') }}"><x-logo /></a>
        <button type="button" data-sidebar-toggle class="btn btn-ghost p-2" aria-label="Open menu">
            <x-icon name="menu" class="w-6 h-6" />
        </button>
    </div>
    <div id="backdrop" data-sidebar-close class="hidden lg:hidden fixed inset-0 z-30 bg-slate-900/40"></div>

    {{-- Sidebar --}}
    <aside id="sidebar" class="fixed inset-y-0 left-0 z-40 w-64 -translate-x-full lg:translate-x-0 transition-transform bg-white border-r border-slate-200 flex flex-col">
        <div class="workspace-brand h-16 flex items-center px-5 border-b border-slate-100">
            <a href="{{ route('dashboard') }}"><x-logo /></a>
        </div>

        <div class="px-3 pt-4">
            @if ($user->isAdmin() && $pendingMerchantCount)
                <a href="{{ route('admin.merchants') }}" class="mb-3 flex items-center justify-between rounded-lg bg-amber-50 px-3 py-2 text-sm font-semibold text-amber-800 ring-1 ring-amber-200">
                    <span>Signups awaiting approval</span><span>{{ $pendingMerchantCount }}</span>
                </a>
            @endif
            @unless (isset($merchantPreview))
                <a href="{{ route('orders.create') }}" class="btn btn-primary w-full"><x-icon name="plus" class="w-4 h-4" /> New payment link</a>
            @endunless
        </div>

        <nav aria-label="Workspace navigation" class="flex-1 overflow-y-auto px-3 py-4 space-y-6">
            @foreach ($sections as $heading => $items)
                <div>
                    <div class="workspace-nav-label px-3 mb-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-400">{{ $heading }}</div>
                    <div class="space-y-0.5">
                        @foreach ($items as [$route, $label, $icon, $pattern])
                            @php $active = request()->routeIs(...(array) $pattern); @endphp
                            <a href="{{ route($route) }}" @if ($active) aria-current="page" @endif @class([
                                'group flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium transition',
                                'bg-brand-50 text-brand-700' => $active,
                                'text-slate-600 hover:bg-slate-50 hover:text-slate-900' => ! $active,
                            ])>
                                <x-icon :name="$icon" @class(['w-5 h-5', 'text-brand-600' => $active, 'text-slate-400 group-hover:text-slate-600' => ! $active]) />
                                <span class="flex-1">{{ $label }}</span>
                                @if ($route === 'orders.index' && $reviewCount)
                                    <span class="rounded-full bg-sky-500 px-1.5 text-[11px] font-semibold text-white tabular-nums" title="Payments waiting for your review">{{ $reviewCount }}</span>
                                @endif
                                @if ($route === 'admin.merchants' && $pendingMerchantCount)
                                    <span class="rounded-full bg-amber-500 px-1.5 text-[11px] font-semibold text-white tabular-nums" title="Merchant signups awaiting approval">{{ $pendingMerchantCount }}</span>
                                @endif
                            </a>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </nav>

        <div class="workspace-profile border-t border-slate-100 p-3">
            <div class="flex items-center gap-3 rounded-lg px-2 py-2">
                <x-avatar :name="$user->displayName()" />
                <div class="min-w-0 flex-1">
                    <div class="text-sm font-semibold text-slate-900 truncate">{{ $user->displayName() }}</div>
                    <div class="text-xs text-slate-500 truncate">{{ $user->email }}</div>
                </div>
                <form method="POST" action="{{ route('logout') }}">@csrf
                    <button class="p-2 rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-700" title="Log out" aria-label="Log out"><x-icon name="logout" class="w-5 h-5" /></button>
                </form>
            </div>
        </div>
    </aside>

    {{-- Main --}}
    <div class="lg:pl-64">
        @if ($user->isAdmin())
            <div class="workspace-bar">
                <span><x-icon name="shield" class="w-4 h-4" /> Admin workspace</span>
                @if (app()->environment('staging', 'local'))<span class="environment-label">{{ ucfirst(app()->environment()) }}</span>@endif
            </div>
        @endif
        <main class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-10 py-6 lg:py-10">
            <div class="workspace-heading flex flex-wrap items-end justify-between gap-4 mb-8">
                <div class="min-w-0">
                    @hasSection('back')
                        <a href="@yield('back')" class="inline-flex items-center gap-1.5 text-sm text-slate-500 hover:text-slate-800 mb-2"><x-icon name="arrow-left" class="w-4 h-4" /> Back</a>
                    @endif
                    <h1 class="text-2xl font-bold tracking-tight text-slate-900 truncate">@yield('title')</h1>
                    @hasSection('subtitle')<p class="mt-1 text-sm text-slate-500">@yield('subtitle')</p>@endif
                </div>
                <div class="flex w-full flex-wrap items-center gap-2 sm:w-auto">@yield('actions')</div>
            </div>

            @if (session('status'))
                <div class="mb-6 flex items-start gap-3 rounded-xl bg-emerald-50 ring-1 ring-emerald-200 text-emerald-800 px-4 py-3 text-sm">
                    <x-icon name="check-circle" class="w-5 h-5 text-emerald-600" /><div>{{ session('status') }}</div>
                </div>
            @endif
            @if ($errors->any())
                <div class="mb-6 flex items-start gap-3 rounded-xl bg-red-50 ring-1 ring-red-200 text-red-800 px-4 py-3 text-sm">
                    <x-icon name="alert" class="w-5 h-5 text-red-600" />
                    <div>@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>
                </div>
            @endif

            @yield('content')
        </main>
    </div>
</div>
@endsection
