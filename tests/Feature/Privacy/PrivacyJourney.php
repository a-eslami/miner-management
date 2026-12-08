<?php

namespace Tests\Feature\Privacy;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Support\FixedClockGoogle2FA;
use Tests\Support\ImageFixtures;
use Tests\Support\Totp;
use Tests\Support\TwoFactorHelpers;

/**
 * One account's whole life in the app, through the real routes, for the NFR-4 privacy tests
 * (task 15; design TS6 NFR-4a and NFR-4c, "Privacy review"):
 *
 *   register with password P -> confirm the password -> start 2FA (secret S) -> confirm with C1
 *   -> sign out -> a failed sign-in with W -> sign in with P -> a bad code X at the challenge
 *   -> the challenge with C2 -> sign out -> sign in with P -> the challenge with a recovery code R
 *   -> a refused upload holding ImageFixtures::MARKER -> an accepted polyglot upload
 *   -> a forced 500 from a route that exists only in the test and receives P, C2 and R.
 *
 * Sessions use the runtime driver, file (ADR-15), in a per-test directory. Every request comes
 * from a new browser that holds only the session cookie, as a separate PHP process would see it
 * (the SessionLifecycleTest pattern). Carbon is frozen and the TOTP engine is the fixed-clock one.
 *
 * The journey returns every value that must never be logged, so the tests can search for them.
 */
trait PrivacyJourney
{
    use TwoFactorHelpers;

    private const JOURNEY_NAME = 'Priya Journey';

    private const JOURNEY_EMAIL = 'priya.journey@example.com';

    /** P */
    private const JOURNEY_PASSWORD = 'quartz-lantern-58-harbor';

    /** W */
    private const JOURNEY_WRONG_PASSWORD = 'saffron-gable-19-ledger';

    private const JOURNEY_REMEMBER_TOKEN = 'privacy-remember-token-Vb7nQ2xK9mL4pR8tW1yC3dF6gH0jS5aZ2eU7iO4q';

    private const JOURNEY_IP = '203.0.113.58';

    private const JOURNEY_START = '2026-12-07 10:00:00 UTC';

    private const JOURNEY_REJECTED_NAME = 'priya-journey-refused.jpg';

    private const JOURNEY_ACCEPTED_NAME = 'priya-journey-accepted.png';

    /** The forced 500's exception message: neutral, so a leak can only come from the app. */
    private const JOURNEY_FAILURE = 'privacy-journey forced failure 4c1e';

    private const JOURNEY_FAILURE_ROUTE = '/__privacy/explode';

    private FixedClockGoogle2FA $journeyEngine;

    private string $journeySessionDirectory;

    private string $journeySessionCookie;

    /** @var array<string, true> every session ID seen: response cookies, events and session files */
    private array $journeySessionIds = [];

    protected function setUpPrivacyJourney(): void
    {
        config(['app.debug' => false]);

        $this->journeyEngine = $this->useFixedTwoFactorClock(self::JOURNEY_START);
        $this->journeySessionDirectory = $this->useFileSessions();
        $this->journeySessionCookie = (string) config('session.cookie');

        Storage::fake('profile_pictures');

        // The forced 500: the request carries the password and codes, and they reach a function
        // as arguments, so a stack trace that recorded arguments would hold them.
        Route::middleware(['web', 'auth'])
            ->post(self::JOURNEY_FAILURE_ROUTE, static fn (Request $request) => self::failWithSubmittedValues(
                (string) $request->input('password'),
                (string) $request->input('code'),
                (string) $request->input('recovery_code'),
            ))
            ->name('privacy.explode');

        // Every session ID that is live while an event is dispatched (before and after each
        // regeneration), in addition to the cookies the responses set.
        Event::listen('*', function (): void {
            $request = request();

            if ($request->hasSession() && $request->session()->isStarted()) {
                $this->journeySessionIds[$request->session()->getId()] = true;
            }
        });
    }

    /**
     * @return array{
     *     user: User,
     *     password: string,
     *     wrong_password: string,
     *     secret: string,
     *     setup_code: string,
     *     challenge_code: string,
     *     bad_code: string,
     *     recovery_code: string,
     *     recovery_codes: list<string>,
     *     remember_tokens: list<string>,
     *     session_ids: list<string>,
     *     uploads: list<string>,
     *     stored_picture: string,
     * }
     */
    protected function runPrivacyJourney(): array
    {
        $rememberTokens = [];
        $recoveryCodes = [];

        // Register (P). Registration signs the new user in.
        $id = $this->journeySessionId($this->journeyBrowser(null)->get(route('register'))->assertOk());
        $id = $this->journeySessionId($this->journeyBrowser($id)->post(route('register.store'), [
            'name' => self::JOURNEY_NAME,
            'email' => self::JOURNEY_EMAIL,
            'password' => self::JOURNEY_PASSWORD,
            'password_confirmation' => self::JOURNEY_PASSWORD,
        ])->assertRedirect(route('miners.index')));
        $user = $this->journeyUser();
        $this->assertAuthenticatedAs($user);

        // A remember token exists, so the test can show it never reaches a log (sign-out cycles it).
        DB::table('users')->where('id', $user->id)->update(['remember_token' => self::JOURNEY_REMEMBER_TOKEN]);
        $rememberTokens[] = self::JOURNEY_REMEMBER_TOKEN;

        // 2FA setup needs a recently confirmed password (2.11), then starts with a new secret S.
        $id = $this->journeySessionId($this->journeyBrowser($id)
            ->post(route('password.confirm.store'), ['password' => self::JOURNEY_PASSWORD])
            ->assertRedirect()
            ->assertSessionHasNoErrors());
        $id = $this->journeySessionId($this->journeyBrowser($id)
            ->post(route('two-factor.enable'))
            ->assertRedirect()
            ->assertSessionHasNoErrors());
        $user = $this->journeyUser();
        $secret = Totp::secret($user);
        array_push($recoveryCodes, ...$user->recoveryCodes());

        // Confirm with C1.
        $setupCode = Totp::code($user, $this->journeyEngine);
        $id = $this->journeySessionId($this->journeyBrowser($id)
            ->post(route('two-factor.confirm'), ['code' => $setupCode])
            ->assertRedirect()
            ->assertSessionHasNoErrors());
        $user = $this->journeyUser();
        $this->assertTrue($user->hasEnabledTwoFactorAuthentication(), 'C1 turned 2FA on.');

        // Sign out, then a failed sign-in with W.
        $id = $this->journeySignOut($id, $rememberTokens);
        $id = $this->journeySessionId($this->journeyBrowser($id)
            ->post(route('login.store'), ['email' => self::JOURNEY_EMAIL, 'password' => self::JOURNEY_WRONG_PASSWORD])
            ->assertSessionHasErrors('email'));
        $this->assertGuest();

        // Sign in with P: the challenge. C1's time step is used up (2.8), so the clock moves on.
        $id = $this->journeyPasswordStep($id);
        $this->journeyEngine->advance(1);
        $this->travel(30)->seconds();

        // A bad code X, then C2.
        $badCode = Totp::invalidCode($user, $this->journeyEngine);
        $id = $this->journeySessionId($this->journeyBrowser($id)
            ->post(route('two-factor.login.store'), ['code' => $badCode])
            ->assertSessionHasErrors('code'));
        $this->assertGuest();

        $challengeCode = Totp::code($user, $this->journeyEngine);
        $this->assertNotSame($setupCode, $challengeCode);
        $id = $this->journeySessionId($this->journeyBrowser($id)
            ->post(route('two-factor.login.store'), ['code' => $challengeCode])
            ->assertRedirect(route('miners.index')));
        $this->assertAuthenticatedAs($user);

        // Sign out, sign in with P, and pass the challenge with a recovery code R.
        $id = $this->journeySignOut($id, $rememberTokens);
        $id = $this->journeyPasswordStep($id);
        $recoveryCode = $recoveryCodes[0];
        $id = $this->journeySessionId($this->journeyBrowser($id)
            ->post(route('two-factor.login.store'), ['recovery_code' => $recoveryCode])
            ->assertRedirect(route('miners.index')));
        $this->assertAuthenticatedAs($user);
        $user = $this->journeyUser();
        $this->assertNotContains($recoveryCode, $user->recoveryCodes(), 'R was used up and replaced.');
        array_push($recoveryCodes, ...$user->recoveryCodes());

        // A refused upload: a real JPEG with PHP code (and the marker) in a comment segment.
        $refused = ImageFixtures::jpegWithCommentPayload();
        $this->assertStringContainsString(ImageFixtures::MARKER, $refused);
        $id = $this->journeySessionId($this->journeyBrowser($id)
            ->post(route('profile-pictures.store'), ['picture' => ImageFixtures::upload($refused, self::JOURNEY_REJECTED_NAME, 'image/jpeg')])
            ->assertSessionHasErrors('picture'));
        $this->assertSame([], Storage::disk('profile_pictures')->allFiles(), 'The refused upload was not stored.');

        // An accepted polyglot: a real PNG whose PHP payload is compressed in a zTXt chunk.
        $accepted = ImageFixtures::pngWithZtxtPayload();
        $id = $this->journeySessionId($this->journeyBrowser($id)
            ->post(route('profile-pictures.store'), ['picture' => ImageFixtures::upload($accepted, self::JOURNEY_ACCEPTED_NAME, 'image/png')])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Profile picture updated.'));
        $stored = Storage::disk('profile_pictures')->allFiles();
        $this->assertCount(1, $stored, 'The accepted upload was stored.');
        $storedPicture = (string) Storage::disk('profile_pictures')->get($stored[0]);
        $this->assertNotSame('', $storedPicture);

        // The forced 500, signed in, with P, C2 and R in the request body.
        $this->journeySessionId($this->journeyBrowser($id)
            ->post(self::JOURNEY_FAILURE_ROUTE, [
                'password' => self::JOURNEY_PASSWORD,
                'code' => $challengeCode,
                'recovery_code' => $recoveryCode,
            ])
            ->assertStatus(500));

        // The remember tokens the table holds now, and every session file's name (its ID).
        array_push($rememberTokens, ...DB::table('users')->whereNotNull('remember_token')->pluck('remember_token')->all());

        foreach ((array) scandir($this->journeySessionDirectory) as $file) {
            if (is_string($file) && is_file($this->journeySessionDirectory.'/'.$file)) {
                $this->journeySessionIds[$file] = true;
            }
        }

        return [
            'user' => $this->journeyUser(),
            'password' => self::JOURNEY_PASSWORD,
            'wrong_password' => self::JOURNEY_WRONG_PASSWORD,
            'secret' => $secret,
            'setup_code' => $setupCode,
            'challenge_code' => $challengeCode,
            'bad_code' => $badCode,
            'recovery_code' => $recoveryCode,
            'recovery_codes' => array_values(array_unique($recoveryCodes)),
            'remember_tokens' => array_values(array_unique($rememberTokens)),
            'session_ids' => array_keys($this->journeySessionIds),
            'uploads' => [$refused, $accepted],
            'stored_picture' => $storedPicture,
        ];
    }

    /** The journey's account, loaded with every column (strict model mode). */
    private function journeyUser(): User
    {
        return User::query()->where('email', self::JOURNEY_EMAIL)->sole();
    }

    /** The password step for the account with 2FA: the challenge, nobody signed in yet. */
    private function journeyPasswordStep(string $id): string
    {
        $id = $this->journeySessionId($this->journeyBrowser($id)
            ->post(route('login.store'), ['email' => self::JOURNEY_EMAIL, 'password' => self::JOURNEY_PASSWORD])
            ->assertRedirect(route('two-factor.login')));
        $this->assertGuest();

        return $id;
    }

    /**
     * Sign out and note the remember token the table holds afterwards.
     *
     * @param  list<string>  $rememberTokens
     */
    private function journeySignOut(string $id, array &$rememberTokens): string
    {
        $id = $this->journeySessionId($this->journeyBrowser($id)->post(route('logout'))->assertRedirect());
        $this->assertGuest();

        $token = DB::table('users')->where('email', self::JOURNEY_EMAIL)->value('remember_token');
        if (is_string($token) && $token !== '') {
            $rememberTokens[] = $token;
        }

        return $id;
    }

    /** A new browser that sends only the session cookie it is given, from the journey's IP. */
    private function journeyBrowser(?string $sessionId): static
    {
        $this->freshBrowser();
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $this->flushHeaders();
        $this->withServerVariables(['REMOTE_ADDR' => self::JOURNEY_IP]);

        return $sessionId === null ? $this : $this->withCookie($this->journeySessionCookie, $sessionId);
    }

    /** The session ID the response gave the browser, noted for the log search. */
    private function journeySessionId(TestResponse $response): string
    {
        $id = $response->getCookie($this->journeySessionCookie)?->getValue();
        $this->assertIsString($id, 'The response sets the session cookie.');
        $this->assertSame(40, strlen($id));

        $this->journeySessionIds[$id] = true;

        return $id;
    }

    private static function failWithSubmittedValues(string $password, string $code, string $recoveryCode): never
    {
        throw new RuntimeException(self::JOURNEY_FAILURE);
    }
}
