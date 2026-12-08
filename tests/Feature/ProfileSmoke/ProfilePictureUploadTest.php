<?php

namespace Tests\Feature\ProfileSmoke;

use App\Exceptions\ImageRejected;
use App\Http\Controllers\ProfilePictureController;
use App\Models\User;
use App\Rules\NotPhpFileName;
use finfo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ImageFixtures;
use Tests\Support\ImageInspector;
use Tests\Support\LogCapture;
use Tests\TestCase;

/**
 * Task 10: uploading a profile picture through profile-pictures.store (7.1-7.6, 7.10-7.12, 8.2,
 * 8.3, NFR-4, NFR-5; design "Upload: why a disguised script can never run", ADR-36).
 *
 * Every upload is a real UploadedFile built by ImageFixtures (never UploadedFile::fake(), whose
 * MIME type comes from the name), so the content checks see what a browser would send. The
 * traceability tests for Requirement 7 come in task 14.
 */
final class ProfilePictureUploadTest extends TestCase
{
    use InteractsWithProfilePictures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('profile_pictures');
    }

    // ---------------------------------------------------------------------------------------------
    // Rejected: not an image (7.2, 7.3, 8.2)
    // ---------------------------------------------------------------------------------------------

    /** 8.2: a PHP script renamed to shell.jpg is refused, nothing is stored, and it is logged. */
    #[Group('req-7.3')]
    #[Group('req-8.2')]
    #[Group('req-nfr5')]
    public function test_7_3_8_2_a_php_script_named_shell_jpg_is_rejected_and_nothing_is_stored(): void
    {
        $user = User::factory()->create();
        $bytes = ImageFixtures::phpScript();
        $this->assertFalse(ImageInspector::decode($bytes)['image'], 'Control: the file is not an image.');
        $logs = LogCapture::start();

        $this->uploadPicture($user, ImageFixtures::upload($bytes, 'shell.jpg', 'image/jpeg'))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasErrors(['picture' => ImageRejected::NOT_AN_ALLOWED_IMAGE]);

        $this->assertNothingStored($user);
        $this->assertOneRejection($logs, $user, 'mimes');
        // NFR-4: neither the file name nor any of its bytes reach a log.
        $logs->assertNothingContains(ImageFixtures::MARKER, '<?php', 'shell.jpg');
    }

    /**
     * TS2.1 A1-A7: none of these decodes as an allowed image, whatever its name or client type.
     * Each is refused with a field error (never a 500), stores nothing and writes one log record.
     */
    #[DataProvider('payloadCases')]
    #[Group('req-7.2')]
    #[Group('req-7.3')]
    public function test_7_3_files_that_are_not_allowed_images_are_rejected(string $builder, string $clientName, string $clientMime, string $reason): void
    {
        $user = User::factory()->create();
        $logs = LogCapture::start();

        $this->uploadPicture($user, ImageFixtures::uploadCase($builder, $clientName, $clientMime))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasErrors(['picture' => ImageRejected::NOT_AN_ALLOWED_IMAGE]);

        $this->assertNothingStored($user);
        $this->assertOneRejection($logs, $user, $reason);
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> */
    public static function payloadCases(): array
    {
        // Every case fails the content-based mimes rule, except the truncated JPEG: its header is
        // a real JPEG header, so only ImageSanitizer's full decode catches it (undecodable).
        $reasons = ['A7 first half of a real JPEG' => 'undecodable'];

        $cases = [];

        foreach (ImageFixtures::payloadCases() as $name => [$builder, $clientName, $clientMime]) {
            $cases[$name] = [$builder, $clientName, $clientMime, $reasons[$name] ?? 'mimes'];
        }

        return $cases;
    }

    /**
     * Gate 2 L3: a file that starts like a JPEG or PNG (so `mimes` passes) but whose header
     * getimagesize() cannot read gets the image-type message and reason `undecodable`, not the
     * pixel-size message of the `dimensions` rule.
     */
    #[DataProvider('unreadableHeaderCases')]
    #[Group('req-7.2')]
    #[Group('req-7.3')]
    public function test_7_2_a_file_whose_image_header_cannot_be_read_gets_the_image_type_message(string $bytes, string $clientName, string $clientMime): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'hdr');
        file_put_contents($tmp, $bytes);
        $this->assertContains((string) (new finfo(FILEINFO_MIME_TYPE))->file($tmp), ['image/jpeg', 'image/png'], 'Control: finfo sees an image, so mimes passes.');
        $this->assertFalse(@getimagesize($tmp), 'Control: the header cannot be read.');
        unlink($tmp);

        $user = User::factory()->create();
        $logs = LogCapture::start();

        $this->uploadPicture($user, ImageFixtures::upload($bytes, $clientName, $clientMime))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasErrors(['picture' => ImageRejected::NOT_AN_ALLOWED_IMAGE]);

        $this->assertNothingStored($user);
        $this->assertOneRejection($logs, $user, 'undecodable');
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function unreadableHeaderCases(): array
    {
        $png = ImageFixtures::png();

        return [
            'JPEG cut inside its first segment' => [substr(ImageFixtures::jpeg(), 0, 12), 'photo.jpg', 'image/jpeg'],
            'PNG cut inside IHDR' => [substr($png, 0, 20), 'photo.png', 'image/png'],
        ];
    }

    /** The JSON form of a refusal: 422 with the field error, nothing stored. */
    #[Group('req-7.3')]
    public function test_7_3_a_json_upload_of_a_php_script_gets_422(): void
    {
        $user = User::factory()->create();

        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::phpScript(), 'shell.jpg', 'image/jpeg'), json: true)
            ->assertStatus(422)
            ->assertJsonPath('errors.picture.0', ImageRejected::NOT_AN_ALLOWED_IMAGE);

        $this->assertNothingStored($user);
    }

    // ---------------------------------------------------------------------------------------------
    // Rejected: PHP code in a real image (7.12, ADR-36)
    // ---------------------------------------------------------------------------------------------

    /** 7.12: a real JPEG named photo.jpg with "<?php" in a COM segment is refused before decoding. */
    #[Group('req-7.12')]
    #[Group('req-nfr5')]
    public function test_7_12_a_real_jpeg_named_photo_jpg_with_php_in_a_comment_is_rejected(): void
    {
        $user = User::factory()->create();
        $bytes = ImageFixtures::jpegWithCommentPayload();
        $this->assertNotFalse(ImageInspector::decode($bytes)['image'], 'Control: the file is a valid JPEG.');
        $this->assertStringContainsString('<?php', $bytes, 'Control: it carries PHP code.');
        $logs = LogCapture::start();

        $this->uploadPicture($user, ImageFixtures::upload($bytes, 'photo.jpg', 'image/jpeg'))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasErrors(['picture' => ImageRejected::CONTAINS_PHP_CODE]);

        $this->assertNothingStored($user);
        $this->assertOneRejection($logs, $user, 'php_code');
        $logs->assertNothingContains(ImageFixtures::MARKER, '<?php', 'photo.jpg');
    }

    /** TS2.2 B1-B4 and B3b under ADR-36: every real image carrying raw "<?php" is refused. */
    #[DataProvider('carrierCases')]
    #[Group('req-7.12')]
    public function test_7_12_real_images_carrying_raw_php_code_are_rejected(string $builder, string $clientName, string $clientMime): void
    {
        $user = User::factory()->create();
        $bytes = ImageFixtures::make($builder);
        $this->assertNotFalse(ImageInspector::decode($bytes)['image'], 'Control: a valid image.');
        $this->assertStringContainsString('<?php', $bytes, 'Control: it carries PHP code.');
        $logs = LogCapture::start();

        $this->uploadPicture($user, ImageFixtures::upload($bytes, $clientName, $clientMime))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasErrors(['picture' => ImageRejected::CONTAINS_PHP_CODE]);

        $this->assertNothingStored($user);
        $this->assertOneRejection($logs, $user, 'php_code');
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function carrierCases(): array
    {
        return ImageFixtures::carrierCases();
    }

    /** 7.12: the scan ignores letter case and also finds a phar stub. */
    #[Group('req-7.12')]
    public function test_7_12_mixed_case_open_tags_and_phar_stubs_are_rejected(): void
    {
        $user = User::factory()->create();

        foreach (['<?PhP echo 1;', '__HALT_COMPILER(); ?>', '__halt_compiler();'] as $code) {
            $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::jpegWithCommentPayload($code), 'photo.jpg', 'image/jpeg'))
                ->assertSessionHasErrors(['picture' => ImageRejected::CONTAINS_PHP_CODE]);
        }

        $this->assertNothingStored($user);
    }

    // ---------------------------------------------------------------------------------------------
    // Rejected: a PHP-executable file name (7.11, ADR-36)
    // ---------------------------------------------------------------------------------------------

    /** 7.11: a real PNG named photo.php is refused, although its content is a valid image. */
    #[Group('req-7.11')]
    #[Group('req-nfr5')]
    public function test_7_11_a_real_png_named_photo_php_is_rejected(): void
    {
        $user = User::factory()->create();
        $logs = LogCapture::start();

        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::png(), 'photo.php', 'image/png'))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasErrors(['picture' => NotPhpFileName::MESSAGE]);

        $this->assertNothingStored($user);
        // The name check runs before the content checks (bail), so it is the only reason.
        $this->assertOneRejection($logs, $user, 'php_extension');
        $logs->assertNothingContains('photo.php');
    }

    /**
     * 7.11: every PHP-executable extension, in any letter case, including the disguises the rule
     * documents. ".php6" is the case Laravel's own mimes rule would let through
     * (ValidatesAttributes::shouldBlockPhpUpload has no php6), so the explicit rule does real work.
     */
    #[DataProvider('phpFileNames')]
    #[Group('req-7.11')]
    public function test_7_11_php_executable_names_are_rejected_in_any_letter_case(string $clientName): void
    {
        $user = User::factory()->create();
        $logs = LogCapture::start();

        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::png(), $clientName, 'image/png'))
            ->assertSessionHasErrors(['picture' => NotPhpFileName::MESSAGE]);

        $this->assertNothingStored($user);
        $this->assertOneRejection($logs, $user, 'php_extension');
    }

    /** @return array<string, array{0: string}> */
    public static function phpFileNames(): array
    {
        $names = [
            'photo.php', 'photo.PHP', 'photo.Php', 'photo.php3', 'photo.php4', 'photo.php5', 'photo.php6',
            'photo.PHP7', 'photo.php8', 'photo.phtml', 'photo.pHtMl', 'photo.phar', 'photo.PHAR',
            'A8 ../../public/x.php' => '../../public/x.php',
            'A8 x.php NUL .jpg' => "x.php\0.jpg",
            'trailing dot' => 'photo.php.',
            'trailing space' => 'photo.php ',
        ];

        $cases = [];

        foreach ($names as $key => $name) {
            $cases[is_string($key) ? $key : $name] = [$name];
        }

        return $cases;
    }

    /**
     * 7.2, 7.6: a name can only cause a rejection, never an acceptance. These names do not end in a
     * PHP extension; the content is a real PNG, so each is accepted and stored under a server name.
     */
    #[DataProvider('harmlessNames')]
    #[Group('req-7.2')]
    #[Group('req-7.6')]
    public function test_7_2_other_names_and_client_types_play_no_part(string $clientName, string $clientMime): void
    {
        $user = User::factory()->create();

        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::png(), $clientName, $clientMime))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasNoErrors();

        [$name] = $this->storedFiles();
        $this->assertMatchesRegularExpression(self::STORED_NAME, $name);
        $this->assertSame($name, $this->rawPicturePath($user));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function harmlessNames(): array
    {
        return [
            'B5 PNG named photo.jpg sent as image/gif' => ['photo.jpg', 'image/gif'],
            'PNG named photo.php.jpg' => ['photo.php.jpg', 'image/jpeg'],
            'PNG sent as text/plain' => ['photo.png', 'text/plain'],
            'PNG without an extension' => ['photo', 'application/octet-stream'],
            'PNG named php.png' => ['php.png', 'image/png'],
        ];
    }

    // ---------------------------------------------------------------------------------------------
    // Accepted: stored as a new WebP under a random name (7.1, 7.5, 7.6)
    // ---------------------------------------------------------------------------------------------

    /**
     * 7.1, 7.5, 7.6: a real PNG, JPEG or WebP is stored as a newly encoded WebP, fitted within
     * 512 px, under a random 40-character name plus ".webp", and the user's path points at it.
     */
    #[DataProvider('allowedImages')]
    #[Group('req-7.1')]
    #[Group('req-7.5')]
    #[Group('req-7.6')]
    public function test_7_1_a_real_image_is_stored_as_a_new_webp_under_a_random_name(string $bytes, string $clientName, string $clientMime, int $width, int $height): void
    {
        $user = User::factory()->create();
        $logs = LogCapture::start();

        $this->uploadPicture($user, ImageFixtures::upload($bytes, $clientName, $clientMime), extra: [
            // Mass assignment (TH02): only the Action decides the stored name.
            'profile_picture_path' => '../../.env',
        ])
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', ProfilePictureController::UPDATED);

        $files = $this->storedFiles();
        $this->assertCount(1, $files, 'Exactly one file.');
        [$name] = $files;

        // 7.6: a random server-generated name with the extension of the format the server encoded.
        $this->assertMatchesRegularExpression(self::STORED_NAME, $name);
        $this->assertStringNotContainsString(pathinfo($clientName, PATHINFO_FILENAME), $name);
        $this->assertSame($name, $this->rawPicturePath($user));

        // 7.5: a newly encoded WebP, not the uploaded bytes.
        $stored = $this->storedBytes($name);
        $this->assertSame('RIFF', substr($stored, 0, 4));
        $this->assertSame('WEBP', substr($stored, 8, 4));
        $this->assertSame('webp', ImageInspector::format($stored));
        $this->assertNotSame(hash('sha256', $bytes), hash('sha256', $stored));
        ImageInspector::assertCleanWebp($stored);

        $decoded = ImageInspector::decode($stored);
        $this->assertNotFalse($decoded['image'], 'The stored file decodes.');
        $this->assertSame([$width, $height], [imagesx($decoded['image']), imagesy($decoded['image'])]);

        $this->assertSame([], $this->rejections($logs), 'Nothing refused.');
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: int, 4: int}> */
    public static function allowedImages(): array
    {
        return [
            'PNG 600 x 300 is fitted to 512 x 256' => [ImageFixtures::png(600, 300), 'wide.png', 'image/png', 512, 256],
            'JPEG 300 x 600 is fitted to 256 x 512' => [ImageFixtures::jpeg(300, 600), 'tall.jpg', 'image/jpeg', 256, 512],
            'WebP 16 x 16 is never enlarged' => [ImageFixtures::webp(), 'small.webp', 'image/webp', 16, 16],
            'C2 control: palette PNG 4000 x 4000' => [ImageFixtures::pngMaxDimensionControl(), 'max.png', 'image/png', 512, 512],
        ];
    }

    /** 7.6: the same bytes uploaded twice get two different names. */
    #[Group('req-7.6')]
    public function test_7_6_the_same_bytes_twice_get_two_different_names(): void
    {
        $user = User::factory()->create();
        $bytes = ImageFixtures::png();

        $this->uploadPicture($user, ImageFixtures::upload($bytes, 'a.png', 'image/png'))->assertSessionHasNoErrors();
        $first = $this->rawPicturePath($user);

        $this->uploadPicture($user, ImageFixtures::upload($bytes, 'a.png', 'image/png'))->assertSessionHasNoErrors();
        $second = $this->rawPicturePath($user);

        $this->assertIsString($first);
        $this->assertIsString($second);
        $this->assertNotSame($first, $second);
    }

    /** NFR-4, 7.5: EXIF with a GPS location (and no PHP) is accepted; the stored copy has no EXIF. */
    #[Group('req-nfr4')]
    #[Group('req-7.5')]
    public function test_nfr4_exif_with_a_gps_location_is_not_kept(): void
    {
        $user = User::factory()->create();
        $bytes = ImageFixtures::jpegWithExifGpsPayload(ImageFixtures::MARKER);

        // Controls: a real JPEG whose EXIF holds a GPS position and the marker, and no PHP code.
        $tiff = ImageInspector::jpegExifTiff($bytes);
        $this->assertNotNull($tiff);
        $this->assertNotSame([], ImageInspector::exifTags($tiff)['gps'], 'The upload has a GPS IFD.');
        $this->assertStringContainsString(ImageFixtures::MARKER, $bytes);
        $this->assertFalse(stripos($bytes, '<?php'));

        $this->uploadPicture($user, ImageFixtures::upload($bytes, 'holiday.jpg', 'image/jpeg'))
            ->assertSessionHasNoErrors();

        $stored = $this->storedBytes((string) $this->rawPicturePath($user));
        ImageInspector::assertCleanWebp($stored);
        ImageInspector::assertNoPayload($stored);
        $this->assertStringNotContainsString('Exif', $stored);
        $this->assertStringNotContainsString("II*\0", $stored, 'No TIFF (EXIF) header.');
    }

    /**
     * 8.3 (b), ADR-36: PHP compressed inside a PNG zTXt chunk is invisible to the byte scan, so the
     * upload is accepted; the re-encoded copy does not keep it.
     */
    #[Group('req-8.3')]
    #[Group('req-7.5')]
    public function test_8_3_a_payload_compressed_in_a_png_ztxt_chunk_does_not_survive(): void
    {
        $user = User::factory()->create();

        $compressed = gzcompress(ImageFixtures::PAYLOAD, 9);
        $bytes = ImageFixtures::insertPngChunkBeforeIend(
            ImageFixtures::png(),
            ImageFixtures::pngChunk('zTXt', "Comment\0\0".$compressed),   // keyword, NUL, method 0 (zlib)
        );

        // Controls: a valid PNG whose zTXt holds the payload, with no raw "<?php" or marker.
        $this->assertNotFalse(ImageInspector::decode($bytes)['image'], 'The PNG decodes.');
        $this->assertSame(ImageFixtures::PAYLOAD, gzuncompress($compressed));
        $this->assertStringContainsString("zTXtComment\0\0", $bytes);
        $this->assertFalse(stripos($bytes, '<?php'), 'No raw PHP open tag.');
        $this->assertFalse(stripos($bytes, '__halt_compiler'), 'No raw phar stub.');
        $this->assertStringNotContainsString(ImageFixtures::MARKER, $bytes);

        $this->uploadPicture($user, ImageFixtures::upload($bytes, 'photo.png', 'image/png'))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasNoErrors();

        $stored = $this->storedBytes((string) $this->rawPicturePath($user));
        ImageInspector::assertCleanWebp($stored);
        ImageInspector::assertNoPayload($stored);
        $this->assertStringNotContainsString('zTXt', $stored);
        $this->assertStringNotContainsString($compressed, $stored);
    }

    // ---------------------------------------------------------------------------------------------
    // Rejected: too large (7.4)
    // ---------------------------------------------------------------------------------------------

    /** 7.4: one byte over 2 MB is refused; exactly 2 MB is accepted. */
    #[Group('req-7.4')]
    public function test_7_4_more_than_2_mb_is_rejected_and_exactly_2_mb_is_accepted(): void
    {
        $user = User::factory()->create();
        $logs = LogCapture::start();
        $tooBig = ImageFixtures::pngOneByteOverLimit();
        $this->assertSame(2_097_153, strlen($tooBig));

        $this->uploadPicture($user, ImageFixtures::upload($tooBig, 'big.png', 'image/png'))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasErrors(['picture' => ImageRejected::TOO_LARGE]);

        $this->assertNothingStored($user);
        $this->assertOneRejection($logs, $user, 'max');

        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::pngAtLimitControl(), 'limit.png', 'image/png'))
            ->assertSessionHasNoErrors();
        $this->assertCount(1, $this->storedFiles());
    }

    /**
     * 7.4, ADR-25: a file PHP refused to accept (10-12 MB is over upload_max_filesize) is a field
     * error, logged with the reason "uploaded"; nothing is stored.
     */
    #[Group('req-7.4')]
    #[Group('req-nfr5')]
    public function test_7_4_a_file_php_did_not_accept_is_rejected_and_logged(): void
    {
        $user = User::factory()->create();
        $logs = LogCapture::start();
        $path = ImageFixtures::upload(ImageFixtures::png(), 'big.jpg', 'image/jpeg')->getRealPath();
        $failed = new UploadedFile((string) $path, 'big.jpg', 'image/jpeg', UPLOAD_ERR_INI_SIZE, true);

        $this->uploadPicture($user, $failed)
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasErrors('picture');

        $this->assertNothingStored($user);
        $this->assertOneRejection($logs, $user, 'uploaded');
    }

    /**
     * 7.4, TS2.3: real dimensions over 4000 px and header bombs (a few hundred bytes claiming tens
     * of thousands of pixels a side) are refused from the header, without decoding: the memory used
     * by the whole request stays far below what decoding even a 4000 x 4000 image would take.
     */
    #[DataProvider('oversizeDimensionCases')]
    #[Group('req-7.4')]
    public function test_7_4_too_many_pixels_and_header_bombs_are_rejected_without_decoding(string $builder, string $clientName, string $clientMime): void
    {
        $user = User::factory()->create();
        $bytes = ImageFixtures::make($builder);
        $claimed = ImageInspector::headerSize($bytes)['size'];
        $this->assertIsArray($claimed);
        $this->assertTrue($claimed[0] > 4000 || $claimed[1] > 4000, 'Control: the header claims more than 4000 px.');
        $upload = ImageFixtures::upload($bytes, $clientName, $clientMime);
        $logs = LogCapture::start();

        $before = memory_get_usage();
        memory_reset_peak_usage();

        $this->uploadPicture($user, $upload)
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasErrors(['picture' => ImageRejected::TOO_MANY_PIXELS]);

        $this->assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $before, 'No pixel buffer was allocated.');
        $this->assertNothingStored($user);
        $this->assertOneRejection($logs, $user, 'dimensions');
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function oversizeDimensionCases(): array
    {
        return array_filter(
            ImageFixtures::oversizeCases(),
            static fn (array $case): bool => $case[0] !== 'pngOneByteOverLimit',
        );
    }

    // ---------------------------------------------------------------------------------------------
    // Replacing a picture (7.10)
    // ---------------------------------------------------------------------------------------------

    /** 7.10: a new picture deletes the previous file; a refused upload keeps the current one. */
    #[Group('req-7.10')]
    public function test_7_10_a_new_picture_deletes_the_previous_file_and_a_rejected_upload_keeps_it(): void
    {
        $user = User::factory()->create();

        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::png(), 'first.png', 'image/png'))->assertSessionHasNoErrors();
        $first = $this->rawPicturePath($user);
        $this->assertSame([$first], $this->storedFiles());

        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::jpeg(), 'second.jpg', 'image/jpeg'))->assertSessionHasNoErrors();
        $second = $this->rawPicturePath($user);
        $this->assertNotSame($first, $second);
        $this->assertSame([$second], $this->storedFiles(), 'The first file is gone.');

        // A refused upload, at each layer: content type, PHP name, PHP code, undecodable data.
        $refused = [
            ImageFixtures::upload(ImageFixtures::phpScript(), 'shell.jpg', 'image/jpeg'),
            ImageFixtures::upload(ImageFixtures::png(), 'photo.php', 'image/png'),
            ImageFixtures::upload(ImageFixtures::jpegWithCommentPayload(), 'photo.jpg', 'image/jpeg'),
            ImageFixtures::upload(ImageFixtures::truncatedJpeg(), 'photo.jpg', 'image/jpeg'),
        ];

        foreach ($refused as $upload) {
            $this->uploadPicture($user, $upload)->assertSessionHasErrors('picture');

            $this->assertSame($second, $this->rawPicturePath($user), 'The current picture stays.');
            $this->assertSame([$second], $this->storedFiles(), 'Its file stays and nothing is added.');
        }
    }

    /** Other users' pictures are never touched by an upload. */
    #[Group('req-7.10')]
    public function test_7_10_an_upload_only_replaces_the_uploaders_own_picture(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $this->uploadPicture($alice, ImageFixtures::upload(ImageFixtures::png(), 'a.png', 'image/png'))->assertSessionHasNoErrors();
        $alicePicture = $this->rawPicturePath($alice);

        $this->uploadPicture($bob, ImageFixtures::upload(ImageFixtures::png(), 'b.png', 'image/png'))->assertSessionHasNoErrors();
        $this->uploadPicture($bob, ImageFixtures::upload(ImageFixtures::jpeg(), 'b.jpg', 'image/jpeg'))->assertSessionHasNoErrors();

        $this->assertSame($alicePicture, $this->rawPicturePath($alice));
        $this->assertContains($alicePicture, $this->storedFiles());
        $this->assertCount(2, $this->storedFiles());
    }
}
