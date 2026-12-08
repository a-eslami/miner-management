<?php

namespace Tests\Feature\Auth;

use App\Models\Miner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\RouteInventory;
use Tests\TestCase;

/**
 * Requirement 1.10: a visitor who is not signed in is sent to the sign-in page from every miner
 * and profile page (task 11b; design "Traceability table" row 1.10).
 *
 * The pages come from the route table (RouteInventory), and the set is pinned against
 * ProtectedPages, so a page that loses its auth middleware fails here instead of leaving the loop.
 * Parameterised pages get real IDs of existing records, so the redirect is not a 404 in disguise.
 */
final class GuestAccessTest extends TestCase
{
    use RefreshDatabase;

    #[Group('req-1.10')]
    public function test_1_10_guest_redirected_to_sign_in_from_every_protected_page(): void
    {
        // Pin the set: exactly these pages need sign-in, and every other HTML page is a guest page.
        $this->assertSame(ProtectedPages::PAGES, ProtectedPages::names(ProtectedPages::pages()), 'The pages behind the auth middleware.');
        $this->assertSame(
            ProtectedPages::GUEST_PAGES,
            ProtectedPages::names(RouteInventory::htmlPages()->reject(
                static fn (Route $route): bool => in_array($route->getName(), ProtectedPages::PAGES, true),
            )),
            'Every other HTML page is a guest page; a miner or profile page here has lost its auth middleware.',
        );

        [$owner, $miner] = $this->ownerWithMiner();

        foreach (ProtectedPages::pages() as $route) {
            $url = ProtectedPages::url($route, ['miner' => $miner->id, 'user' => $owner->id]);

            $this->freshBrowser();
            $response = $this->get($url);

            $response->assertRedirect(route('login'));
            $this->assertGuest();
            $this->assertStringNotContainsString($miner->name, (string) $response->getContent(), "{$url}: no miner data for a guest.");
            $this->assertStringNotContainsString($owner->name, (string) $response->getContent(), "{$url}: no account data for a guest.");
        }

        // Control: the same URLs open for the owner, so the redirects above are about sign-in.
        foreach (ProtectedPages::pages() as $route) {
            $url = ProtectedPages::url($route, ['miner' => $miner->id, 'user' => $owner->id]);

            $this->freshBrowser();
            $response = $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => now()->unix()])->get($url);

            $this->assertSame(200, $response->getStatusCode(), "{$url}: the owner opens the page.");
        }
    }

    /** The miner and profile data behind non-page GET routes (the picture, 2FA endpoints) is not served to guests either. */
    #[Group('req-1.10')]
    public function test_1_10_guest_redirected_to_sign_in_from_every_protected_non_page_route(): void
    {
        $nonPages = ProtectedPages::allGetRoutes()->reject(
            static fn (Route $route): bool => in_array($route->getName(), ProtectedPages::PAGES, true),
        );
        $this->assertSame(ProtectedPages::NON_PAGES, ProtectedPages::names($nonPages));

        [$owner, $miner] = $this->ownerWithMiner();

        foreach ($nonPages as $route) {
            $url = ProtectedPages::url($route, ['miner' => $miner->id, 'user' => $owner->id]);

            $this->freshBrowser();
            $this->get($url)->assertRedirect(route('login'));
            $this->assertGuest();
        }
    }

    #[Group('req-1.10')]
    public function test_1_10_home_sends_a_guest_to_sign_in_and_a_user_to_the_miner_list(): void
    {
        $this->get('/')->assertRedirect(route('login'));
        $this->assertGuest();

        // The sign-in page itself opens for a guest: the redirect target is a real page.
        $this->freshBrowser();
        $this->get(route('login'))->assertOk()->assertSeeText('Sign in');

        $this->freshBrowser();
        $this->actingAs(User::factory()->create())->get('/')->assertRedirect(route('miners.index'));
    }

    /**
     * @return array{0: User, 1: Miner} a user, loaded back with every column (strict model mode),
     *                                  and one of their miners, with names a page would show
     */
    private function ownerWithMiner(): array
    {
        $owner = User::factory()->create(['name' => 'Owner Ottoline', 'email' => 'owner@example.com']);
        $miner = Miner::factory()->for($owner)->create(['name' => 'Rig Ottoline-07']);

        return [$owner->fresh(), $miner];
    }
}
