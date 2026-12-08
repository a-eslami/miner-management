@extends('layouts.app')

{{--
    2FA settings (2.1-2.4, 2.11; design "2FA settings page"). TwoFactorSettingsController passes
    $state (off, pending or on), $qrCodeSvg and $secretGroups (pending only) and $recoveryCodes (on
    only). Every form posts to one of Fortify's 2FA routes, which need a recent password
    confirmation, as this page does.

    Fortify puts the setup confirmation error in the named error bag
    "confirmTwoFactorAuthentication", which x-form-field and x-error-summary do not read (they use
    the default bag), so the code field and its summary are written out here with the same markup
    (design TD11): id="code", #code-error, aria-invalid and aria-describedby.

    The QR code is an SVG data URI in an <img>; the CSP allows data: images only (NFR-10). No inline
    script or style, and {{ }} escaping only.

    Keyboard walk-through (source order, after the header):
      off:     Set up two-factor authentication.
      pending: the error summary link if any, 6-digit code, Turn on two-factor authentication,
               Cancel setup. The QR code and setup key are not focusable; the key is plain text.
      on:      Recovery codes (Enter or Space opens it), Regenerate recovery codes,
               Disable two-factor authentication.
--}}

@php
    $confirmErrors = $errors->getBag('confirmTwoFactorAuthentication');
    $codeMessages = $confirmErrors->get('code');
    $status = session('status');
    $codesJustIssued = in_array($status, [
        \Laravel\Fortify\Fortify::TWO_FACTOR_AUTHENTICATION_CONFIRMED,
        \Laravel\Fortify\Fortify::RECOVERY_CODES_GENERATED,
    ], true);
@endphp

@section('title', ($confirmErrors->any() ? 'Error: ' : '').'Two-factor authentication')

@section('content')
    <div class="mx-auto max-w-3xl">
        <h1 class="mb-6 text-2xl font-bold sm:text-3xl">Two-factor authentication</h1>

        <x-status />

        @if ($confirmErrors->any())
            <div id="error-summary" role="alert" aria-labelledby="error-summary-title" tabindex="-1" autofocus
                 class="mb-6 rounded-control border-2 border-danger bg-danger-subtle p-4">
                <h2 id="error-summary-title" class="text-base font-bold text-ink">There is a problem</h2>
                <ul class="mt-2 space-y-1">
                    @foreach ($confirmErrors->getMessages() as $field => $messages)
                        @foreach ($messages as $message)
                            <li><a href="#{{ $field }}" class="inline-block py-0.5 font-semibold text-danger [overflow-wrap:anywhere] hover:text-danger">{{ $message }}</a></li>
                        @endforeach
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($state === 'off')
            <section data-two-factor-state="off" aria-labelledby="two-factor-off-title" class="card p-6 sm:p-8">
                <h2 id="two-factor-off-title" class="mb-2 text-xl font-bold">Two-factor authentication is off</h2>

                <p class="lede mb-6">
                    With two-factor authentication on, signing in takes your password and a 6-digit code
                    from an authenticator app on your phone. Someone who learns your password still
                    cannot sign in without the code.
                </p>

                <form method="POST" action="{{ route('two-factor.enable') }}">
                    @csrf

                    <button type="submit" class="btn btn-primary">Set up two-factor authentication</button>
                </form>
            </section>
        @elseif ($state === 'pending')
            <section data-two-factor-state="pending" aria-labelledby="two-factor-pending-title" class="card p-6 sm:p-8">
                <h2 id="two-factor-pending-title" class="mb-2 text-xl font-bold">Finish setting up two-factor authentication</h2>

                <p class="lede mb-8">Two-factor authentication is not on until you enter a code from your authenticator app below.</p>

                <h3 class="mb-3 flex items-center gap-3 text-lg font-bold"><span class="step-number" aria-hidden="true">1</span> Add your account to the authenticator app</h3>

                <div class="mb-8 flex flex-col gap-6 sm:flex-row sm:items-start">
                    <p class="flex-none">
                        <img src="data:image/svg+xml;base64,{{ base64_encode($qrCodeSvg) }}"
                             alt="QR code to add this account to an authenticator app. If you cannot scan it, enter the setup key below instead."
                             width="192" height="192" class="h-48 w-48 rounded-control border border-line bg-surface p-2" data-two-factor-qr-code>
                    </p>

                    <div class="min-w-0 flex-1">
                        <p class="mb-4">Scan this QR code with your authenticator app.</p>

                        <p class="mb-2">If you cannot scan the code, enter this setup key in the app instead:</p>

                        <p class="code-block text-lg select-all" data-two-factor-secret>{{ implode(' ', $secretGroups) }}</p>
                    </div>
                </div>

                <h3 class="mb-3 flex items-center gap-3 text-lg font-bold"><span class="step-number" aria-hidden="true">2</span> Enter the code the app shows</h3>

                <form method="POST" novalidate action="{{ route('two-factor.confirm') }}">
                    @csrf

                    <div @class([
                        'mb-5',
                        'border-s-4 border-danger ps-4' => $codeMessages !== [],
                    ])>
                        <label for="code" class="mb-1.5 block font-semibold text-ink">6-digit code from your authenticator app</label>

                        @if ($codeMessages !== [])
                            <p id="code-error" class="mb-1.5 font-semibold text-danger">
                                @foreach ($codeMessages as $message)
                                    <span class="block"><span class="sr-only">Error:</span> {{ $message }}</span>
                                @endforeach
                            </p>
                        @endif

                        <input
                            id="code"
                            name="code"
                            type="text"
                            inputmode="numeric"
                            autocomplete="one-time-code"
                            maxlength="6"
                            required
                            @if ($codeMessages !== []) aria-invalid="true" aria-describedby="code-error" @endif
                            class="block w-full max-w-48 px-3 py-2 font-mono tracking-widest"
                        >
                    </div>

                    <button type="submit" class="btn btn-primary">Turn on two-factor authentication</button>
                </form>

                <form method="POST" action="{{ route('two-factor.disable') }}" class="mt-8 flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-line pt-5">
                    @csrf
                    @method('DELETE')

                    <p class="lede text-sm">Not ready? Cancelling removes the key; you can start again later.</p>
                    <button type="submit" class="btn btn-secondary">Cancel setup</button>
                </form>
            </section>
        @else
            <section data-two-factor-state="on" aria-labelledby="two-factor-on-title" class="space-y-6">
                <div class="card p-6 sm:p-8">
                    <h2 id="two-factor-on-title" class="mb-2 text-xl font-bold">Two-factor authentication is on</h2>

                    <p class="lede">When you sign in, you are asked for a code from your authenticator app after your password.</p>
                </div>

                <div class="card p-6 sm:p-8">
                    <h3 class="mb-2 text-lg font-bold">Recovery codes</h3>

                    <p class="lede mb-4">
                        If you lose access to your authenticator app, sign in with one of these codes instead.
                        Each code works only once. Keep them somewhere safe, such as a password manager.
                    </p>

                    <details class="mb-6" data-recovery-codes @if ($codesJustIssued) open @endif>
                        <summary class="inline-flex min-h-control items-center">Recovery codes</summary>

                        <ul class="code-block mt-3 grid gap-x-6 gap-y-1 sm:grid-cols-2">
                            @foreach ($recoveryCodes as $recoveryCode)
                                <li>{{ $recoveryCode }}</li>
                            @endforeach
                        </ul>
                    </details>

                    <form method="POST" action="{{ route('two-factor.regenerate-recovery-codes') }}" class="border-t border-line pt-5">
                        @csrf

                        <p class="lede mb-3 text-sm">New codes replace all of the current ones.</p>

                        <button type="submit" class="btn btn-secondary">Regenerate recovery codes</button>
                    </form>
                </div>

                <div class="card p-6 sm:p-8">
                    <h3 class="mb-2 text-lg font-bold">Turn off two-factor authentication</h3>

                    <form method="POST" action="{{ route('two-factor.disable') }}">
                        @csrf
                        @method('DELETE')

                        <p class="lede mb-4">Signing in will then need only your email address and password.</p>

                        <button type="submit" class="btn btn-danger">Disable two-factor authentication</button>
                    </form>
                </div>
            </section>
        @endif
    </div>
@endsection
