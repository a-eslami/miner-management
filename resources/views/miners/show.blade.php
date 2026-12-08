@extends('layouts.app')

{{--
    One of the user's miners and its pool change history (6.6). MinerController@show passes $miner
    (already authorised by MinerPolicy) and $history: its audit entries, newest first, 25 per page
    (query parameter history_page). Times are shown in UTC, the app timezone.

    Pool URLs are escaped text, never links. The history is read-only: there is no form inside
    [data-pool-history] (6.4). The pool change form (task 9) sits above it, in its own section: it
    sends PATCH miners.pool-url.update with pool_url only, prefilled with the current value (or the
    value just refused). Its field follows design TD11 through x-form-field, and the error summary
    lists its errors. Markup hooks: [data-miner-details], [data-pool-change],
    form [data-pool-change-form], [data-pool-history], table [data-history-table],
    rows [data-history-row].

    Layout: details and the pool change form side by side from the lg breakpoint, stacked below
    it; the history table scrolls inside its own focusable, labelled region on narrow screens.
    Keyboard order after the header: Your miners (back), the error summary links if any, new pool
    URL, Change pool URL, the history table region, then the history page links.
--}}

@section('title', $miner->name)

@php
    // Old input is whatever the refused request held; anything but a string shows the current value.
    $oldPoolUrl = old('pool_url');
    $poolUrlValue = is_string($oldPoolUrl) ? $oldPoolUrl : $miner->pool_url;
@endphp

@section('content')
    <p class="mb-2 text-sm"><a href="{{ route('miners.index') }}">Your miners</a></p>

    <h1 class="mb-6 text-2xl font-bold [overflow-wrap:anywhere] sm:text-3xl">{{ $miner->name }}</h1>

    <x-status />

    <x-error-summary />

    <div class="mb-8 grid grid-cols-[minmax(0,1fr)] gap-6 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
        <section aria-labelledby="miner-details-title" class="card p-6">
            <h2 id="miner-details-title" class="mb-4 text-lg font-bold">Details</h2>

            <dl class="grid gap-x-4 gap-y-3 sm:grid-cols-[8rem_minmax(0,1fr)]" data-miner-details>
                <dt class="text-sm font-semibold text-ink-muted">Name</dt>
                <dd class="-mt-2 sm:mt-0" data-miner-name>{{ $miner->name }}</dd>
                <dt class="text-sm font-semibold text-ink-muted">IP address</dt>
                <dd class="-mt-2 sm:mt-0" data-miner-ip><code>{{ $miner->ip_address }}</code></dd>
                <dt class="text-sm font-semibold text-ink-muted">Pool URL</dt>
                <dd class="-mt-2 sm:mt-0" data-miner-pool-url><code>{{ $miner->pool_url }}</code></dd>
                <dt class="text-sm font-semibold text-ink-muted">Worker name</dt>
                <dd class="-mt-2 sm:mt-0" data-miner-worker><code>{{ $miner->worker_name }}</code></dd>
            </dl>
        </section>

        <section aria-labelledby="pool-change-title" class="card p-6" data-pool-change>
            <h2 id="pool-change-title" class="mb-2 text-lg font-bold">Change the pool URL</h2>

            <p class="lede mb-5">Only the pool URL changes. Each change is added to the history below, with the time, the old and new URL and your IP address.</p>

            <form method="POST" novalidate action="{{ route('miners.pool-url.update', $miner) }}" data-pool-change-form>
                @csrf
                @method('PATCH')

                <x-form-field name="pool_url" label="New pool URL, for example stratum+tcp://pool.example.com:3333" :value="$poolUrlValue" autocomplete="off" spellcheck="false" maxlength="255" class="font-mono" required />

                <button type="submit" class="btn btn-primary">Change pool URL</button>
            </form>
        </section>
    </div>

    <section aria-labelledby="pool-history-title" data-pool-history>
        <h2 id="pool-history-title" class="mb-3 text-xl font-bold">Pool change history</h2>

        @if ($history->total() === 0)
            <p class="card p-6 text-ink-muted" data-history-empty>The pool URL of this miner has not been changed yet.</p>
        @elseif ($history->isEmpty())
            {{-- A page number past the last page. --}}
            <p class="card p-6">There are no changes on this page. <a href="{{ $history->url(1) }}">Go to the newest changes</a>.</p>
        @else
            <div class="table-scroll" role="region" aria-labelledby="pool-history-caption" tabindex="0">
                <table class="data-table" data-history-table>
                    <caption id="pool-history-caption" class="sr-only">Pool URL changes, newest first</caption>
                    <thead>
                        <tr>
                            <th scope="col">Time (UTC)</th>
                            <th scope="col">Old pool URL</th>
                            <th scope="col">New pool URL</th>
                            <th scope="col">IP address</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($history as $entry)
                            @php($changedAt = $entry->created_at->toImmutable()->utc())
                            <tr data-history-row data-history-id="{{ $entry->id }}">
                                <td class="whitespace-nowrap"><time datetime="{{ $changedAt->toIso8601ZuluString() }}">{{ $changedAt->format('Y-m-d H:i:s') }}</time></td>
                                <td><code>{{ $entry->old_pool_url }}</code></td>
                                <td><code>{{ $entry->new_pool_url }}</code></td>
                                <td class="whitespace-nowrap"><code>{{ $entry->ip_address }}</code></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @include('miners.partials.pagination', ['paginator' => $history, 'label' => 'Pool change history pages'])
    </section>
@endsection
