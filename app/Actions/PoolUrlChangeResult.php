<?php

namespace App\Actions;

/** What ChangeMinerPoolUrl did. */
enum PoolUrlChangeResult
{
    /** The miner has the new pool URL and one audit entry records the change (4.1, 6.1). */
    case Changed;

    /** The new pool URL is the same as the current one: nothing was written (4.7, 6.3). */
    case Unchanged;
}
