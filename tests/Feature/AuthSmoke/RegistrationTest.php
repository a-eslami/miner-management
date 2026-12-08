<?php

namespace Tests\Feature\AuthSmoke;

use App\Actions\Fortify\CreateNewUser;
use App\Models\User;
use App\Rules\NotCommonPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Task 5: registration through Fortify with CreateNewUser, the password policy (12 characters,
 * confirmation, the bundled common-password list) and the PlainText name rule. The traceability
 * tests for Requirement 1 come in task 11.
 */
final class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    /** 22 characters, not on the bundled list. */
    private const PASSWORD = 'violet-anchor-47-maple';

    private const COMMON_MESSAGE = 'This password is too common. Choose a password that is harder to guess.';

    #[Group('req-1.1')]
    public function test_1_1_registration_creates_the_account_signs_in_and_lands_on_the_miner_list(): void
    {
        $this->register(['name' => 'Alice Example', 'email' => 'Alice@Example.com'])
            ->assertRedirect('/miners')
            ->assertSessionHasNoErrors();

        $user = User::query()->sole();

        $this->assertSame('Alice Example', $user->name);
        $this->assertSame('alice@example.com', $user->email, 'Stored lower-cased.');
        $this->assertStringStartsWith('$argon2id$', $user->password);
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        $this->assertAuthenticatedAs($user);

        $this->get('/miners')->assertOk()->assertSeeText('Your miners')->assertSeeText('Alice Example');
    }

    #[Group('req-1.1')]
    public function test_1_1_create_new_user_trims_and_lower_cases_the_email_before_validating(): void
    {
        $user = app(CreateNewUser::class)->create([
            'name' => 'Bob Example',
            'email' => "  Bob@Example.COM \t",
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ]);

        $this->assertSame('bob@example.com', $user->email);
    }

    #[Group('req-1.2')]
    public function test_1_2_an_email_already_registered_in_any_letter_case_is_rejected(): void
    {
        User::factory()->create(['email' => 'alice@example.com']);

        $this->register(['email' => 'ALICE@example.com'])
            ->assertRedirect('/register')
            ->assertSessionHasErrors(['email' => 'The email has already been taken.']);

        $this->assertSame(1, User::query()->count());
        $this->assertGuest();
    }

    #[Group('req-1.3')]
    public function test_1_3_an_11_character_password_is_rejected_and_12_characters_are_accepted(): void
    {
        $eleven = 'Tr0ub4dor&3';
        $twelve = 'Tr0ub4dor&3x';

        $this->assertSame(11, mb_strlen($eleven));
        $this->assertSame(12, mb_strlen($twelve));
        $this->assertArrayNotHasKey(mb_strtolower($eleven), NotCommonPassword::passwords(), 'Precondition: not a common password.');
        $this->assertArrayNotHasKey(mb_strtolower($twelve), NotCommonPassword::passwords(), 'Precondition: not a common password.');

        $this->register(['password' => $eleven, 'password_confirmation' => $eleven])
            ->assertRedirect('/register')
            ->assertSessionHasErrors(['password' => 'The password field must be at least 12 characters.']);
        $this->assertSame(0, User::query()->count());
        $this->assertGuest();

        $this->register(['password' => $twelve, 'password_confirmation' => $twelve])
            ->assertRedirect('/miners')
            ->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs(User::query()->sole());
    }

    #[Group('req-1.4')]
    public function test_1_4_a_confirmation_that_does_not_match_is_rejected(): void
    {
        $this->register(['password_confirmation' => self::PASSWORD.'-typo'])
            ->assertRedirect('/register')
            ->assertSessionHasErrors(['password' => 'The password field confirmation does not match.']);

        $this->assertSame(0, User::query()->count());
        $this->assertGuest();
    }

    /**
     * Every entry of the list is 12 characters or longer (task 6a); "unbelievable" is exactly 12,
     * so the refusal can only come from the list, never from the length rule.
     */
    #[Group('req-10.9')]
    public function test_10_9_a_password_from_the_bundled_list_is_rejected_in_any_letter_case_without_a_network_call(): void
    {
        // Record outgoing requests and stub none: with preventStrayRequests() (base TestCase) any
        // outgoing call would throw, and assertNothingSent() proves none was even attempted.
        Http::fake([]);

        $this->assertArrayHasKey('unbelievable', NotCommonPassword::passwords());

        foreach (['unbelievable', 'Unbelievable', 'UNBELIEVABLE'] as $common) {
            $this->register(['password' => $common, 'password_confirmation' => $common])
                ->assertRedirect('/register');

            $this->assertSame([self::COMMON_MESSAGE], $this->flashedErrors()['password'] ?? null, $common.': refused by the list only.');
        }

        Http::assertNothingSent();
        $this->assertSame(0, User::query()->count());
        $this->assertGuest();
    }

    /** @return array<string, array{0: string}> */
    public static function unsafeNames(): array
    {
        // Each refused character sits inside the name: TrimStrings would remove some of them
        // (U+200E, U+200F, U+061C, line breaks) at either end before validation.
        return [
            'U+202E right-to-left override' => ["Ali\u{202E}ce"],
            'U+202A left-to-right embedding' => ["Ali\u{202A}ce"],
            'U+202D left-to-right override' => ["Ali\u{202D}ce"],
            'U+200E left-to-right mark' => ["Ali\u{200E}ce"],
            'U+200F right-to-left mark' => ["Ali\u{200F}ce"],
            'U+061C arabic letter mark' => ["Ali\u{061C}ce"],
            'U+2066 left-to-right isolate' => ["Ali\u{2066}ce"],
            'U+2069 pop directional isolate' => ["Ali\u{2069}ce"],
            'U+0000 null' => ["Ali\u{0000}ce"],
            'U+000A line feed' => ["Ali\nce"],
            'U+001B escape' => ["Ali\u{001B}ce"],
            'U+007F delete' => ["Ali\u{007F}ce"],
            'U+0085 next line (C1)' => ["Ali\u{0085}ce"],
        ];
    }

    #[Group('req-10.10')]
    #[DataProvider('unsafeNames')]
    public function test_10_10_a_name_with_control_or_bidirectional_characters_is_rejected(string $name): void
    {
        $this->register(['name' => $name])
            ->assertRedirect('/register')
            ->assertSessionHasErrors(['name' => 'The name must not contain control characters or text direction characters.']);

        $this->assertSame(0, User::query()->count());
        $this->assertGuest();
    }

    #[Group('req-10.10')]
    public function test_10_10_control_ordinary_international_names_are_accepted(): void
    {
        $names = ['José Müller-Øster', "Zoë O'Brien", '李小龍', 'محمد علي'];

        foreach ($names as $i => $name) {
            $this->freshBrowser();

            $this->register(['name' => $name, 'email' => "user{$i}@example.com"])
                ->assertRedirect('/miners')
                ->assertSessionHasNoErrors();
        }

        $this->assertSame($names, User::query()->orderBy('id')->pluck('name')->all());
    }

    /**
     * @param  array<string, string>  $overrides
     */
    private function register(array $overrides = []): TestResponse
    {
        return $this->from('/register')->post('/register', array_merge([
            'name' => 'Test User',
            'email' => 'test.user@example.com',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ], $overrides));
    }
}
