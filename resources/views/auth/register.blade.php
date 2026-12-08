@extends('layouts.guest')

{{--
    Create an account (1.1-1.3). Keyboard order: name, email, password, confirm password, Create
    account, Sign in. The password rule is part of the visible label, so it is read with the field.
--}}

@section('title', 'Create an account')

@section('content')
    <h1 class="text-2xl font-bold">Create an account</h1>
    <p class="lede mt-1 mb-6">Keep track of your miners and their pools.</p>

    <x-error-summary />

    <form method="POST" novalidate action="{{ route('register.store') }}">
        @csrf

        <x-form-field name="name" label="Name" :value="old('name')" autocomplete="name" maxlength="255" required />
        <x-form-field name="email" label="Email address" type="email" :value="old('email')" autocomplete="email" maxlength="255" required />
        <x-form-field name="password" label="Password (at least 12 characters, not a common password)" type="password" autocomplete="new-password" minlength="12" required />
        <x-form-field name="password_confirmation" label="Confirm password" type="password" autocomplete="new-password" required />

        <button type="submit" class="btn btn-primary mt-1 w-full">Create account</button>
    </form>

    <p class="mt-6 border-t border-line pt-5 text-ink-muted">Already registered? <a href="{{ route('login') }}" class="font-semibold">Sign in</a></p>
@endsection
