<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requires the merchant to have re-entered their password recently before
 * changing where customer payments go. A stolen session cookie alone is then
 * not enough to add a UPI ID or switch the default account.
 */
class ConfirmPasswordForAccountChanges
{
    public function handle(Request $request, Closure $next): Response
    {
        $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);
        $timeout = (int) config('auth.account_change_password_timeout', 900);

        if (time() - $confirmedAt < $timeout) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Password confirmation required.'], 423);
        }

        // A form POST cannot be replayed after confirmation, so send the
        // merchant back to the page they were on.
        $return = $request->isMethod('GET')
            ? $request->fullUrl()
            : ($this->sameOriginPrevious($request) ?? route('accounts.index'));
        $request->session()->put('url.intended', $return);

        return redirect()->route('password.confirm')
            ->with('status', 'For your security, confirm your password before changing UPI accounts.');
    }

    private function sameOriginPrevious(Request $request): ?string
    {
        $previous = $request->session()->previousUrl();
        if (! $previous) {
            return null;
        }

        $root = rtrim($request->root(), '/');

        return str_starts_with($previous, $root.'/') || $previous === $root ? $previous : null;
    }
}
