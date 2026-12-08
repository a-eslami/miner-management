@extends('layouts.app')

{{--
    Add a miner (3.1-3.6). Posts to miners.store; StoreMinerRequest validates and the owner is
    always the signed-in user. Fields follow design TD11 through x-form-field: id and name are the
    field name, a visible label, and on error #<field>-error with aria-invalid and aria-describedby;
    the error summary links to each field.

    Keyboard order after the header: Your miners (back), then the error summary links if any, name,
    IP address, pool URL, worker name, Add miner, Cancel.
--}}

@section('title', 'Add a miner')

@section('content')
    <div class="mx-auto max-w-2xl">
        <p class="mb-2 text-sm"><a href="{{ route('miners.index') }}">Your miners</a></p>

        <h1 class="mb-6 text-2xl font-bold sm:text-3xl">Add a miner</h1>

        <x-error-summary />

        <form method="POST" novalidate action="{{ route('miners.store') }}" class="card p-6 sm:p-8" data-miner-form>
            @csrf

            <x-form-field name="name" label="Name (up to 100 characters)" :value="old('name')" autocomplete="off" maxlength="100" required />
            <x-form-field name="ip_address" label="IP address (IPv4 or IPv6)" :value="old('ip_address')" autocomplete="off" spellcheck="false" maxlength="45" class="font-mono" required />
            <x-form-field name="pool_url" label="Pool URL, for example stratum+tcp://pool.example.com:3333" :value="old('pool_url')" autocomplete="off" spellcheck="false" maxlength="255" class="font-mono" required />
            <x-form-field name="worker_name" label="Worker name (letters, digits, dots, underscores and hyphens; up to 64 characters)" :value="old('worker_name')" autocomplete="off" spellcheck="false" maxlength="64" class="font-mono" required />

            <div class="mt-2 flex flex-wrap items-center gap-3 border-t border-line pt-5">
                <button type="submit" class="btn btn-primary">Add miner</button>
                <a href="{{ route('miners.index') }}" class="btn btn-secondary">Cancel</a>
            </div>
        </form>
    </div>
@endsection
