<?php

namespace Tests\Feature\Auth;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\Hash;

/**
 * The application's hasher, counting every password check (task 11b; 1.7, 10.5 "without checking
 * the password").
 *
 * Every sign-in path checks the password through the user provider's hasher: Fortify's
 * RedirectIfTwoFactorAuthenticatable and the session guard's attempt() both end in
 * EloquentUserProvider::validateCredentials(), which calls check(). The provider takes the hasher
 * from the container ("hash") when the guard is built, and freshBrowser() forgets the guards, so
 * every later request in the test uses this one. Counting check() calls proves the password was or
 * was not checked, whatever events the code fires.
 */
final class CountingHasher implements Hasher
{
    public int $checks = 0;

    private function __construct(private readonly Hasher $inner) {}

    /** Wrap the bound hasher and bind the wrapper in its place, for the facade too. */
    public static function install(Application $app): self
    {
        $counter = new self($app->make('hash'));

        $app->instance('hash', $counter);
        Hash::clearResolvedInstance();

        return $counter;
    }

    public function info($hashedValue)
    {
        return $this->inner->info($hashedValue);
    }

    public function make(#[\SensitiveParameter] $value, array $options = [])
    {
        return $this->inner->make($value, $options);
    }

    public function check(#[\SensitiveParameter] $value, $hashedValue, array $options = [])
    {
        $this->checks++;

        return $this->inner->check($value, $hashedValue, $options);
    }

    public function needsRehash($hashedValue, array $options = [])
    {
        return $this->inner->needsRehash($hashedValue, $options);
    }

    /**
     * The HashManager methods outside the contract (isHashed(), verifyConfiguration(), driver()),
     * used by the "hashed" model cast.
     *
     * @param  array<int, mixed>  $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->inner->{$method}(...$parameters);
    }
}
