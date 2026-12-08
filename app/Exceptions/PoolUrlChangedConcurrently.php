<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The miner's pool URL changed between the moment ChangeMinerPoolUrl read it and its conditional
 * update: another request changed it first (design "Components and interfaces" > Pool change,
 * threat TH20). Nothing was written; the Action's transaction was rolled back.
 *
 * MinerPoolUrlController turns it into a `pool_url` field error with MESSAGE, never a 500. The
 * exception message holds the miner ID only, never a pool URL.
 */
final class PoolUrlChangedConcurrently extends RuntimeException
{
    /** The field error the user sees (design "Error handling" > Concurrent pool change). */
    public const MESSAGE = "This miner's pool URL changed while you were editing. Check the current value and try again.";

    public static function forMiner(int $minerId): self
    {
        return new self('The pool URL of miner '.$minerId.' changed during the update; nothing was written.');
    }
}
