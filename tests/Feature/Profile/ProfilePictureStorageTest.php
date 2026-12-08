<?php

namespace Tests\Feature\Profile;

use App\Actions\StoreProfilePicture;
use App\Http\Requests\UpdateProfilePictureRequest;
use App\Models\User;
use App\Support\ImageSanitizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\ProfileSmoke\InteractsWithProfilePictures;
use Tests\Support\ImageFixtures;
use Tests\Support\LogCapture;
use Tests\TestCase;

/**
 * Task 14b: what happens to the stored files when a picture is replaced, refused or cannot be
 * saved, and the upload limit (7.10, 10.6; design sequence "profile picture upload", "Added
 * limits", TS2.4, TS4; threat TH06).
 *
 * The design's traceability table lists the 7.10 and 10.6 tests under ProfilePictureUploadTest
 * (task 14a); task 14b's file list puts them here.
 *
 * Every test uses the fake profile_pictures disk and a frozen clock. Uploads are real
 * UploadedFiles from ImageFixtures::upload(). The 10/min limit (10.6) applies per test, so each
 * test other than the 10.6 one stays well below it.
 */
final class ProfilePictureStorageTest extends TestCase
{
    use InteractsWithProfilePictures;
    use RefreshDatabase;

    private const START = '2026-12-08 10:00:00';

    /** While true, validating, decoding or storing an upload throws (10.6 "decode or store nothing"). */
    private bool $refuseProcessing = false;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        Storage::fake('profile_pictures');
        $this->travelTo(Carbon::parse(self::START, 'UTC')->toImmutable());
        $this->freezeTime();

        // The three places an upload could be processed after the limiter: the Form Request (its
        // dimensions rule reads the image header), the Action (stores) and the sanitizer (decodes).
        // While armed, reaching any of them answers 500 instead of the expected 429.
        $this->app->resolving(UpdateProfilePictureRequest::class, function (): void {
            $this->refuseIfArmed('validated');
        });
        $this->app->bind(ImageSanitizer::class, function (): ImageSanitizer {
            $this->refuseIfArmed('decoded');

            return new ImageSanitizer;
        });
        $this->app->bind(StoreProfilePicture::class, function ($app): StoreProfilePicture {
            $this->refuseIfArmed('stored');

            return new StoreProfilePicture($app->make(ImageSanitizer::class));
        });
    }

    // ---------------------------------------------------------------------------------------------
    // 7.10 A new picture replaces the previous file
    // ---------------------------------------------------------------------------------------------

    /**
     * 7.10: each new upload deletes the file of the previous picture, so only the current file is
     * left; another user's file is never touched.
     */
    #[Group('req-7.10')]
    public function test_7_10_new_upload_deletes_previous_file(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $this->uploadPicture($other, ImageFixtures::upload(ImageFixtures::png(20, 20), 'others.png', 'image/png'))
            ->assertSessionHasNoErrors();
        $othersFile = (string) $this->rawPicturePath($other);
        $othersBytes = $this->storedBytes($othersFile);

        $previous = null;

        foreach ([
            ['jpeg', 'first.jpg', 'image/jpeg'],
            ['png', 'second.png', 'image/png'],
            ['webp', 'third.webp', 'image/webp'],
        ] as [$builder, $clientName, $clientMime]) {
            $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::make($builder), $clientName, $clientMime))
                ->assertRedirect(route('profile.show'))
                ->assertSessionHasNoErrors()
                ->assertSessionHas('status', 'Profile picture updated.');

            $current = $this->rawPicturePath($user);
            $this->assertIsString($current);
            $this->assertMatchesRegularExpression(self::STORED_NAME, $current);

            if ($previous !== null) {
                $this->assertNotSame($previous, $current, "{$clientName}: a new file name.");
                $this->assertFalse(Storage::disk('profile_pictures')->exists($previous), "{$clientName}: the previous file is deleted.");
            }

            // Exactly one file for the user (the current one), plus the other user's file.
            $this->assertEqualsCanonicalizing([$othersFile, $current], $this->storedFiles(), $clientName);
            $this->assertSame($othersBytes, $this->storedBytes($othersFile), "{$clientName}: the other user's file is untouched.");

            // The picture route serves the new file.
            $this->assertSame(
                $this->storedBytes($current),
                $this->actingAs($user)->get(route('profile-pictures.show', $user))->assertOk()->getContent(),
            );

            $previous = $current;
        }

        $this->assertSame($othersFile, $this->rawPicturePath($other));
    }

    /**
     * 7.10: a refused upload deletes nothing. The current picture keeps its path and its file,
     * byte for byte, whether the refusal comes from validation or from the Action's byte scan, as a
     * page (302 back with an error) or as JSON (422).
     */
    #[DataProvider('refusedUploads')]
    #[Group('req-7.10')]
    public function test_7_10_rejected_upload_keeps_current_picture(string $builder, string $clientName, string $clientMime, string $reason): void
    {
        $user = User::factory()->create();

        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::png(), 'current.png', 'image/png'))
            ->assertSessionHasNoErrors();
        $current = (string) $this->rawPicturePath($user);
        $currentBytes = $this->storedBytes($current);
        $logs = LogCapture::start();

        $this->uploadPicture($user, ImageFixtures::uploadCase($builder, $clientName, $clientMime))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasErrors('picture');
        $this->assertCurrentPictureKept($user, $current, $currentBytes);

        $this->uploadPicture($user, ImageFixtures::uploadCase($builder, $clientName, $clientMime), json: true)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('picture');
        $this->assertCurrentPictureKept($user, $current, $currentBytes);

        // Control: the refusal was the expected one (NFR-5 records its reason).
        $this->assertSame([$reason, $reason], array_map(
            static fn ($record): mixed => $record->context['reason'],
            $this->rejections($logs),
        ));
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> */
    public static function refusedUploads(): array
    {
        return [
            'PHP script named .jpg (type)' => ['phpScript', 'shell.jpg', 'image/jpeg', 'mimes'],
            'real PNG named .php (PHP extension)' => ['png', 'photo.php', 'image/png', 'php_extension'],
            'real JPEG with PHP in a comment (byte scan, in the Action)' => ['jpegWithCommentPayload', 'photo.jpg', 'image/jpeg', 'php_code'],
            'PNG one byte over 2 MB (size)' => ['pngOneByteOverLimit', 'big.png', 'image/png', 'max'],
            'PNG header claiming 50000 x 50000 (dimensions)' => ['pngHeaderBomb', 'bomb.png', 'image/png', 'dimensions'],
        ];
    }

    /**
     * 7.10, design sequence "profile picture upload": when the database update fails, the
     * previous picture stays (path, file and bytes) and the new file is deleted again, so no
     * orphan is left. A trigger makes SQLite refuse the UPDATE of the column (rolled back with
     * the test's transaction). Once the database accepts updates again, the next upload replaces
     * the picture normally.
     */
    #[Group('req-7.10')]
    public function test_7_10_failed_database_update_keeps_previous_picture_and_leaves_no_orphan_file(): void
    {
        $user = User::factory()->create();

        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::png(), 'current.png', 'image/png'))
            ->assertSessionHasNoErrors();
        $current = (string) $this->rawPicturePath($user);
        $currentBytes = $this->storedBytes($current);

        DB::unprepared("CREATE TRIGGER minertest_14b_refuse_picture BEFORE UPDATE OF profile_picture_path ON users
            BEGIN SELECT RAISE(ABORT, 'minertest 14b: picture update refused'); END");

        $this->uploadPicture($user->fresh(), ImageFixtures::upload(ImageFixtures::jpeg(), 'next.jpg', 'image/jpeg'))
            ->assertStatus(500);

        $this->assertCurrentPictureKept($user, $current, $currentBytes);

        // Recovery: without the trigger, the next upload replaces the picture and its file.
        DB::unprepared('DROP TRIGGER minertest_14b_refuse_picture');

        $this->uploadPicture($user->fresh(), ImageFixtures::upload(ImageFixtures::jpeg(), 'next.jpg', 'image/jpeg'))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasNoErrors();
        $next = $this->rawPicturePath($user);
        $this->assertNotSame($current, $next);
        $this->assertSame([$next], $this->storedFiles());
    }

    // ---------------------------------------------------------------------------------------------
    // 10.6 At most 10 uploads per minute per user
    // ---------------------------------------------------------------------------------------------

    /**
     * 10.6 (TH06): after 10 uploads in a minute, further uploads from that user get HTTP 429, and
     * nothing is validated, decoded or stored (the disk is unchanged, byte for byte) until the
     * minute has passed. Another user is not affected. At +61 s the user can upload again.
     */
    #[Group('req-10.6')]
    public function test_10_6_eleventh_upload_in_a_minute_gets_429_and_stores_nothing(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        for ($i = 1; $i <= 10; $i++) {
            $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::png(16 + $i, 16), "upload-{$i}.png", 'image/png'))
                ->assertRedirect(route('profile.show'))
                ->assertSessionHasNoErrors()
                ->assertSessionHas('status', 'Profile picture updated.');
        }

        $current = (string) $this->rawPicturePath($user);
        $diskBefore = $this->diskSnapshot();
        $this->assertSame([$current], array_keys($diskBefore));

        $this->refuseProcessing = true;
        $logs = LogCapture::start();

        // The 11th and later uploads: a valid image and one that would be refused and logged, as a
        // page and as JSON, all stop at the limiter.
        foreach ([
            [ImageFixtures::png(40, 40), 'eleventh.png', 'image/png'],
            [ImageFixtures::jpegWithCommentPayload(), 'eleventh.jpg', 'image/jpeg'],
        ] as [$bytes, $clientName, $clientMime]) {
            $this->uploadPicture($user, ImageFixtures::upload($bytes, $clientName, $clientMime))
                ->assertStatus(429)
                ->assertHeader('Retry-After', '60');

            $this->uploadPicture($user, ImageFixtures::upload($bytes, $clientName, $clientMime), json: true)
                ->assertStatus(429)
                ->assertHeader('Retry-After', '60')
                ->assertExactJson(['message' => 'Too Many Attempts.']);
        }

        $this->assertSame($diskBefore, $this->diskSnapshot(), 'Nothing stored or deleted.');
        $this->assertSame($current, $this->rawPicturePath($user), 'The picture did not change.');
        // F2 (S-L4): each refusal is logged by the limiter, with reason too_many_attempts; a
        // validated upload would have logged another reason.
        $this->assertSame(array_fill(0, 4, 'too_many_attempts'), array_map(static fn ($record) => $record->context['reason'], $this->rejections($logs)), 'Nothing validated: only the limiter logged.');

        // Another user is not limited.
        $this->refuseProcessing = false;
        $this->uploadPicture($other, ImageFixtures::upload(ImageFixtures::png(), 'others.png', 'image/png'))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Profile picture updated.');
        $othersFile = $this->rawPicturePath($other);
        $this->assertIsString($othersFile);
        $this->assertEqualsCanonicalizing([$current, $othersFile], $this->storedFiles());

        // Still refused just before the minute has passed.
        $this->refuseProcessing = true;
        $this->travel(59)->seconds();
        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::png(40, 40), 'later.png', 'image/png'))
            ->assertStatus(429);
        $this->assertSame($current, $this->rawPicturePath($user));
        $this->assertSame($diskBefore[$current], hash('sha256', $this->storedBytes($current)));

        // Allowed once it has passed: the upload is stored and replaces the picture.
        $this->travel(2)->seconds();
        $this->refuseProcessing = false;
        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::png(40, 40), 'later.png', 'image/png'))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Profile picture updated.');
        $next = $this->rawPicturePath($user);
        $this->assertIsString($next);
        $this->assertNotSame($current, $next);
        $this->assertEqualsCanonicalizing([$next, $othersFile], $this->storedFiles());
    }

    // ---------------------------------------------------------------------------------------------

    private function refuseIfArmed(string $what): void
    {
        if ($this->refuseProcessing) {
            throw new LogicException("The upload was {$what} although the limiter should have refused it.");
        }
    }

    /** The current picture is unchanged: same path, the only file on the disk, same bytes, served. */
    private function assertCurrentPictureKept(User $user, string $current, string $currentBytes): void
    {
        $this->assertSame($current, $this->rawPicturePath($user), 'The path is unchanged.');
        $this->assertSame([$current], $this->storedFiles(), 'The current file is the only file: none deleted, none left behind.');
        $this->assertSame($currentBytes, $this->storedBytes($current), 'The current file is unchanged.');
        $this->assertSame(
            $currentBytes,
            $this->actingAs($user->fresh())->get(route('profile-pictures.show', $user))->assertOk()->getContent(),
            'The current picture is still served.',
        );
    }

    /** @return array<string, string> every file on the fake disk => its SHA-256 */
    private function diskSnapshot(): array
    {
        $snapshot = [];

        foreach ($this->storedFiles() as $file) {
            $snapshot[$file] = hash('sha256', $this->storedBytes($file));
        }

        ksort($snapshot);

        return $snapshot;
    }
}
