<?php

namespace App\Actions;

use App\Exceptions\PoolUrlChangedConcurrently;
use App\Models\Miner;
use App\Models\PoolChangeLog;
use App\Models\User;
use App\Support\PoolUrl;
use Illuminate\Support\Facades\DB;

/**
 * Change a miner's pool URL and write its audit entry, both or neither (4.1, 4.7, 6.1-6.3; design
 * "Components and interfaces" > Pool change, sequence "pool change", ADR-9, threat TH20).
 *
 * The caller has already authorised the change (MinerPolicy::update, as can:update,miner) and
 * validated the new URL (UpdateMinerPoolUrlRequest). Inside one database transaction it:
 *   1. reads the miner's current pool URL from the database, not from the model passed in;
 *   2. returns Unchanged, writing nothing, when the canonical forms are equal (4.7, 6.3);
 *   3. updates the miner only while its pool URL is still the value read in step 1, so a change
 *      made in between by another request is never overwritten, nor recorded with the wrong old
 *      value; when no row matches it throws PoolUrlChangedConcurrently;
 *   4. inserts the audit entry: actor, miner, old and new pool URL, client IP and the time in UTC.
 * Any exception rolls back both writes (6.2) and reaches the caller.
 *
 * The actor and the IP come from the caller (the signed-in user and $request->ip(), with no
 * trusted proxies, 6.5), never from input. Only pool_url (and updated_at) changes on the miner
 * (4.5). The Miner model passed in is not refreshed: the caller redirects.
 */
final class ChangeMinerPoolUrl
{
    public function handle(User $actor, Miner $miner, PoolUrl $newPoolUrl, string $ipAddress): PoolUrlChangeResult
    {
        $minerId = (int) $miner->getKey();

        return DB::transaction(function () use ($actor, $minerId, $newPoolUrl, $ipAddress): PoolUrlChangeResult {
            $current = Miner::query()->whereKey($minerId)->value('pool_url');

            // Miners cannot be deleted, so a missing row can only mean the miner went away while
            // this request ran: nothing to change.
            if (! is_string($current)) {
                throw PoolUrlChangedConcurrently::forMiner($minerId);
            }

            $new = $newPoolUrl->value;

            // Stored values are already canonical (the Miner mutator); parsing again only matters
            // for a row written some other way.
            if ((PoolUrl::tryParse($current)?->value ?? $current) === $new) {
                return PoolUrlChangeResult::Unchanged;
            }

            // A query-builder update: the value is already canonical, and no model event runs.
            $updated = Miner::query()
                ->whereKey($minerId)
                ->where('pool_url', $current)
                ->update(['pool_url' => $new]);

            if ($updated === 0) {
                throw PoolUrlChangedConcurrently::forMiner($minerId);
            }

            $entry = new PoolChangeLog([
                'miner_id' => $minerId,
                'user_id' => $actor->getKey(),
                'old_pool_url' => $current,
                'new_pool_url' => $new,
                'ip_address' => $ipAddress,
            ]);
            // Not fillable: only this Action says when a change happened. Always UTC (6.1); the app
            // timezone is UTC too (config/app.php), so the history page reads it back unchanged.
            $entry->created_at = now('UTC');
            $entry->save();

            return PoolUrlChangeResult::Changed;
        });
    }
}
