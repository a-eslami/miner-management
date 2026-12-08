@extends('layouts.guest')

{{--
    The second sign-in step for an account with 2FA (2.5-2.9; Fortify's two-factor.login routes).
    Two forms post to the same route, each with one field: Fortify checks recovery_code first,
    then code. The recovery code form is in a <details> element, so switching needs no script; it
    is open when its field has an error. Codes are never refilled (dontFlash in bootstrap/app.php).

    Keyboard order: code, Sign in, the recovery code disclosure (Enter or Space opens it), then,
    when open, recovery code and Sign in with a recovery code, and last Back to sign in.
--}}

@section('title', 'Two-factor authentication')

@section('content')
    <h1 class="text-2xl font-bold">Two-factor authentication</h1>

    <p class="lede mt-1 mb-6">Your account has two-factor authentication. To finish signing in, enter the code from your authenticator app.</p>

    <x-error-summary />

    <form method="POST" novalidate action="{{ route('two-factor.login.store') }}">
        @csrf

        <x-form-field name="code" label="6-digit code from your authenticator app" inputmode="numeric" autocomplete="one-time-code" maxlength="6" class="font-mono tracking-widest" required />

        <button type="submit" class="btn btn-primary mt-1 w-full">Sign in</button>
    </form>

    <details class="mt-6 rounded-control border border-line bg-canvas px-4 py-3" @if ($errors->has('recovery_code')) open @endif>
        <summary class="py-1">Lost access to your authenticator app? Use a recovery code</summary>

        <p class="mt-3 text-ink-muted">Enter one of the recovery codes you saved when you turned on two-factor authentication. Each code works only once.</p>

        <form method="POST" novalidate action="{{ route('two-factor.login.store') }}" class="mt-4">
            @csrf

            <x-form-field name="recovery_code" label="Recovery code" autocomplete="off" spellcheck="false" autocapitalize="none" class="font-mono" required />

            <button type="submit" class="btn btn-secondary w-full">Sign in with a recovery code</button>
        </form>
    </details>

    <p class="mt-6 border-t border-line pt-5"><a href="{{ route('login') }}">Back to sign in</a></p>
@endsection
