<?php

namespace Tests\Feature\Audit;

use App\Models\Miner;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Helpers for the Requirement 6 traceability tests (task 13c): send a pool change the way the
 * miner page's form does, and read raw database values, so no assertion goes through the models
 * under test.
 */
trait InteractsWithAuditLog
{
    /**
     * PATCH miners.pool-url.update from the miner page, as $user (null: a visitor who is not
     * signed in), with REMOTE_ADDR $ip and any extra headers.
     *
     * withServerVariables() replaces the server variables (design "Shared harness API"), so the
     * address is set again on every call.
     *
     * @param  array<string, mixed>  $extra  other fields sent along
     * @param  array<string, string>  $headers
     */
    protected function changePoolUrl(?User $user, Miner|int $miner, mixed $poolUrl, string $ip, array $extra = [], array $headers = [], bool $json = false): TestResponse
    {
        if ($user !== null) {
            $this->actingAs($user);
        }

        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->withHeaders($headers)
            ->from(route('miners.show', $miner));

        $data = ['pool_url' => $poolUrl] + $extra;

        $response = $json
            ? $this->patchJson(route('miners.pool-url.update', $miner), $data)
            : $this->patch(route('miners.pool-url.update', $miner), $data);

        $this->flushHeaders();

        return $response;
    }

    /** @return array<string, mixed> the miner's whole row as stored */
    protected function rawMiner(Miner $miner): array
    {
        return (array) DB::table('miners')->where('id', $miner->id)->first();
    }

    protected function rawPoolUrl(Miner $miner): mixed
    {
        return DB::table('miners')->where('id', $miner->id)->value('pool_url');
    }

    protected function auditCount(): int
    {
        return DB::table('pool_change_logs')->count();
    }

    /** @return list<array<string, mixed>> every audit row as stored, by id */
    protected function rawEntries(): array
    {
        return DB::table('pool_change_logs')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
    }

    protected function document(TestResponse $response): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    }
}
