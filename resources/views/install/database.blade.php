@extends('install.layout')
@php $step = 2; @endphp

@section('content')
<p class="installer-kicker">Step 2 · Database</p>
<h1 class="mt-2 text-2xl font-bold text-slate-950 sm:text-3xl">Connect your database</h1>
<p class="mt-2 text-sm leading-6 text-slate-500">Enter the MySQL credentials provided by your hosting provider.</p>

<form method="POST" action="{{ route('install.database.save') }}" class="mt-6 space-y-5">
    @csrf

    @if (config('installer.require_setup_token'))
    <div>
        <label class="label">Server setup authorization token</label>
        <input type="password" name="setup_token" class="input" autocomplete="off" required>
        <div class="mt-1 text-xs text-slate-500">@include('install.token-help')</div>
    </div>
    @endif
    <label class="flex items-start gap-2 text-sm text-slate-600"><input type="checkbox" name="license_acceptance" value="1" required class="mt-1"> <span>I have reviewed the included LICENSE file.</span></label>

    <div>
        <label class="label">App Name</label>
        <input type="text" name="app_name" value="{{ old('app_name', 'UPI Gateway') }}" class="input" required>
    </div>

    <div>
        <label class="label">App URL</label>
        <input type="url" name="app_url" value="{{ old('app_url', $detectedAppUrl ?? 'http://localhost') }}" class="input" placeholder="https://yourdomain.com" required>
        <div class="mt-1 text-xs text-slate-500">Auto-detected application URL. Ensure this includes HTTPS and any subdirectory path.</div>
    </div>

    <input type="hidden" name="db_connection" value="mysql">
    <div class="installer-note flex items-start gap-3 px-4 py-3.5 text-sm leading-6 text-slate-600">
        <x-icon name="shield" class="mt-0.5 h-4 w-4 shrink-0 text-brand-600" />
        MySQL is required. Enter the credentials for your application database.
    </div>

    <div id="mysql_fields" class="space-y-4">
        <div class="grid gap-3 sm:grid-cols-3">
            <div class="sm:col-span-2">
                <label class="label">Host</label>
                <input type="text" name="db_host" value="{{ old('db_host', '127.0.0.1') }}" class="input" placeholder="127.0.0.1">
            </div>
            <div>
                <label class="label">Port</label>
                <input type="text" name="db_port" value="{{ old('db_port', '3306') }}" class="input" placeholder="3306">
            </div>
        </div>
        <div>
            <label class="label">Database Name</label>
            <input type="text" name="db_database" value="{{ old('db_database', 'upi_gateway') }}" class="input" placeholder="upi_gateway">
        </div>
        <div class="grid gap-3 sm:grid-cols-2">
            <div>
                <label class="label">Username</label>
                <input type="text" name="db_username" value="{{ old('db_username', 'root') }}" class="input">
            </div>
            <div>
                <label class="label">Password</label>
                <input type="password" name="db_password" autocomplete="new-password" class="input">
            </div>
        </div>
    </div>

    <div class="space-y-3 border-t pt-5">
        <h2 class="font-semibold text-slate-900">Application services</h2>
        <p class="text-xs text-slate-500">Production mode, debug off and a new encryption key are set automatically. Choose service drivers; workers and mail delivery must be checked after installation.</p>
        <div class="grid gap-3 sm:grid-cols-2">
            <label class="text-sm">Session storage <select name="session_driver" class="input"><option value="database">Database</option><option value="file">File</option></select></label>
            <label class="text-sm">Cache storage <select name="cache_store" class="input"><option value="database">Database</option><option value="file">File</option></select></label>
            <label class="text-sm">Queue <select name="queue_connection" class="input"><option value="database">Database</option><option value="redis">Redis</option></select></label>
            <label class="text-sm">Mail <select name="mail_mailer" class="input"><option value="log">Log only</option><option value="smtp">SMTP</option></select></label>
        </div>
        <p class="text-xs text-slate-500">For SMTP, enter a host, port and sender address. Leave these blank for log-only mail.</p>
        <div class="grid gap-3 sm:grid-cols-2">
            <input class="input" name="mail_host" placeholder="SMTP host" value="{{ old('mail_host') }}">
            <input class="input" name="mail_port" placeholder="SMTP port" value="{{ old('mail_port') }}">
            <input class="input" name="mail_username" placeholder="SMTP username" value="{{ old('mail_username') }}">
            <input class="input" type="password" name="mail_password" placeholder="SMTP password" autocomplete="off">
            <input class="input sm:col-span-2" type="email" name="mail_from_address" placeholder="Sender email" value="{{ old('mail_from_address') }}">
        </div>
    </div>

    @if ($errors->any())
        <div class="flex items-start gap-3 rounded-xl bg-red-50 ring-1 ring-red-200 px-4 py-3.5 text-sm leading-6 text-red-700">
            <x-icon name="alert" class="mt-0.5 h-4 w-4 shrink-0" /><span>{{ $errors->first() }}</span>
        </div>
    @endif

    <button type="submit" class="btn btn-primary w-full justify-center py-2.5">
        Test connection and continue <x-icon name="arrow-right" class="w-4 h-4" />
    </button>
</form>
@endsection
