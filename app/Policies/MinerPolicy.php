<?php

namespace App\Policies;

use App\Models\Miner;
use App\Models\User;
use App\Support\SecurityLog;
use Illuminate\Auth\Access\Response;

/**
 * Only a miner's owner may see or change it (4.2, 4.3; design "Security" > Ownership, ADR-12,
 * threat TH01).
 *
 * Applied as route middleware (can:view,miner and can:update,miner) after route-model
 * binding. Another user's miner is denied as 404, and the uniform 404 renderer (bootstrap/app.php)
 * makes that response identical to the one for a miner that does not exist, so sequential IDs do
 * not reveal which miners exist. Only the denial for another user's miner is logged (NFR-5): a
 * missing miner never reaches the policy.
 *
 * Linked to Miner through #[UsePolicy] on the model (Laravel's name guessing would also find it).
 */
final class MinerPolicy
{
    public function view(User $user, Miner $miner): Response
    {
        return $this->ownerOnly($user, $miner);
    }

    public function update(User $user, Miner $miner): Response
    {
        return $this->ownerOnly($user, $miner);
    }

    private function ownerOnly(User $user, Miner $miner): Response
    {
        // Compares the foreign key with the user's ID; no query, no lazy loading.
        if ($miner->user()->is($user)) {
            return Response::allow();
        }

        SecurityLog::record(SecurityLog::MINER_ACCESS_DENIED, 'not_owner', userId: $user->id, minerId: $miner->id);

        return Response::denyAsNotFound();
    }
}
