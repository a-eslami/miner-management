<?php

namespace Tests\Feature\PoolChangeSmoke;

use App\Models\Miner;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Helpers for the task 9 pool change tests: send a change the way the miner page's form does, and
 * read the raw database values the assertions compare.
 */
trait InteractsWithPoolChanges
{
    /** The client address of every request unless a test says otherwise (RFC 5737). */
    protected const CLIENT_IP = '203.0.113.7';

    /**
     * PATCH miners.pool-url.update as $user from the miner page, with REMOTE_ADDR $ip.
     *
     * @param  Miner|int  $miner  a miner, or the ID of one that may not exist
     * @param  array<string, mixed>  $extra  other fields sent along
     */
    protected function changePoolUrl(User $user, Miner|int $miner, mixed $poolUrl, array $extra = [], string $ip = self::CLIENT_IP, bool $json = false): TestResponse
    {
        $this->actingAs($user)
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->from(route('miners.show', $miner));

        $data = ['pool_url' => $poolUrl] + $extra;

        return $json
            ? $this->patchJson(route('miners.pool-url.update', $miner), $data)
            : $this->patch(route('miners.pool-url.update', $miner), $data);
    }

    /** The miner's pool_url column as stored. */
    protected function rawPoolUrl(Miner $miner): mixed
    {
        return DB::table('miners')->where('id', $miner->id)->value('pool_url');
    }

    /** @return array<string, mixed> the miner's whole row as stored */
    protected function rawMiner(Miner $miner): array
    {
        return (array) DB::table('miners')->where('id', $miner->id)->first();
    }

    protected function auditCount(): int
    {
        return DB::table('pool_change_logs')->count();
    }

    protected function document(TestResponse $response): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    }
}
