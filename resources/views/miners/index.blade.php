@extends('layouts.app')

{{--
    The signed-in user's miners (3.7-3.9). MinerController@index passes $miners: the user's own
    miners, newest first, 25 per page.

    Markup hooks (design TD11): each miner is a <tr data-miner-row data-miner-id>, the list is
    [data-miner-list] and the empty state is [data-empty-state]. Pool URLs are escaped text, never
    links. {{ }} escaping only; no inline script or style.

    Narrow screens: the table keeps its columns and scrolls inside its own region (focusable and
    labelled by the caption), so the page itself never scrolls sideways.
    Keyboard order after the header: Add a miner, the table region, each miner's name link,
    then the page links.
--}}

@section('title', 'Your miners')

@section('content')
    <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
        <h1 class="text-2xl font-bold sm:text-3xl">Your miners</h1>

        @if ($miners->total() > 0)
            <a href="{{ route('miners.create') }}" class="btn btn-primary">Add a miner</a>
        @endif
    </div>

    <x-status />

    @if ($miners->total() === 0)
        {{-- 3.8 --}}
        <div class="card mx-auto max-w-xl px-6 py-10 text-center sm:px-10" data-empty-state>
            <span class="brand-mark mx-auto mb-4 block" aria-hidden="true"></span>
            <h2 class="text-xl font-bold">No miners yet</h2>
            <p class="lede mt-2 mb-6">You have not added any miners yet. Add one with its IP address, pool URL and worker name to keep track of it here.</p>
            <p><a href="{{ route('miners.create') }}" class="btn btn-primary">Add your first miner</a></p>
        </div>
    @else
        @if ($miners->isEmpty())
            {{-- A page number past the last page. --}}
            <p class="card p-6">There are no miners on this page. <a href="{{ $miners->url(1) }}">Go to the first page</a>.</p>
        @else
            <div class="table-scroll" role="region" aria-labelledby="miner-list-caption" tabindex="0">
                <table class="data-table" data-miner-list>
                    <caption id="miner-list-caption" class="sr-only">Your miners, newest first</caption>
                    <thead>
                        <tr>
                            <th scope="col">Name</th>
                            <th scope="col">IP address</th>
                            <th scope="col">Pool URL</th>
                            <th scope="col">Worker name</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($miners as $miner)
                            <tr data-miner-row data-miner-id="{{ $miner->id }}">
                                <th scope="row"><a href="{{ route('miners.show', $miner) }}" class="font-semibold">{{ $miner->name }}</a></th>
                                <td class="whitespace-nowrap"><code>{{ $miner->ip_address }}</code></td>
                                <td><code>{{ $miner->pool_url }}</code></td>
                                <td><code>{{ $miner->worker_name }}</code></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @include('miners.partials.pagination', ['paginator' => $miners, 'label' => 'Miner list pages'])
    @endif
@endsection
