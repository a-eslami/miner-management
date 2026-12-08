<?php

namespace App\Models;

use App\Policies\MinerPolicy;
use App\Support\PoolUrl;
use Database\Factories\MinerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A mining machine owned by one user (Requirement 3; design "Data model" > miners).
 *
 * user_id is not fillable (3.2, threat TH02): a miner is only ever created through its owner's
 * relation, $user->miners()->create(...), which sets the owner from the signed-in user. Every
 * read of a single miner goes through MinerPolicy (4.2, ADR-12).
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string $ip_address
 * @property string $pool_url the canonical form (App\Support\PoolUrl::$value)
 * @property string $worker_name
 */
#[Fillable(['name', 'ip_address', 'pool_url', 'worker_name'])]
#[UsePolicy(MinerPolicy::class)]
class Miner extends Model
{
    /** @use HasFactory<MinerFactory> */
    use HasFactory;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<PoolChangeLog, $this> */
    public function poolChangeLogs(): HasMany
    {
        return $this->hasMany(PoolChangeLog::class);
    }

    /**
     * Only the canonical form is ever stored (5.6, assumption A3), so "the same pool URL" (4.7) is a
     * plain comparison. A value that is not a valid pool URL throws InvalidArgumentException: the
     * Form Requests validate with StratumPoolUrl first, so this is a last line of defence.
     *
     * @return Attribute<string, string>
     */
    protected function poolUrl(): Attribute
    {
        return Attribute::make(
            set: static fn (mixed $value): string => PoolUrl::parse($value)->value,
        );
    }
}
