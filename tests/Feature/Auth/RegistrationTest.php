<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Rules\NotCommonPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Requirements 1.1-1.4, 10.9 and 10.10 (user names) through POST /register (task 11b; design
 * "Traceability table" rows 1.1-1.4 and the Requirement 10 rows 10.9, 10.10).
 *
 * Every request comes from a fresh browser. Each refusal is checked three ways: the exact error on
 * the exact field, no account in the database, and the visitor still a guest.
 */
final class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    /** 22 characters, not on the bundled list (checked in the tests that rely on it). */
    private const PASSWORD = 'violet-anchor-47-maple';

    private const TAKEN = 'The email has already been taken.';

    private const TOO_SHORT = 'The password field must be at least 12 characters.';

    private const MISMATCH = 'The password field confirmation does not match.';

    private const COMMON = 'This password is too common. Choose a password that is harder to guess.';

    private const UNSAFE_NAME = 'The name must not contain control characters or text direction characters.';

    #[Group('req-1.1')]
    public function test_1_1_registers_and_signs_in_new_user(): void
    {
        $this->useFileSessions();

        $response = $this->register(['name' => 'Alice Example', 'email' => 'alice@example.com'])
            ->assertRedirect(route('miners.index'))
            ->assertSessionHasNoErrors();

        $user = User::query()->sole();
        $this->assertSame('Alice Example', $user->name);
        $this->assertSame('alice@example.com', $user->email);
        $this->assertNotSame(self::PASSWORD, $user->password, 'The password is stored hashed.');
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        $this->assertAuthenticatedAs($user);

        // Signed in for real: the session cookie the browser got opens the miner list on its own.
        $sessionId = $response->getCookie(config('session.cookie'))?->getValue();
        $this->assertIsString($sessionId);

        $this->freshBrowser();
        $this->withCookie(config('session.cookie'), $sessionId)
            ->get(route('miners.index'))
            ->assertOk()
            ->assertSeeText('Alice Example');
        $this->assertAuthenticatedAs($user);
    }

    #[Group('req-1.2')]
    public function test_1_2_rejects_registered_email_and_creates_no_account(): void
    {
        $this->register(['name' => 'First Owner', 'email' => 'alice@example.com'])->assertRedirect(route('miners.index'));
        $before = DB::table('users')->get()->all();
        $this->assertCount(1, $before);

        $this->freshBrowser();
        $this->register([
            'name' => 'Second Claimant',
            'email' => 'alice@example.com',
            'password' => 'a-different-password-99',
            'password_confirmation' => 'a-different-password-99',
        ])->assertRedirect('/register');

        $this->assertSame(['email' => [self::TAKEN]], $this->flashedErrors());
        $this->assertGuest();
        $this->assertEquals($before, DB::table('users')->get()->all(), 'No second account, and the first one is unchanged.');
    }

    #[Group('req-1.2')]
    public function test_1_2_rejects_email_differing_only_in_case(): void
    {
        $this->register(['name' => 'First Owner', 'email' => 'Alice@Example.com'])->assertRedirect(route('miners.index'));
        $before = DB::table('users')->get()->all();
        $this->assertSame('alice@example.com', $before[0]->email, 'Stored lower-cased.');

        foreach (['alice@example.com', 'ALICE@EXAMPLE.COM', 'aLiCe@eXaMpLe.CoM', '  Alice@Example.com  '] as $variant) {
            $this->freshBrowser();
            $this->register(['name' => 'Second Claimant', 'email' => $variant])->assertRedirect('/register');

            $this->assertSame(['email' => [self::TAKEN]], $this->flashedErrors(), "\"{$variant}\" is the same address.");
            $this->assertGuest();
        }

        $this->assertEquals($before, DB::table('users')->get()->all(), 'No second account, and the first one is unchanged.');
    }

    #[Group('req-1.3')]
    public function test_1_3_rejects_password_shorter_than_12_characters(): void
    {
        // Characters, not bytes: the multibyte 11-character password is 22 bytes long.
        $cases = [
            'ascii' => ['Tr0ub4dor&3', 'Tr0ub4dor&3x'],
            'multibyte' => ['äöüßéèêëïîô', 'äöüßéèêëïîôû'],
        ];

        foreach ($cases as $label => [$eleven, $twelve]) {
            $this->assertSame(11, mb_strlen($eleven, 'UTF-8'), $label);
            $this->assertSame(12, mb_strlen($twelve, 'UTF-8'), $label);
            $this->assertArrayNotHasKey(mb_strtolower($eleven, 'UTF-8'), NotCommonPassword::passwords(), "{$label}: precondition, not a common password.");
            $this->assertArrayNotHasKey(mb_strtolower($twelve, 'UTF-8'), NotCommonPassword::passwords(), "{$label}: precondition, not a common password.");
        }
        $this->assertGreaterThan(12, strlen($cases['multibyte'][0]), 'More than 12 bytes.');

        foreach ($cases as $label => [$eleven]) {
            $this->freshBrowser();
            $this->register(['email' => "short-{$label}@example.com", 'password' => $eleven, 'password_confirmation' => $eleven])
                ->assertRedirect('/register');

            $this->assertSame(['password' => [self::TOO_SHORT]], $this->flashedErrors(), "{$label}: 11 characters, refused for length only.");
            $this->assertGuest();
            $this->assertSame(0, User::query()->count());
        }

        // Boundary: exactly 12 characters is accepted.
        foreach ($cases as $label => [, $twelve]) {
            $this->freshBrowser();
            $this->register(['email' => "twelve-{$label}@example.com", 'password' => $twelve, 'password_confirmation' => $twelve])
                ->assertRedirect(route('miners.index'))
                ->assertSessionHasNoErrors();

            $user = User::query()->where('email', "twelve-{$label}@example.com")->sole();
            $this->assertAuthenticatedAs($user);
            $this->assertTrue(Hash::check($twelve, $user->password), $label);
        }
    }

    #[Group('req-1.4')]
    public function test_1_4_rejects_mismatched_confirmation(): void
    {
        $mismatches = [
            'different text' => ['password_confirmation' => 'violet-anchor-47-mapel'],
            'different letter case' => ['password_confirmation' => 'Violet-Anchor-47-Maple'],
            'trailing space' => ['password_confirmation' => self::PASSWORD.' '],
            'empty' => ['password_confirmation' => ''],
            'missing' => ['password_confirmation' => null],
        ];

        foreach ($mismatches as $label => $override) {
            $this->freshBrowser();
            $data = array_filter(array_merge($this->validData(), $override), static fn ($value) => $value !== null);
            $this->from('/register')->post('/register', $data)->assertRedirect('/register');

            $this->assertSame(['password' => [self::MISMATCH]], $this->flashedErrors(), $label);
            $this->assertGuest();
        }

        $this->assertSame(0, User::query()->count());

        // Control: the same data with a matching confirmation is accepted.
        $this->freshBrowser();
        $this->register()->assertRedirect(route('miners.index'))->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs(User::query()->sole());
    }

    /**
     * Entries taken from the bundled list itself (the first, middle, last and longest entries with
     * letters), in up to four letter cases. Every entry is 12 or more characters, so only the list
     * can refuse them.
     */
    #[Group('req-10.9')]
    public function test_10_9_common_password_rejected_without_network(): void
    {
        $sent = $this->recordOutgoingHttp();

        // Printable ASCII entries with letters, so every case change keeps the length (no "ß" to "SS").
        $withLetters = array_values(array_filter(
            array_map('strval', array_keys(NotCommonPassword::passwords())),
            static fn (string $entry): bool => preg_match('/^[\x21-\x7E]+$/', $entry) === 1 && preg_match('/[a-z]/', $entry) === 1,
        ));
        $longest = array_reduce($withLetters, static fn (string $carry, string $entry): string => strlen($entry) > strlen($carry) ? $entry : $carry, '');
        $entries = array_unique([$withLetters[0], $withLetters[intdiv(count($withLetters), 2)], $withLetters[count($withLetters) - 1], $longest]);

        $this->assertGreaterThanOrEqual(3, count($entries));

        foreach ($entries as $entry) {
            $this->assertGreaterThanOrEqual(12, mb_strlen($entry, 'UTF-8'), "{$entry}: precondition, long enough for the length rule.");

            foreach (array_unique([$entry, strtoupper($entry), ucfirst($entry), self::alternateCase($entry)]) as $candidate) {
                $this->freshBrowser();
                $this->register(['password' => $candidate, 'password_confirmation' => $candidate])->assertRedirect('/register');

                $this->assertSame(['password' => [self::COMMON]], $this->flashedErrors(), "\"{$candidate}\": refused by the bundled list only.");
                $this->assertGuest();
            }
        }

        $this->assertSame(0, User::query()->count());

        // Control: a long random password is accepted, also without any network call.
        $random = 'k7#Vq2!mZp9@Lr4$Wx8&Tn3';
        $this->assertArrayNotHasKey(strtolower($random), NotCommonPassword::passwords(), 'Precondition: not on the list.');

        $this->freshBrowser();
        $this->register(['password' => $random, 'password_confirmation' => $random])
            ->assertRedirect(route('miners.index'))
            ->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs(User::query()->sole());

        $this->assertSame([], $sent->urls, 'No outgoing HTTP request was even attempted.');
        Http::assertNothingSent();
    }

    #[Group('req-10.10')]
    public function test_10_10_name_with_right_to_left_override_rejected(): void
    {
        // U+202E at the start, inside and at the end: TrimStrings never removes it.
        foreach (["\u{202E}Alice", "Ali\u{202E}ce", "Alice\u{202E}"] as $i => $name) {
            $this->freshBrowser();
            $this->register(['name' => $name, 'email' => "rlo{$i}@example.com"])->assertRedirect('/register');

            $this->assertSame(['name' => [self::UNSAFE_NAME]], $this->flashedErrors(), sprintf('U+202E at position %d', mb_strpos($name, "\u{202E}")));
            $this->assertGuest();
        }

        $this->assertSame(0, User::query()->count());
    }

    /**
     * Every bidirectional control character, and the C0 and C1 control characters, each placed
     * inside the name (TrimStrings removes some of them, such as a line feed, at either end).
     */
    #[Group('req-10.10')]
    public function test_10_10_names_with_control_or_bidi_characters_rejected(): void
    {
        $forbidden = array_merge(
            [0x061C, 0x200E, 0x200F],      // Arabic letter mark, left-to-right and right-to-left marks
            range(0x202A, 0x202E),         // embeddings, pop, overrides
            range(0x2066, 0x2069),         // isolates, pop isolate
            range(0x00, 0x1F),             // C0 controls, including tab, line feed and carriage return
            [0x7F],                        // delete
            range(0x80, 0x9F),             // C1 controls, including next line
        );
        $this->assertCount(77, $forbidden);

        foreach ($forbidden as $codePoint) {
            $label = sprintf('U+%04X', $codePoint);

            $this->freshBrowser();
            $this->register(['name' => 'Ali'.mb_chr($codePoint, 'UTF-8').'ce', 'email' => 'cp'.dechex($codePoint).'@example.com'])
                ->assertRedirect('/register');

            $this->assertSame(['name' => [self::UNSAFE_NAME]], $this->flashedErrors(), $label);
            $this->assertGuest();
        }

        $this->assertSame(0, User::query()->count());
    }

    /** Control for 10.10: ordinary names in any script, including a joined emoji, are accepted. */
    #[Group('req-10.10')]
    public function test_10_10_ordinary_names_in_any_script_accepted(): void
    {
        $names = ['José Müller-Øster', "Zoë O'Brien", '李小龍', 'محمد علي', "Dev \u{1F469}\u{200D}\u{1F4BB}"];

        foreach ($names as $i => $name) {
            $this->freshBrowser();
            $this->register(['name' => $name, 'email' => "plain{$i}@example.com"])
                ->assertRedirect(route('miners.index'))
                ->assertSessionHasNoErrors();
        }

        $this->assertSame($names, User::query()->orderBy('id')->pluck('name')->all());
    }

    /**
     * Turn on recording and listen for any outgoing request (task 11b, 10.9). With
     * preventStrayRequests() an unstubbed request throws before the recorder sees it, and code that
     * catches the exception (as Password::uncompromised() does) would leave assertNothingSent()
     * passing; the RequestSending event fires before the stray check, so the listener sees every
     * attempt. A deliberate request proves the listener works, then the record is cleared.
     */
    private function recordOutgoingHttp(): object
    {
        $sent = new class
        {
            /** @var list<string> */
            public array $urls = [];
        };

        Http::preventStrayRequests();
        Http::fake([]);
        Event::listen(RequestSending::class, static function (RequestSending $event) use ($sent): void {
            $sent->urls[] = $event->request->url();
        });

        try {
            Http::get('https://pwned.example.com/range/21BD1');
            $this->fail('Control: the stray request was not blocked.');
        } catch (StrayRequestException) {
            // Blocked, as every outgoing request in the suite is.
        }

        $this->assertSame(['https://pwned.example.com/range/21BD1'], $sent->urls, 'Control: the listener sees a request that is then blocked.');
        $sent->urls = [];

        return $sent;
    }

    /** "aBcDeF..." for an ASCII string. */
    private static function alternateCase(string $value): string
    {
        $characters = str_split($value);

        foreach ($characters as $i => $character) {
            $characters[$i] = $i % 2 === 0 ? strtolower($character) : strtoupper($character);
        }

        return implode('', $characters);
    }

    /** @return array<string, string> */
    private function validData(): array
    {
        return [
            'name' => 'Test User',
            'email' => 'test.user@example.com',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ];
    }

    /**
     * @param  array<string, string>  $overrides
     */
    private function register(array $overrides = []): TestResponse
    {
        return $this->from('/register')->post('/register', array_merge($this->validData(), $overrides));
    }
}
