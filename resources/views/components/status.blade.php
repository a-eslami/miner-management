{{--
    The flashed status message after a successful action (design "Views and components").
    Fortify flashes fixed status codes after its 2FA actions; they are shown as sentences. Any other
    status is shown as it was flashed, escaped.
--}}
@php
    $status = session('status');

    $messages = [
        \Laravel\Fortify\Fortify::TWO_FACTOR_AUTHENTICATION_ENABLED => 'Two-factor authentication is not on yet. Add the account to your authenticator app, then enter a code from the app to finish.',
        \Laravel\Fortify\Fortify::TWO_FACTOR_AUTHENTICATION_CONFIRMED => 'Two-factor authentication is now on. Save your recovery codes somewhere safe.',
        \Laravel\Fortify\Fortify::TWO_FACTOR_AUTHENTICATION_DISABLED => 'Two-factor authentication is now off.',
        \Laravel\Fortify\Fortify::RECOVERY_CODES_GENERATED => 'New recovery codes were generated. The old codes no longer work.',
    ];
@endphp

@if (is_string($status) && $status !== '')
    <p role="status" class="mb-6 rounded-control border-s-4 border-success bg-success-subtle px-4 py-3 text-ink" data-status="{{ $status }}">{{ $messages[$status] ?? $status }}</p>
@endif
