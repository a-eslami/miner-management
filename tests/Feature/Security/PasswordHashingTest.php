<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * NFR-1b: passwords are stored only as Argon2id hashes, so passwords longer than 72 bytes are
 * checked in full (task 11c; design TS6 NFR-1b, ADR-34; traceability rows NFR-1b and the NFR-1
 * Argon2id amendment). Accounts are created through POST /register, as a user would.
 *
 * bcrypt reads only the first 72 bytes of a password; Argon2id reads all of it. The long-password
 * test signs in with just the first 72 bytes, which bcrypt would accept.
 */
final class PasswordHashingTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'violet-anchor-47-maple';

    /**
     * 100 ASCII characters (100 bytes), not on the common-password list. The first 72 bytes are a
     * complete password of their own; the last 28 differ from anything before them.
     */
    private const LONG_PASSWORD = 'minertest-long-passphrase-orbit-quartz-lantern-meadow-cobalt-ember-72b|tail-sequoia-harbor-0451-wxyz';

    #[Group('req-nfr1')]
    #[Group('req-nfr1b')]
    public function test_nfr1_password_hashed_with_argon2id(): void
    {
        $this->assertSame('argon2id', config('hashing.driver'));

        $user = $this->register('hash@example.com', self::PASSWORD);
        $raw = (string) DB::table('users')->where('id', $user->id)->value('password');

        $this->assertNotSame(self::PASSWORD, $raw, 'Not stored as sent.');
        $this->assertStringNotContainsString(self::PASSWORD, $raw);
        $this->assertSame('argon2id', password_get_info($raw)['algoName']);
        $this->assertStringStartsWith('$argon2id$', $raw);
        $this->assertTrue(Hash::check(self::PASSWORD, $raw));
        $this->assertFalse(Hash::check(self::PASSWORD.'x', $raw), 'Control: a different password does not match.');

        // A second account with the same password gets a different hash (a random salt).
        $other = $this->register('hash-2@example.com', self::PASSWORD);
        $this->assertNotSame($raw, DB::table('users')->where('id', $other->id)->value('password'));
    }

    #[Group('req-nfr1')]
    #[Group('req-nfr1b')]
    public function test_nfr1_password_longer_than_72_bytes_checked_in_full(): void
    {
        $prefix = substr(self::LONG_PASSWORD, 0, 72);
        $this->assertSame(100, strlen(self::LONG_PASSWORD));
        $this->assertSame(72, strlen($prefix));
        $this->assertNotSame(self::LONG_PASSWORD, $prefix);

        $user = $this->register('long@example.com', self::LONG_PASSWORD);
        $raw = (string) DB::table('users')->where('id', $user->id)->value('password');
        $this->assertSame('argon2id', password_get_info($raw)['algoName']);
        $this->assertFalse(Hash::check($prefix, $raw), 'The first 72 bytes alone do not match the stored hash.');

        // Over HTTP: the first 72 bytes are refused, the full password signs in.
        $this->freshBrowser();
        $this->assertGuest();
        $this->post(route('login.store'), ['email' => 'long@example.com', 'password' => $prefix])
            ->assertRedirect();
        $this->assertArrayHasKey('email', $this->flashedErrors(), 'The sign-in form reports the failure.');
        $this->assertGuest();

        $this->freshBrowser();
        $this->post(route('login.store'), ['email' => 'long@example.com', 'password' => self::LONG_PASSWORD])
            ->assertRedirect(route('miners.index'));
        $this->assertAuthenticatedAs($user);
    }

    /** POST /register; the new user is signed in, then the browser is reset to a guest one. */
    private function register(string $email, string $password): User
    {
        $this->freshBrowser();
        $this->post(route('register.store'), [
            'name' => 'Hash Example',
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertRedirect(route('miners.index'));

        $user = User::query()->where('email', $email)->sole();
        $this->assertAuthenticatedAs($user);

        return $user;
    }
}
