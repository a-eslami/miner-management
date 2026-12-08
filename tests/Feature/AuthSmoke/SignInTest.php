<?php

namespace Tests\Feature\AuthSmoke;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Task 5: sign-in, sign-out and the home redirect through Fortify with this task's views and
 * routes. Smoke level only; task 11 owns the traceability tests for Requirement 1.
 */
final class SignInTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'violet-anchor-47-maple';

    #[Group('req-1.5')]
    public function test_1_5_correct_email_and_password_sign_in_and_land_on_the_miner_list(): void
    {
        $user = User::factory()->create(['email' => 'erin@example.com', 'password' => self::PASSWORD]);

        $this->post('/login', ['email' => 'Erin@Example.com', 'password' => self::PASSWORD])
            ->assertRedirect('/miners');

        $this->assertAuthenticatedAs($user);
        $this->get('/miners')->assertOk()->assertSeeText('Your miners');
    }

    #[Group('req-1.6')]
    public function test_1_6_wrong_password_and_unknown_email_get_the_same_message(): void
    {
        User::factory()->create(['email' => 'erin@example.com', 'password' => self::PASSWORD]);

        $this->from('/login')->post('/login', ['email' => 'erin@example.com', 'password' => 'not-the-password'])
            ->assertRedirect('/login');
        $wrongPassword = $this->flashedErrors();

        $this->freshBrowser();
        $this->from('/login')->post('/login', ['email' => 'nobody@example.com', 'password' => 'not-the-password'])
            ->assertRedirect('/login');
        $unknownEmail = $this->flashedErrors();

        $this->assertSame(['email' => ['These credentials do not match our records.']], $wrongPassword);
        $this->assertSame($wrongPassword, $unknownEmail);
        $this->assertGuest();

        // The sign-in page shows it.
        $this->freshBrowser();
        $this->followingRedirects()
            ->from('/login')
            ->post('/login', ['email' => 'nobody@example.com', 'password' => 'not-the-password'])
            ->assertOk()
            ->assertSeeText('These credentials do not match our records.');
    }

    #[Group('req-1.8')]
    #[Group('req-1.9')]
    public function test_1_8_1_9_sign_in_issues_a_new_session_id_and_sign_out_ends_the_session(): void
    {
        User::factory()->create(['email' => 'erin@example.com', 'password' => self::PASSWORD]);
        $this->useFileSessions();
        $cookie = config('session.cookie');

        $guestSessionId = $this->get('/login')->assertOk()->getCookie($cookie)->getValue();

        $this->startNewBrowserRequest();
        $signedInSessionId = $this->withCookie($cookie, $guestSessionId)
            ->post('/login', ['email' => 'erin@example.com', 'password' => self::PASSWORD])
            ->assertRedirect('/miners')
            ->getCookie($cookie)->getValue();
        $this->assertNotSame($guestSessionId, $signedInSessionId, '1.8: a new session ID after sign-in.');

        $this->startNewBrowserRequest();
        $this->withCookie($cookie, $signedInSessionId)->get('/miners')->assertOk();

        $this->startNewBrowserRequest();
        $this->withCookie($cookie, $signedInSessionId)->post('/logout')->assertRedirect('/');

        $this->startNewBrowserRequest();
        $this->withCookie($cookie, $signedInSessionId)->get('/miners')->assertRedirect('/login');
    }

    #[Group('req-1.10')]
    public function test_1_10_home_and_miner_list_send_visitors_to_sign_in_and_users_to_their_miners(): void
    {
        $this->get('/miners')->assertRedirect('/login');
        $this->get('/')->assertRedirect('/login');

        $this->actingAs(User::factory()->create());

        $this->get('/')->assertRedirect('/miners');
        $this->get('/login')->assertRedirect('/miners');
        $this->get('/register')->assertRedirect('/miners');
    }
}
