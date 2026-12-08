@extends('layouts.app')

{{--
    Password confirmation before a protected area (Fortify password.confirm). It uses the signed-in
    layout, so the form sits in a narrow card. Keyboard order after the header: password, Confirm.
--}}

@section('title', 'Confirm your password')

@section('content')
    <div class="card mx-auto max-w-form p-6 sm:p-8">
        <h1 class="text-2xl font-bold">Confirm your password</h1>

        <p class="lede mt-1 mb-6">This is a protected area. Enter your password to continue.</p>

        <x-error-summary />

        <form method="POST" novalidate action="{{ route('password.confirm.store') }}">
            @csrf

            <x-form-field name="password" label="Password" type="password" autocomplete="current-password" required />

            <button type="submit" class="btn btn-primary mt-1 w-full">Confirm</button>
        </form>
    </div>
@endsection
