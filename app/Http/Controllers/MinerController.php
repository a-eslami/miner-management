<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreMinerRequest;
use App\Models\Miner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The signed-in user's miners: list, add and show (Requirement 3, 4.2, 6.6; design "API contracts"
 * > App routes).
 *
 * Every route is behind `auth`. Lists are read through $request->user()->miners(), so they only
 * ever hold the user's own miners (3.7). The show route also has can:view,miner: MinerPolicy turns
 * another user's miner into the same 404 as a missing one (4.2, ADR-12).
 */
final class MinerController extends Controller
{
    public const PER_PAGE = 25;

    /** The query parameter of the history pages on the miner page. */
    public const HISTORY_PAGE = 'history_page';

    /** 3.7-3.9: the user's miners, newest first, 25 per page; an empty state when there are none. */
    public function index(Request $request): View
    {
        $miners = $request->user()->miners()->latest('id')->paginate(self::PER_PAGE);

        return view('miners.index', ['miners' => $miners]);
    }

    public function create(): View
    {
        return view('miners.create');
    }

    /** 3.1, 3.2: the owner is the signed-in user, whatever the request says. */
    public function store(StoreMinerRequest $request): RedirectResponse
    {
        $request->user()->miners()->create($request->minerAttributes());

        return redirect()->route('miners.index')->with('status', 'Miner added.');
    }

    /** 6.6: the miner and its pool change history, newest first, 25 per page. */
    public function show(Miner $miner): View
    {
        $history = $miner->poolChangeLogs()->latest('id')->paginate(self::PER_PAGE, ['*'], self::HISTORY_PAGE);

        return view('miners.show', ['miner' => $miner, 'history' => $history]);
    }
}
