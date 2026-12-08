<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Support\SecurityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Fortify\RecoveryCode;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger as Monolog;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\TwoFactor\TwoFactorScenarios;
use Tests\Support\ImageFixtures;
use Tests\Support\LogCapture;
use Tests\Support\Totp;
use Tests\TestCase;

/**
 * The security event log (design "Authentication event log", "Error handling" > Logging, ADR-26).
 *
 * Sections:
 *   - NFR-11, authentication events (task 12b): failed sign-ins, sign-in and 2FA lockouts, failed
 *     second factors, recovery code use, 2FA enabled, confirmed and disabled, and recovery code
 *     regeneration. Each writes exactly ONE `security` record with the event, the user ID when the
 *     account exists, the client IP, the route name, the method and a fixed reason code; no record
 *     holds a password, code, secret, recovery code, session ID, remember token or submitted email;
 *     every record is one JSON line.
 *   - NFR-5, access and abuse events (tasks 13b and 14b append their tests below the NFR-11 ones).
 *
 * Shared helpers at the end (entry(), assertLogsOneEntry(), assertLogsNothing()) take every value
 * as an argument, including the optional miner_id, so the NFR-5 tests can use them as they are.
 *
 * Every request goes through the real routes, from the client IP self::IP. Carbon is frozen and the
 * TOTP engine is the fixed-clock one (TwoFactorScenarios).
 */
final class SecurityEventLogTest extends TestCase
{
    use RefreshDatabase;
    use TwoFactorScenarios;

    private const UNKNOWN_EMAIL = 'nobody.unregistered@example.net';

    private const WRONG_PASSWORD = 'cobalt-thistle-62-wrong';

    private const REMEMBER_TOKEN = 'remember-token-7Qx2mZ9vL4pR8tW1yB6nC3kD5fH0jG2sA9eU7iO4aP1qX8z';

    /** Appears only in forged log lines that a user tries to inject. */
    private const MARKER = 'FORGED-ENTRY-3b9f';

    /** How many entries the assertLogsOneEntry() calls of the running test expected in total. */
    private int $entriesExpected = 0;

    /** @var array<string, true> every session ID seen while an event was dispatched */
    private array $sessionIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTwoFactorScenario();
        $this->withServerVariables(['REMOTE_ADDR' => self::IP]);
    }

    // ---------------------------------------------------------------------------------------------
    // NFR-11: authentication events (task 12b)
    // ---------------------------------------------------------------------------------------------

    /**
     * One journey through every NFR-11 event, each step asserted to write exactly one entry with the
     * expected context; then every value that must never be logged is searched for in all entries.
     */
    #[Group('req-nfr11')]
    public function test_nfr11_auth_events_logged_without_secrets(): void
    {
        $this->collectSessionIds();

        $nadia = $this->createUser('nadia@example.com');
        $nadia->forceFill(['remember_token' => self::REMEMBER_TOKEN])->save();
        $lena = $this->createUserWithTwoFactor('lena@example.com');

        $needles = [self::PASSWORD, self::WRONG_PASSWORD, self::UNKNOWN_EMAIL, $nadia->email, $lena->email, self::REMEMBER_TOKEN, Totp::secret($lena), ...$lena->recoveryCodes()];
        $codes = [];
        $all = LogCapture::start();

        // Failed sign-in: an unknown email (no user ID), then a wrong password for an account.
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::LOGIN_FAILED, null, 'login.store', reason: 'invalid_credentials'),
            fn () => $this->post('/login', ['email' => self::UNKNOWN_EMAIL, 'password' => self::WRONG_PASSWORD])->assertSessionHasErrors('email'),
        );
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::LOGIN_FAILED, $nadia->id, 'login.store', reason: 'invalid_credentials'),
            fn () => $this->post('/login', ['email' => $nadia->email, 'password' => self::WRONG_PASSWORD])->assertSessionHasErrors('email'),
        );

        // 2FA enabled (setup started).
        $this->actingWithRecentPassword($nadia);
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::TWO_FACTOR_ENABLED, $nadia->id, 'two-factor.enable'),
            fn () => $this->from(self::SETTINGS)->post(route('two-factor.enable'))->assertRedirect(self::SETTINGS)->assertSessionHasNoErrors(),
        );
        $nadia->refresh();
        $secret = Totp::secret($nadia);
        array_push($needles, $secret, ...$nadia->recoveryCodes());

        // A wrong setup confirmation code is a failed second factor.
        $codes[] = $wrongSetupCode = Totp::invalidCode($nadia);
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::TWO_FACTOR_FAILED, $nadia->id, 'two-factor.confirm', reason: 'invalid_code'),
            fn () => $this->from(self::SETTINGS)->post(route('two-factor.confirm'), ['code' => $wrongSetupCode])
                ->assertSessionHasErrorsIn('confirmTwoFactorAuthentication', 'code'),
        );

        // 2FA confirmed (enabled).
        $codes[] = $setupCode = Totp::code($nadia);
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::TWO_FACTOR_CONFIRMED, $nadia->id, 'two-factor.confirm'),
            fn () => $this->from(self::SETTINGS)->post(route('two-factor.confirm'), ['code' => $setupCode])->assertSessionHasNoErrors(),
        );

        // Recovery codes regenerated.
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::RECOVERY_CODES_REGENERATED, $nadia->id, 'two-factor.regenerate-recovery-codes'),
            fn () => $this->from(self::SETTINGS)->post(route('two-factor.regenerate-recovery-codes'))->assertRedirect(self::SETTINGS),
        );
        $regenerated = $nadia->refresh()->recoveryCodes();
        array_push($needles, ...$regenerated);

        // Sign out. The password step of a 2FA account is not a listed event: no entry.
        $this->post('/logout');
        $this->freshBrowser();
        $this->assertLogsNothing(fn () => $this->submitPassword($nadia)->assertRedirect(self::CHALLENGE));

        // Failed second factor at the challenge: a wrong code, then an unknown recovery code.
        $codes[] = $wrongCode = Totp::invalidCode($nadia);
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::TWO_FACTOR_FAILED, $nadia->id, 'two-factor.login.store', reason: 'invalid_code'),
            fn () => $this->postTwoFactorChallenge(['code' => $wrongCode])->assertSessionHasErrors('code'),
        );
        $needles[] = $wrongRecoveryCode = RecoveryCode::generate();
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::TWO_FACTOR_FAILED, $nadia->id, 'two-factor.login.store', reason: 'invalid_recovery_code'),
            fn () => $this->postTwoFactorChallenge(['recovery_code' => $wrongRecoveryCode])->assertSessionHasErrors('recovery_code'),
        );

        // Sign-in with a recovery code.
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::RECOVERY_CODE_USED, $nadia->id, 'two-factor.login.store'),
            fn () => $this->postTwoFactorChallenge(['recovery_code' => $regenerated[0]])->assertRedirect('/miners'),
        );
        $this->assertAuthenticatedAs($nadia);
        array_push($needles, ...$nadia->refresh()->recoveryCodes());

        // 2FA disabled.
        $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::TWO_FACTOR_DISABLED, $nadia->id, 'two-factor.disable', 'DELETE'),
            fn () => $this->from(self::SETTINGS)->delete(route('two-factor.disable'))->assertRedirect(self::SETTINGS),
        );
        $this->assertFalse($nadia->refresh()->hasEnabledTwoFactorAuthentication());

        // 10.11: a wrong password at the password confirmation, 5 in all; the 6th (correct) is
        // refused by the password-confirm limiter.
        for ($i = 1; $i <= 5; $i++) {
            $this->assertLogsOneEntry(
                $this->entry(SecurityLog::PASSWORD_CONFIRM_FAILED, $nadia->id, 'password.confirm.store', reason: 'invalid_credentials'),
                fn () => $this->from('/user/confirm-password')->post('/user/confirm-password', ['password' => self::WRONG_PASSWORD])
                    ->assertSessionHasErrors('password'),
            );
        }
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::PASSWORD_CONFIRM_LOCKED_OUT, $nadia->id, 'password.confirm.store', reason: 'too_many_attempts'),
            fn () => $this->post('/user/confirm-password', ['password' => self::PASSWORD])->assertStatus(429),
        );

        // Sign-in lockout: in a fresh minute, 5 wrong passwords, then the 6th (correct) is refused.
        $this->post('/logout');
        $this->freshBrowser();
        $this->travel(61)->seconds();

        for ($i = 1; $i <= 5; $i++) {
            $this->assertLogsOneEntry(
                $this->entry(SecurityLog::LOGIN_FAILED, $nadia->id, 'login.store', reason: 'invalid_credentials'),
                fn () => $this->post('/login', ['email' => $nadia->email, 'password' => self::WRONG_PASSWORD])->assertSessionHasErrors('email'),
            );
        }
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::LOGIN_LOCKED_OUT, $nadia->id, 'login.store', reason: 'too_many_attempts'),
            fn () => $this->post('/login', ['email' => $nadia->email, 'password' => self::PASSWORD])->assertStatus(429),
        );

        // Second-factor lockout: 5 wrong codes for Lena's pending sign-in, then the 6th (valid).
        $this->assertLogsNothing(fn () => $this->submitPassword($lena)->assertRedirect(self::CHALLENGE));

        for ($i = 1; $i <= 5; $i++) {
            $codes[] = $lenaWrong = Totp::invalidCode($lena);
            $this->assertLogsOneEntry(
                $this->entry(SecurityLog::TWO_FACTOR_FAILED, $lena->id, 'two-factor.login.store', reason: 'invalid_code'),
                fn () => $this->postTwoFactorChallenge(['code' => $lenaWrong])->assertSessionHasErrors('code'),
            );
        }
        $codes[] = $lenaValid = Totp::code($lena);
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::TWO_FACTOR_LOCKED_OUT, $lena->id, 'two-factor.login.store', reason: 'too_many_attempts'),
            fn () => $this->postTwoFactorChallenge(['code' => $lenaValid])->assertStatus(429),
        );
        $this->assertGuest();

        // Every NFR-11 event was exercised, and the journey wrote nothing beyond the expected entries.
        $authEvents = array_values(array_filter(SecurityLog::EVENTS, static fn (string $event): bool => str_starts_with($event, 'auth.')));
        $this->assertCount(11, $authEvents);
        $seen = array_values(array_unique(array_map(static fn (LogRecord $record): string => $record->message, $all->records('security'))));
        $this->assertEqualsCanonicalizing($authEvents, $seen);
        $this->assertCount($this->entriesExpected, $all->records('security'));
        $this->assertSame([], $all->records('default'), 'Nothing on the default channel either.');

        // No entry holds a password, secret, recovery code, email, remember token or session ID.
        // The remember tokens: the one set above and whatever the users table holds now (sign-out
        // may have cycled it).
        $tokens = DB::table('users')->whereNotNull('remember_token')->pluck('remember_token')->all();
        $this->assertContains(self::REMEMBER_TOKEN, $needles);
        $this->assertNotEmpty($tokens);
        $this->assertGreaterThan(10, count($this->sessionIds), 'Session IDs were collected.');
        array_push($needles, ...$tokens, ...array_keys($this->sessionIds));

        $this->assertNotContains('', $needles);
        $this->assertGreaterThan(30, count($needles));
        $all->assertNothingContains(...$needles);

        // Nor a TOTP code, valid or not. The search leaves out the record times, whose microseconds
        // are 6 digits from the wall clock and could equal a code by chance.
        $this->assertCount(9, $codes);
        $untimed = $this->serializedWithoutTimes($all);
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/\A[0-9]{6}\z/', $code);
            $this->assertStringNotContainsString($code, $untimed);
        }
    }

    /**
     * A failed sign-in for an email address with no account, and the lockout that follows, carry no
     * user ID and no trace of the address, however it was written.
     */
    #[Group('req-nfr11')]
    public function test_nfr11_failed_sign_in_of_unknown_email_has_no_user_id_and_no_email(): void
    {
        $all = LogCapture::start();

        // Five spellings of the same unknown address: one sign-in limit bucket (lower-cased, trimmed).
        $spellings = [
            self::UNKNOWN_EMAIL,
            strtoupper(self::UNKNOWN_EMAIL),
            'Nobody.Unregistered@Example.net',
            '  '.self::UNKNOWN_EMAIL.'  ',
            self::UNKNOWN_EMAIL,
        ];

        foreach ($spellings as $email) {
            $this->assertLogsOneEntry(
                $this->entry(SecurityLog::LOGIN_FAILED, null, 'login.store', reason: 'invalid_credentials'),
                fn () => $this->post('/login', ['email' => $email, 'password' => self::WRONG_PASSWORD])->assertSessionHasErrors('email'),
            );
        }

        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::LOGIN_LOCKED_OUT, null, 'login.store', reason: 'too_many_attempts'),
            fn () => $this->post('/login', ['email' => self::UNKNOWN_EMAIL, 'password' => self::WRONG_PASSWORD])->assertStatus(429),
        );

        $logged = $all->serialized();
        $this->assertNotSame('', $logged);
        $this->assertStringNotContainsStringIgnoringCase('nobody.unregistered', $logged);
        $this->assertStringNotContainsStringIgnoringCase('nobody', $logged);
        $this->assertStringNotContainsString(self::WRONG_PASSWORD, $logged);

        // Control: for an address that has an account, the ID is logged (and still not the address).
        $user = $this->createUser('omar@example.com');
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::LOGIN_FAILED, $user->id, 'login.store', reason: 'invalid_credentials'),
            fn () => $this->post('/login', ['email' => 'omar@example.com', 'password' => self::WRONG_PASSWORD])->assertSessionHasErrors('email'),
        );
        $all->assertNothingContains('omar@example.com', self::WRONG_PASSWORD);
    }

    /**
     * Each refused sign-in or challenge request writes one lockout entry, and no failure entry: the
     * password or code was not checked.
     */
    #[Group('req-nfr11')]
    public function test_nfr11_sign_in_and_second_factor_lockouts_logged_once_per_refused_request(): void
    {
        $nadia = $this->createUser('nadia@example.com');
        $lena = $this->createUserWithTwoFactor('lena@example.com');

        for ($i = 1; $i <= 5; $i++) {
            $this->post('/login', ['email' => $nadia->email, 'password' => self::WRONG_PASSWORD])->assertSessionHasErrors('email');
        }

        foreach ([self::PASSWORD, self::WRONG_PASSWORD] as $password) {
            $this->assertLogsOneEntry(
                $this->entry(SecurityLog::LOGIN_LOCKED_OUT, $nadia->id, 'login.store', reason: 'too_many_attempts'),
                fn () => $this->post('/login', ['email' => $nadia->email, 'password' => $password])->assertStatus(429),
            );
        }
        $this->assertGuest();

        $this->submitPassword($lena)->assertRedirect(self::CHALLENGE);

        for ($i = 1; $i <= 5; $i++) {
            $this->postTwoFactorChallenge(['code' => Totp::invalidCode($lena)])->assertSessionHasErrors('code');
        }

        foreach ([['code' => Totp::code($lena)], ['recovery_code' => $lena->recoveryCodes()[0]]] as $data) {
            $this->assertLogsOneEntry(
                $this->entry(SecurityLog::TWO_FACTOR_LOCKED_OUT, $lena->id, 'two-factor.login.store', reason: 'too_many_attempts'),
                fn () => $this->postTwoFactorChallenge($data)->assertStatus(429),
            );
        }
        $this->assertGuest();
    }

    /**
     * NFR-11: the format is structured, so user input cannot start a new log line. Names, emails,
     * passwords, codes and headers holding newlines and a forged JSON entry go through the failed
     * sign-in and failed second-factor paths; the channel's own formatter writes exactly one JSON
     * line per entry, and the forged text appears nowhere. Then a value with a newline written to
     * the channel directly still yields one line: the format escapes it, whatever a caller passes.
     */
    #[Group('req-nfr11')]
    public function test_nfr11_user_input_with_newlines_cannot_start_a_new_log_line(): void
    {
        $forged = "\n".'{"message":"auth.two_factor_disabled","context":{"event":"'.self::MARKER.'"},"level_name":"WARNING"}'."\r\n";

        $mallory = User::factory()->create([
            'name' => 'Mallory'.$forged,
            'email' => 'mallory@example.com',
            'password' => self::PASSWORD,
        ])->fresh();
        $mallory = $this->enableTwoFactorFor($mallory);

        // Write what the channel writes, with the channel's own formatter, to a stream read below.
        $output = fopen('php://memory', 'w+');
        $this->assertIsResource($output);
        $logger = Log::channel(SecurityLog::CHANNEL)->getLogger();
        $this->assertInstanceOf(Monolog::class, $logger);
        $formatter = $this->channelStreamHandler($logger)->getFormatter();
        $this->assertInstanceOf(JsonFormatter::class, $formatter);
        $sink = new StreamHandler($output, Level::Debug);
        $sink->setFormatter($formatter);
        $logger->pushHandler($sink);
        $logs = LogCapture::start([SecurityLog::CHANNEL]);

        $headers = ['User-Agent' => 'agent'.$forged, 'X-Forwarded-For' => '198.51.100.9'.$forged, 'Referer' => 'https://example.com/'.$forged];

        $this->withHeaders($headers)
            ->post('/login', ['email' => 'eve'.$forged.'@example.com', 'password' => 'pw'.$forged])
            ->assertSessionHasErrors('email');
        $this->withHeaders($headers)
            ->post('/login', ['email' => 'mallory@example.com', 'password' => 'pw'.$forged])
            ->assertSessionHasErrors('email');

        $this->submitPassword($mallory)->assertRedirect(self::CHALLENGE);
        $this->withHeaders($headers)->postTwoFactorChallenge(['code' => "123\n456"])->assertSessionHasErrors('code');
        $this->withHeaders($headers)->postTwoFactorChallenge(['recovery_code' => 'abcdefghij-'.$forged])->assertSessionHasErrors('recovery_code');

        $this->assertSame(
            [SecurityLog::LOGIN_FAILED, SecurityLog::LOGIN_FAILED, SecurityLog::TWO_FACTOR_FAILED, SecurityLog::TWO_FACTOR_FAILED],
            array_map(static fn (LogRecord $record): string => $record->message, $logs->records(SecurityLog::CHANNEL)),
        );

        // A value holding a newline, written to the channel directly: still one line.
        Log::channel(SecurityLog::CHANNEL)->warning(SecurityLog::LOGIN_FAILED, ['probe' => 'value'.$forged]);

        rewind($output);
        $written = (string) stream_get_contents($output);
        fclose($output);

        $this->assertStringEndsWith("\n", $written);
        $lines = explode("\n", substr($written, 0, -1));
        $this->assertCount(5, $lines, 'One line per entry: '.$written);
        $this->assertSame(5, substr_count($written, "\n"));
        $this->assertStringNotContainsString("\r", $written);

        foreach ($lines as $i => $line) {
            $decoded = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);
            $this->assertSame(SecurityLog::CHANNEL, $decoded['channel'], "Line {$i}.");
            $this->assertSame('WARNING', $decoded['level_name'], "Line {$i}.");
            $this->assertContains($decoded['message'], SecurityLog::EVENTS, "Line {$i}.");
            $this->assertStringEndsWith('+00:00', $decoded['datetime'], "Line {$i}: UTC time.");
        }

        // The app's entries carry none of the input; the direct one carries it, escaped, intact.
        $this->assertStringNotContainsString(self::MARKER, implode("\n", array_slice($lines, 0, 4)));
        $this->assertStringNotContainsString('Mallory', $written);
        $this->assertSame('value'.$forged, json_decode($lines[4], true, flags: JSON_THROW_ON_ERROR)['context']['probe']);
    }

    // ---------------------------------------------------------------------------------------------
    // NFR-5: access and abuse events (tasks 13b and 14b append their tests here)
    // ---------------------------------------------------------------------------------------------

    /**
     * NFR-5 (task 13b): each denied view or change of another user's miner writes exactly one
     * `miner.access_denied` entry (user ID, IP, route name, method, reason, miner ID). A missing
     * miner and the owner's own requests write none, and no entry holds anything from the request,
     * the miner or the accounts beyond those IDs. 3 pool change requests by the intruder and 1 by
     * the owner, under the limit.
     */
    #[Group('req-nfr5')]
    public function test_nfr5_foreign_miner_access_logged(): void
    {
        fake()->seed(20261207);

        $owner = $this->createUser('omar@example.com');
        $intruder = $this->createUser('ines@example.com');
        $miner = $owner->miners()->create([
            'name' => 'Omar rig NFR5',
            'ip_address' => '192.0.2.55',
            'pool_url' => 'stratum+tcp://pool-owner.example.com:3333',
            'worker_name' => 'omar.rig55',
        ]);
        $missingId = $miner->id + 1000;
        $submitted = 'stratum+ssl://pool-intruder.example.com:4444';
        $extra = ['name' => 'Taken over by Ines', 'worker_name' => 'ines.worker', 'user_id' => $intruder->id];
        $all = LogCapture::start();

        $this->actingAs($intruder);

        // View, HTML and JSON.
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::MINER_ACCESS_DENIED, $intruder->id, 'miners.show', 'GET', 'not_owner', $miner->id),
            fn () => $this->get(route('miners.show', $miner))->assertNotFound(),
        );
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::MINER_ACCESS_DENIED, $intruder->id, 'miners.show', 'GET', 'not_owner', $miner->id),
            fn () => $this->getJson(route('miners.show', $miner))->assertNotFound(),
        );

        // Change, HTML and JSON, with other fields sent along.
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::MINER_ACCESS_DENIED, $intruder->id, 'miners.pool-url.update', 'PATCH', 'not_owner', $miner->id),
            fn () => $this->patch(route('miners.pool-url.update', $miner), ['pool_url' => $submitted] + $extra)->assertNotFound(),
        );
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::MINER_ACCESS_DENIED, $intruder->id, 'miners.pool-url.update', 'PATCH', 'not_owner', $miner->id),
            fn () => $this->patchJson(route('miners.pool-url.update', $miner), ['pool_url' => $submitted] + $extra)->assertNotFound(),
        );

        // The entry holds the address the request came from.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.23']);
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::MINER_ACCESS_DENIED, $intruder->id, 'miners.show', 'GET', 'not_owner', $miner->id, '198.51.100.23'),
            fn () => $this->get(route('miners.show', $miner))->assertNotFound(),
        );
        $this->withServerVariables(['REMOTE_ADDR' => self::IP]);

        // A miner that does not exist: the same 404, nothing logged.
        $this->assertLogsNothing(fn () => $this->get(route('miners.show', $missingId))->assertNotFound());
        $this->assertLogsNothing(fn () => $this->patch(route('miners.pool-url.update', $missingId), ['pool_url' => $submitted])->assertNotFound());

        // Control: the owner views and changes the miner, nothing logged.
        $this->actingAs($owner);
        $this->assertLogsNothing(fn () => $this->get(route('miners.show', $miner))->assertOk());
        $this->assertLogsNothing(
            fn () => $this->patch(route('miners.pool-url.update', $miner), ['pool_url' => $submitted])
                ->assertRedirect(route('miners.show', $miner))
                ->assertSessionHas('status', 'Pool URL changed.'),
        );
        $this->assertSame($submitted, DB::table('miners')->where('id', $miner->id)->value('pool_url'));

        // Five entries in all, nothing else on any channel.
        $this->assertSame(5, $this->entriesExpected);
        $this->assertCount(5, $all->records('security'));
        $this->assertCount(5, $all->recordsWithMessage('security', SecurityLog::MINER_ACCESS_DENIED));
        $this->assertSame([], $all->records('default'));

        // No entry holds the miner's details, the submitted values, the accounts or a path.
        $all->assertNothingContains(
            'Omar rig NFR5', '192.0.2.55', 'pool-owner.example.com', 'omar.rig55',
            'pool-intruder.example.com', 'Taken over by Ines', 'ines.worker',
            $owner->email, $intruder->email, $owner->name, $intruder->name,
            '/miners/',
        );
    }

    /**
     * NFR-5 (task 13b): each 429 from the pool change limit writes exactly one
     * `pool_change.rate_limited` entry (user ID, IP, route name, method, reason; no miner ID), and
     * nothing else: a refused request for another user's miner never reaches the policy. The
     * requests the limit lets through write nothing, and no entry holds the submitted URLs or
     * anything about the accounts.
     */
    #[Group('req-nfr5')]
    public function test_nfr5_pool_change_rate_limit_logged(): void
    {
        fake()->seed(20261207);

        $user = $this->createUser('rhea@example.com');
        $other = $this->createUser('sami@example.com');
        $miner = $user->miners()->create([
            'name' => 'Rhea rig NFR5',
            'ip_address' => '192.0.2.66',
            'pool_url' => 'stratum+tcp://pool-rhea-0.example.com:3333',
            'worker_name' => 'rhea.rig66',
        ]);
        $othersMiner = $other->miners()->create([
            'name' => 'Sami rig NFR5',
            'ip_address' => '192.0.2.67',
            'pool_url' => 'stratum+tcp://pool-sami-0.example.com:3333',
            'worker_name' => 'sami.rig67',
        ]);
        $url = static fn (int $n): string => 'stratum+tcp://pool-rhea-'.$n.'.example.com:3333';
        $limited = $this->entry(SecurityLog::POOL_CHANGE_RATE_LIMITED, $user->id, 'miners.pool-url.update', 'PATCH', 'too_many_attempts');
        $all = LogCapture::start();

        $this->actingAs($user);

        for ($i = 1; $i <= 5; $i++) {
            $this->assertLogsNothing(
                fn () => $this->patch(route('miners.pool-url.update', $miner), ['pool_url' => $url($i)])->assertRedirect(route('miners.show', $miner)),
            );
        }

        // One entry per refused request: HTML, JSON, another user's miner, another address.
        $this->assertLogsOneEntry($limited, fn () => $this->patch(route('miners.pool-url.update', $miner), ['pool_url' => $url(6)])
            ->assertStatus(429)
            ->assertHeader('Retry-After'));
        $this->assertLogsOneEntry($limited, fn () => $this->patchJson(route('miners.pool-url.update', $miner), ['pool_url' => $url(6)])
            ->assertStatus(429)
            ->assertHeader('Retry-After'));
        $this->assertLogsOneEntry($limited, fn () => $this->patch(route('miners.pool-url.update', $othersMiner), ['pool_url' => $url(7)])
            ->assertStatus(429));

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.24']);
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::POOL_CHANGE_RATE_LIMITED, $user->id, 'miners.pool-url.update', 'PATCH', 'too_many_attempts', ip: '198.51.100.24'),
            fn () => $this->patch(route('miners.pool-url.update', $miner), ['pool_url' => $url(6)])->assertStatus(429),
        );
        $this->withServerVariables(['REMOTE_ADDR' => self::IP]);

        $this->assertSame($url(5), DB::table('miners')->where('id', $miner->id)->value('pool_url'));
        $this->assertSame('stratum+tcp://pool-sami-0.example.com:3333', DB::table('miners')->where('id', $othersMiner->id)->value('pool_url'));

        // Another user is not limited, and nothing is logged for them.
        $this->actingAs($other);
        $this->assertLogsNothing(
            fn () => $this->patch(route('miners.pool-url.update', $othersMiner), ['pool_url' => 'stratum+tcp://pool-sami-1.example.com:3333'])
                ->assertRedirect(route('miners.show', $othersMiner)),
        );

        // After the minute, the user's change goes through, and nothing is logged.
        $this->travel(61)->seconds();
        $this->actingAs($user);
        $this->assertLogsNothing(
            fn () => $this->patch(route('miners.pool-url.update', $miner), ['pool_url' => $url(8)])->assertRedirect(route('miners.show', $miner)),
        );
        $this->assertSame($url(8), DB::table('miners')->where('id', $miner->id)->value('pool_url'));

        // Four entries in all, nothing else on any channel.
        $this->assertSame(4, $this->entriesExpected);
        $this->assertCount(4, $all->records('security'));
        $this->assertSame([], $all->recordsWithMessage('security', SecurityLog::MINER_ACCESS_DENIED));
        $this->assertSame([], $all->records('default'));

        $all->assertNothingContains(
            'pool-rhea-', 'pool-sami-', 'Rhea rig NFR5', 'Sami rig NFR5', 'rhea.rig66', 'sami.rig67',
            $user->email, $other->email, $user->name, $other->name, '/miners/',
        );
    }

    /**
     * NFR-5 (task 14b): each rejected profile picture upload writes exactly one `upload.rejected`
     * entry (user ID, IP, route name, method, reason code; no miner ID), whether validation or the
     * upload Action's byte scan refused it, as a page or as JSON, from whichever address it came.
     * Accepted uploads write none. No entry holds the client file name, the file's bytes, the
     * fixture marker, PHP code or the temporary upload path. 7 rejected and 2 accepted uploads,
     * under the 10/min upload limit.
     */
    #[Group('req-nfr5')]
    public function test_nfr5_rejected_upload_logged(): void
    {
        Storage::fake('profile_pictures');

        $user = $this->createUser('uma@example.com');
        $store = route('profile-pictures.store');
        $profile = route('profile.show');
        $needles = [];
        $upload = function (string $builder, string $clientName, string $clientMime) use (&$needles): UploadedFile {
            $bytes = ImageFixtures::make($builder);
            array_push($needles, $clientName, $bytes);

            return ImageFixtures::upload($bytes, $clientName, $clientMime);
        };
        $all = LogCapture::start();

        $this->actingAs($user)->from($profile);

        // One entry per refused upload, with the reason code of the check that refused it.
        foreach ([
            'PHP script sent as a .jpg' => ['phpScript', 'uma-nfr5-script.jpg', 'image/jpeg', 'mimes'],
            'real PNG with a PHP file name' => ['png', 'uma-nfr5-avatar.php', 'image/png', 'php_extension'],
            'real JPEG with PHP code in its bytes' => ['jpegWithCommentPayload', 'uma-nfr5-comment.jpg', 'image/jpeg', 'php_code'],
            'PNG one byte over 2 MB' => ['pngOneByteOverLimit', 'uma-nfr5-large.png', 'image/png', 'max'],
            'PNG header claiming 50000 x 50000' => ['pngHeaderBomb', 'uma-nfr5-bomb.png', 'image/png', 'dimensions'],
        ] as $case => [$builder, $clientName, $clientMime, $reason]) {
            $record = $this->assertLogsOneEntry(
                $this->entry(SecurityLog::UPLOAD_REJECTED, $user->id, 'profile-pictures.store', 'POST', $reason),
                fn () => $this->post($store, ['picture' => $upload($builder, $clientName, $clientMime)])
                    ->assertRedirect($profile)
                    ->assertSessionHasErrors('picture'),
            );
            $this->assertSame($reason, $record->context['reason'], $case);
        }

        // JSON (422), and the address the request came from.
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::UPLOAD_REJECTED, $user->id, 'profile-pictures.store', 'POST', 'php_code'),
            fn () => $this->postJson($store, ['picture' => $upload('pngWithTextPayload', 'uma-nfr5-text.png', 'image/png')])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('picture'),
        );

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.25']);
        $this->assertLogsOneEntry(
            $this->entry(SecurityLog::UPLOAD_REJECTED, $user->id, 'profile-pictures.store', 'POST', 'mimes', ip: '198.51.100.25'),
            fn () => $this->post($store, ['picture' => $upload('svgWithScript', 'uma-nfr5-vector.png', 'image/png')])
                ->assertRedirect($profile)
                ->assertSessionHasErrors('picture'),
        );
        $this->withServerVariables(['REMOTE_ADDR' => self::IP]);

        $this->assertSame([], Storage::disk('profile_pictures')->allFiles(), 'Nothing stored by a refused upload.');

        // Control: accepted uploads, including one whose hidden payload the byte scan cannot see,
        // write nothing.
        foreach ([
            ['jpeg', 'uma-nfr5-accepted.jpg', 'image/jpeg'],
            ['pngWithZtxtPayload', 'uma-nfr5-hidden.png', 'image/png'],
        ] as [$builder, $clientName, $clientMime]) {
            $this->assertLogsNothing(
                fn () => $this->post($store, ['picture' => $upload($builder, $clientName, $clientMime)])
                    ->assertRedirect($profile)
                    ->assertSessionHasNoErrors()
                    ->assertSessionHas('status', 'Profile picture updated.'),
            );
        }
        $this->assertCount(1, Storage::disk('profile_pictures')->allFiles());

        // Seven entries in all, nothing else on any channel.
        $this->assertSame(7, $this->entriesExpected);
        $this->assertCount(7, $all->records('security'));
        $this->assertCount(7, $all->recordsWithMessage('security', SecurityLog::UPLOAD_REJECTED));
        $this->assertSame([], $all->records('default'));

        // No entry holds the client file names, the uploaded bytes, the marker, PHP code, the
        // temporary upload path or anything about the account.
        $this->assertCount(18, $needles, 'A name and the bytes of each of the 9 uploads.');
        $all->assertNothingContains(
            ...$needles,
            ...[
                'uma-nfr5', ImageFixtures::MARKER, '<?php', '<svg', 'minertest-upload-', sys_get_temp_dir().'/',
                $user->email, $user->name, '/profile-pictures',
            ],
        );
    }

    // ---------------------------------------------------------------------------------------------
    // Shared helpers
    // ---------------------------------------------------------------------------------------------

    /**
     * The context a SecurityLog entry should have, with its keys in SecurityLog::CONTEXT_KEYS order.
     *
     * @return array<string, int|string|null>
     */
    private function entry(
        string $event,
        ?int $userId,
        string $route,
        string $method = 'POST',
        ?string $reason = null,
        ?int $minerId = null,
        string $ip = self::IP,
    ): array {
        $context = [
            'event' => $event,
            'user_id' => $userId,
            'ip' => $ip,
            'route' => $route,
            'method' => $method,
            'reason' => $reason,
        ];

        if ($minerId !== null) {
            $context['miner_id'] = $minerId;
        }

        return $context;
    }

    /**
     * Run the action and assert that it wrote exactly one entry on the security channel, with
     * exactly this context (keys, order and types), at WARNING level, with a UTC time.
     *
     * @param  array<string, int|string|null>  $expected  from entry()
     */
    private function assertLogsOneEntry(array $expected, callable $action): LogRecord
    {
        $logs = LogCapture::start([SecurityLog::CHANNEL]);

        $action();

        $records = $logs->records(SecurityLog::CHANNEL);
        $this->assertCount(1, $records, $expected['event'].': exactly one security entry, got: '.$this->messages($records));

        $record = $records[0];
        $this->assertSame($expected['event'], $record->message);
        $this->assertSame($expected, $record->context);
        $this->assertSame([], $record->extra);
        $this->assertSame(Level::Warning, $record->level);
        $this->assertSame(SecurityLog::CHANNEL, $record->channel);
        $this->assertSame('+00:00', $record->datetime->format('P'), 'UTC time.');

        $this->entriesExpected++;

        return $record;
    }

    /** Run the action and assert that it wrote nothing on the security channel. */
    private function assertLogsNothing(callable $action): void
    {
        $logs = LogCapture::start([SecurityLog::CHANNEL]);

        $action();

        $this->assertSame([], $logs->records(SecurityLog::CHANNEL), 'No security entry, got: '.$this->messages($logs->records(SecurityLog::CHANNEL)));
    }

    /** @param  list<LogRecord>  $records */
    private function messages(array $records): string
    {
        return implode(', ', array_map(static fn (LogRecord $record): string => $record->message, $records));
    }

    /**
     * Record the session ID every time an event is dispatched while a session is started (before
     * and after it is regenerated at sign-in), so the tests can check that no entry holds one.
     */
    private function collectSessionIds(): void
    {
        Event::listen('*', function (): void {
            $request = request();

            if ($request->hasSession() && $request->session()->isStarted()) {
                $this->sessionIds[$request->session()->getId()] = true;
            }
        });
    }

    /** Every captured record as JSON, without its time: channel, level, message, context, extra. */
    private function serializedWithoutTimes(LogCapture $logs): string
    {
        return implode("\n", array_map(
            static fn (LogRecord $record): string => json_encode(
                [$record->channel, $record->level->getName(), $record->message, $record->context, $record->extra],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ),
            $logs->records(),
        ));
    }

    /** The channel's own output handler (LogCapture's TestHandlers sit in front of it). */
    private function channelStreamHandler(Monolog $logger): StreamHandler
    {
        $handlers = array_values(array_filter(
            $logger->getHandlers(),
            static fn (object $handler): bool => $handler instanceof StreamHandler,
        ));

        $this->assertCount(1, $handlers, 'The security channel has one stream handler.');

        return $handlers[0];
    }
}
