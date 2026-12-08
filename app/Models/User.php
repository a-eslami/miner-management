<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * The 2FA columns (two_factor_secret, two_factor_recovery_codes, two_factor_confirmed_at) are
 * written only by Fortify's actions, through forceFill(), so they are not fillable. The secret and
 * the recovery codes are stored encrypted with the app key (2.12) and never serialised.
 *
 * profile_picture_path is written only by App\Actions\StoreProfilePicture, through forceFill(), so
 * it is not fillable either (TH02). It is hidden: the stored file name is never serialised.
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'profile_picture_path'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, TwoFactorAuthenticatable;

    /**
     * A new user has no profile picture. Declaring the default also means a model created in
     * memory (for example by a factory, then signed in without being read back) has the
     * attribute, so the navigation can read it under Model::shouldBeStrict().
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'profile_picture_path' => null,
    ];

    /**
     * The user's miners. Every list of miners is read through this relation, and a miner is only
     * ever created through it, so its owner always comes from the signed-in user (3.2, 3.7).
     *
     * @return HasMany<Miner, $this>
     */
    public function miners(): HasMany
    {
        return $this->hasMany(Miner::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }
}
