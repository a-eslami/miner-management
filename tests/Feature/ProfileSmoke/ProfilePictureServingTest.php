<?php

namespace Tests\Feature\ProfileSmoke;

use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ImageFixtures;
use Tests\Support\LogCapture;
use Tests\TestCase;

/**
 * Task 10: reading a profile picture back through profile-pictures.show (7.8, 7.9, 10.7; design
 * "API contracts", "Upload: why a disguised script can never run", layer 5; threats TH05, TH09).
 */
final class ProfilePictureServingTest extends TestCase
{
    use InteractsWithProfilePictures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The reviewer stack: SecurityHeaders adds its own page CSP unless debug is on.
        config(['app.debug' => false]);

        Storage::fake('profile_pictures');
    }

    /** 7.8, 10.7: the owner gets the stored WebP with fixed, strict headers. */
    #[Group('req-7.8')]
    #[Group('req-10.7')]
    public function test_7_8_10_7_the_owner_gets_their_picture_with_fixed_headers(): void
    {
        $user = $this->userWithPicture();
        $name = (string) $this->rawPicturePath($user);

        $response = $this->actingAs($user)->get(route('profile-pictures.show', $user))->assertOk();

        $this->assertSame($this->storedBytes($name), $response->getContent(), 'The stored bytes, unchanged.');
        $response->assertHeader('Content-Type', 'image/webp');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        $response->assertHeader('Content-Disposition', 'inline; filename="profile-picture.webp"');
        $response->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');

        // Cache-Control: private, no-store. Symfony stores directives sorted, so the header reads
        // "no-store, private"; the directives are what count.
        $this->assertTrue($response->headers->hasCacheControlDirective('private'), 'Cache-Control: private');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'), 'Cache-Control: no-store');
        $this->assertFalse($response->headers->hasCacheControlDirective('public'));
        $this->assertSame(['no-store', 'private'], $this->cacheControlDirectives($response));

        // The middleware's own headers are added, but never replace the ones set by the controller.
        $this->assertNotSame(SecurityHeaders::CONTENT_SECURITY_POLICY, $response->headers->get('Content-Security-Policy'));
        $response->assertHeader('X-Frame-Options', 'DENY');
        $this->assertSame(1, count($response->headers->all('content-security-policy')), 'One CSP header.');
        $this->assertSame(1, count($response->headers->all('content-type')), 'One Content-Type header.');
    }

    /** 10.7: the same headers with debug on (the developer overlay), where the page CSP is skipped. */
    #[Group('req-10.7')]
    public function test_10_7_the_headers_do_not_depend_on_debug_mode(): void
    {
        config(['app.debug' => true]);
        $user = $this->userWithPicture();

        $this->actingAs($user)->get(route('profile-pictures.show', $user))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/webp')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
    }

    /**
     * 7.9: another user's picture is a 404, identical to the 404 for a user without a picture, a
     * user that does not exist, and a picture whose file is missing.
     */
    #[Group('req-7.9')]
    public function test_7_9_another_users_picture_is_the_same_404_as_a_missing_one(): void
    {
        $owner = $this->userWithPicture();
        $viewer = User::factory()->create();
        $withoutPicture = User::factory()->create();
        $logs = LogCapture::start();

        $othersPicture = $this->actingAs($viewer)->get(route('profile-pictures.show', $owner));
        $noPicture = $this->actingAs($viewer)->get(route('profile-pictures.show', $withoutPicture));
        $ownNoPicture = $this->actingAs($viewer)->get(route('profile-pictures.show', $viewer));
        $noUser = $this->actingAs($viewer)->get('/profile-pictures/999999');

        foreach ([$othersPicture, $noPicture, $ownNoPicture, $noUser] as $response) {
            $response->assertNotFound();
            $this->assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'));
            $this->assertSame($noUser->getContent(), $response->getContent(), 'The same page for every cause.');
            $this->assertStringNotContainsString('RIFF', (string) $response->getContent());
        }

        // A path whose file has gone missing is the same 404 too, for the owner.
        Storage::disk('profile_pictures')->delete((string) $this->rawPicturePath($owner));
        $missingFile = $this->actingAs($owner)->get(route('profile-pictures.show', $owner))->assertNotFound();
        $this->assertSame($noUser->getContent(), $missingFile->getContent());

        // JSON clients get the uniform JSON 404.
        $this->actingAs($viewer)->getJson(route('profile-pictures.show', $owner))
            ->assertNotFound()
            ->assertExactJson(['message' => 'Not found.']);

        $this->assertSame([], $logs->records('security'), 'Nothing to log for a picture request.');
    }

    /** Only a name the upload Action could have written is ever used as a path (TH09). */
    #[Group('req-7.9')]
    public function test_7_9_a_stored_value_that_is_not_a_generated_name_is_never_read(): void
    {
        $user = User::factory()->create();
        Storage::disk('profile_pictures')->put('secret.txt', 'not a picture');

        foreach (['secret.txt', '../profile_pictures/secret.txt', str_repeat('a', 40).'.php'] as $value) {
            $user->forceFill(['profile_picture_path' => $value])->save();

            $this->actingAs($user)->get(route('profile-pictures.show', $user))->assertNotFound();
        }
    }

    /** 7.8: a signed-out visitor is sent to sign in, as on every other page. */
    #[Group('req-7.8')]
    public function test_7_8_a_guest_is_sent_to_the_sign_in_page(): void
    {
        $owner = $this->userWithPicture();
        $this->startNewBrowserRequest();

        $this->get(route('profile-pictures.show', $owner))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    private function userWithPicture(): User
    {
        $user = User::factory()->create();

        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::png(64, 32), 'me.png', 'image/png'))
            ->assertSessionHasNoErrors();

        $this->assertMatchesRegularExpression(self::STORED_NAME, (string) $this->rawPicturePath($user));

        return $user->fresh();
    }

    /** @return list<string> the Cache-Control directives as sent, in order */
    private function cacheControlDirectives(TestResponse $response): array
    {
        return array_map('trim', explode(',', (string) $response->headers->get('Cache-Control')));
    }
}
