<?php

namespace App\Models;

use Database\Factories\PoolChangeLogFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One entry of the pool change audit log (Requirement 6; design "Data model" > pool_change_logs,
 * ADR-9, ADR-10).
 *
 * Append-only (6.4): updating or deleting an entry through the model throws here, and the SQLite
 * triggers in the migration refuse the UPDATE and DELETE statements that skip model events
 * (query builder, mass updates and deletes, raw SQL). No route edits or deletes an entry.
 *
 * Entries are only written by the pool change Action (task 9), which sets every column itself:
 * the actor and the IP come from the request, never from input.
 *
 * @property int $id
 * @property int $miner_id
 * @property int $user_id
 * @property string $old_pool_url
 * @property string $new_pool_url
 * @property string $ip_address
 * @property Carbon $created_at UTC
 */
#[Fillable(['miner_id', 'user_id', 'old_pool_url', 'new_pool_url', 'ip_address'])]
class PoolChangeLog extends Model
{
    /** @use HasFactory<PoolChangeLogFactory> */
    use HasFactory;

    /** The message of every refused change; the database triggers abort with the same words. */
    public const APPEND_ONLY = 'pool_change_logs is append-only';

    /** The table has created_at only. */
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException(self::APPEND_ONLY);
        });

        static::deleting(static function (): never {
            throw new LogicException(self::APPEND_ONLY);
        });
    }

    /** @return BelongsTo<Miner, $this> */
    public function miner(): BelongsTo
    {
        return $this->belongsTo(Miner::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }
}
