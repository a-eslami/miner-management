@extends('layouts.guest')

{{--
    Sign in (1.5, 1.6). Keyboard order: email, password, Sign in, Create an account. With errors, the
    error summary takes focus first and links to each field.
--}}

@section('title', 'Sign in')

@section('content')
    <h1 class="text-2xl font-bold">Sign in</h1>
    <p class="lede mt-1 mb-6">Sign in to manage your miners.</p>

    <x-status />
    <x-error-summary />

    <form method="POST" novalidate action="{{ route('login.store') }}">
        @csrf

        <x-form-field name="email" label="Email address" type="email" :value="old('email')" autocomplete="email" required />
        <x-form-field name="password" label="Password" type="password" autocomplete="current-password" required />

        <button type="submit" class="btn btn-primary mt-1 w-full">Sign in</button>
    </form>

    <p class="mt-6 border-t border-line pt-5 text-ink-muted">No account yet? <a href="{{ route('register') }}" class="font-semibold">Create an account</a></p>
@endsection
