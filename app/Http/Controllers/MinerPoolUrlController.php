<?php

namespace App\Http\Controllers;

use App\Actions\ChangeMinerPoolUrl;
use App\Actions\PoolUrlChangeResult;
use App\Exceptions\PoolUrlChangedConcurrently;
use App\Http\Requests\UpdateMinerPoolUrlRequest;
use App\Models\Miner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

/**
 * PATCH /miners/{miner}/pool-url (miners.pool-url.update): change a miner's pool URL (4.1, 4.3-4.8,
 * Requirement 6; design "API contracts", sequence "pool change").
 *
 * By the time this runs, the route middleware has signed the user in (auth, 4.4), counted the
 * request (throttle:pool-change, 4.8), found the miner (bindings) and checked that the user owns
 * it (can:update,miner, 4.3); the Form Request has validated `pool_url` (4.6). The Action does the
 * change and its audit entry in one transaction.
 */
final class MinerPoolUrlController extends Controller
{
    public const CHANGED = 'Pool URL changed.';

    public const UNCHANGED = 'The pool URL is the same as before. Nothing changed.';

    public function __invoke(UpdateMinerPoolUrlRequest $request, Miner $miner, ChangeMinerPoolUrl $changeMinerPoolUrl): RedirectResponse
    {
        try {
            $result = $changeMinerPoolUrl->handle($request->user(), $miner, $request->poolUrl(), (string) $request->ip());
        } catch (PoolUrlChangedConcurrently) {
            // Like a validation error: back to the form with a pool_url error and the input kept
            // (422 JSON for a JSON request), never a 500.
            throw ValidationException::withMessages(['pool_url' => PoolUrlChangedConcurrently::MESSAGE]);
        }

        return redirect()
            ->route('miners.show', $miner)
            ->with('status', $result === PoolUrlChangeResult::Changed ? self::CHANGED : self::UNCHANGED);
    }
}
