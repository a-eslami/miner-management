<?php

namespace Tests\Feature\ProfileSmoke;

use App\Actions\StoreProfilePicture;
use App\Http\Controllers\ProfilePictureController;
use App\Http\Requests\UpdateProfilePictureRequest;
use App\Models\User;
use App\Support\ImageSanitizer;
use App\Support\SecurityLog;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ImageFixtures;
use Tests\Support\LogCapture;
use Tests\TestCase;

/**
 * Task 10: the `profile-picture` limiter (10.6, threat TH06; design "Added limits", TS4). 10
 * uploads per minute per signed-in user; the 11th gets the standard 429 before anything is
 * validated, decoded or stored. All requests share one frozen instant; travel() moves past it.
 */
final class ProfilePictureRateLimitTest extends TestCase
{
    use InteractsWithProfilePictures;
    use RefreshDatabase;

    /** Set to true to make any validation or storing of an upload fail the test loudly. */
    private bool $refuseProcessing = false;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        Storage::fake('profile_pictures');

        $this->freezeTime();
        $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'UTC'));

        // While armed, resolving the Form Request (which validates and reads the image header) or
        // the Action (which decodes and stores) throws, so a request that reached either one
        // would answer 500 instead of 429.
        $this->app->resolving(UpdateProfilePictureRequest::class, function (): void {
            if ($this->refuseProcessing) {
                throw new LogicException('The upload was validated although it should have been refused.');
            }
        });
        $this->app->bind(StoreProfilePicture::class, function ($app): StoreProfilePicture {
            if ($this->refuseProcessing) {
                throw new LogicException('The upload was processed although it should have been refused.');
            }

            return new StoreProfilePicture($app->make(ImageSanitizer::class));
        });
    }

    #[Group('req-10.6')]
    public function test_10_6_the_limiter_allows_10_uploads_per_minute_per_user(): void
    {
        $limits = RateLimiter::limiter('profile-picture')(
            tap(Request::create('/profile-pictures', 'POST'), fn (Request $request) => $request->setUserResolver(fn () => User::factory()->make(['id' => 42]))),
        );

        $this->assertInstanceOf(Limit::class, $limits);
        $this->assertSame(['profile-picture:42', 10, 60], [$limits->key, $limits->maxAttempts, $limits->decaySeconds]);
    }

    /** 10.6: the 11th upload in a minute gets 429; nothing is validated, decoded or stored. */
    #[Group('req-10.6')]
    public function test_10_6_the_11th_upload_in_a_minute_gets_429_and_nothing_is_decoded_or_stored(): void
    {
        $user = User::factory()->create();

        for ($i = 1; $i <= 10; $i++) {
            $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::png(), "p{$i}.png", 'image/png'))
                ->assertRedirect(route('profile.show'))
                ->assertSessionHas('status', ProfilePictureController::UPDATED);
        }

        $current = $this->rawPicturePath($user);
        $this->assertSame([$current], $this->storedFiles());

        $this->refuseProcessing = true;
        $logs = LogCapture::start();

        // A valid image and one that would be refused and logged: both stop at the limiter. Each
        // refusal writes exactly one upload.rejected line, from the limiter (S-L4, NFR-5).
        foreach ([ImageFixtures::png(), ImageFixtures::jpegWithCommentPayload()] as $n => $bytes) {
            $this->uploadPicture($user, ImageFixtures::upload($bytes, 'eleven.png', 'image/png'))
                ->assertStatus(429)
                ->assertHeader('Retry-After', '60')
                ->assertHeader('X-RateLimit-Limit', '10')
                ->assertHeader('X-RateLimit-Remaining', '0');

            $records = $this->rejections($logs);
            $this->assertCount($n + 1, $records, 'One line per refused upload.');
            $this->assertSame([
                'event' => SecurityLog::UPLOAD_REJECTED,
                'user_id' => $user->id,
                'ip' => self::CLIENT_IP,
                'route' => 'profile-pictures.store',
                'method' => 'POST',
                'reason' => 'too_many_attempts',
            ], $records[$n]->context, 'The limiter refused it; nothing was validated (that would log another reason).');
        }

        $this->assertSame($current, $this->rawPicturePath($user), 'The picture did not change.');
        $this->assertSame([$current], $this->storedFiles(), 'Nothing was stored.');

        // The JSON form of the refusal.
        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::png(), 'eleven.png', 'image/png'), json: true)
            ->assertStatus(429)
            ->assertExactJson(['message' => 'Too Many Attempts.']);

        // Still refused at +59 s; allowed once the minute has passed.
        $this->travel(59)->seconds();
        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::png(), 'later.png', 'image/png'))
            ->assertStatus(429)
            ->assertHeader('Retry-After', '1');

        $this->travel(2)->seconds();
        $this->refuseProcessing = false;
        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::png(), 'later.png', 'image/png'))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHas('status', ProfilePictureController::UPDATED);
        $this->assertNotSame($current, $this->rawPicturePath($user));
    }

    /** 10.6: refused uploads count too, and the limit is per user, not shared. */
    #[Group('req-10.6')]
    public function test_10_6_every_upload_counts_and_each_user_has_their_own_limit(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        for ($i = 1; $i <= 10; $i++) {
            $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::phpScript(), 'shell.jpg', 'image/jpeg'))
                ->assertSessionHasErrors('picture');
        }

        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::png(), 'valid.png', 'image/png'))
            ->assertStatus(429);
        $this->assertNothingStored($user);

        $this->uploadPicture($other, ImageFixtures::upload(ImageFixtures::png(), 'valid.png', 'image/png'))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasNoErrors();
        $this->assertIsString($this->rawPicturePath($other));
    }
}
