<?php

namespace Tests\Feature\Profile;

use App\Models\User;
use FilesystemIterator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Group;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Feature\ProfileSmoke\InteractsWithProfilePictures;
use Tests\Support\ImageFixtures;
use Tests\Support\ImageInspector;
use Tests\TestCase;

/**
 * Task 14a: what a profile picture upload accepts and rejects, one test per criterion (7.1-7.6,
 * 7.11, 7.12, 8.2, 8.3, NFR-4; design "Testing strategy" TS2 and the traceability table; "Upload:
 * why a disguised script can never run", layers 0-3; ADR-6, ADR-7, ADR-8, ADR-31, ADR-36).
 *
 * Every upload is a real UploadedFile from ImageFixtures::upload() (never UploadedFile::fake(),
 * whose MIME type comes from the name), posted to profile-pictures.store. Data providers hold
 * builder names only; the bytes are built inside each test (TS0). Expected messages are written out
 * as the requirements state them, not read from production constants, so a changed message fails.
 * The 10/min upload limit (10.6) is per test, so each data set makes at most two uploads.
 *
 * Out of scope here: the security log records (NFR-5, task 14b), and the HTTP 413 for requests over
 * 12 MB in 7.4, which nginx sends before PHP runs (verification-gate curl check).
 */
final class ProfilePictureUploadTest extends TestCase
{
    use InteractsWithProfilePictures;
    use RefreshDatabase;

    private const NOT_AN_ALLOWED_IMAGE = 'The file must be a JPEG, PNG or WebP image.';

    private const TOO_LARGE = 'The image must be 2 MB or smaller.';

    private const TOO_MANY_PIXELS = 'The image must be at most 4000 × 4000 pixels.';

    private const PHP_EXTENSION = 'Files with a PHP file extension are not accepted.';

    private const PHP_CODE = 'Files that contain PHP code are not accepted.';

    /** TS2.3: peak memory a refused oversize upload may add; decoding 4000 x 4000 alone takes 64 MB. */
    private const MEMORY_LIMIT_BYTES = 64 * 1024 * 1024;

    /** @var list<string> files under public/ and storage/app before the test's first request */
    private array $filesBefore = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('profile_pictures');
        $this->filesBefore = $this->filesOutsideThePictureDisk();
    }

    // ---------------------------------------------------------------------------------------------
    // 7.1 Allowed images are saved and shown
    // ---------------------------------------------------------------------------------------------

    /**
     * 7.1: a JPEG, PNG or WebP of at most 2 MB and 4000 x 4000 px becomes the user's picture and is
     * shown on the profile page and in the navigation, through the picture route.
     *
     * @param  list<int>  $args
     */
    #[DataProvider('allowedImages')]
    #[Group('req-7.1')]
    public function test_7_1_allowed_image_saved_and_shown(string $builder, array $args, string $clientName, string $clientMime, int $width, int $height): void
    {
        $user = User::factory()->create(['name' => 'Ada Lovelace']);
        $bytes = [ImageFixtures::class, $builder](...$args);

        // Controls: within both limits, and a real image of an allowed format.
        $size = ImageInspector::headerSize($bytes)['size'];
        $this->assertIsArray($size);
        $this->assertLessThanOrEqual(4000, max($size[0], $size[1]));
        $this->assertLessThanOrEqual(2_097_152, strlen($bytes));
        $this->assertContains(ImageInspector::format($bytes), ['jpeg', 'png', 'webp']);
        if ($builder === 'pngAtLimitControl') {
            $this->assertSame(2_097_152, strlen($bytes), 'Boundary: exactly 2 MB.');
        }
        if ($builder === 'pngMaxDimensionControl') {
            $this->assertSame([4000, 4000], [$size[0], $size[1]], 'Boundary: exactly 4000 x 4000.');
        }

        $this->uploadPicture($user, ImageFixtures::upload($bytes, $clientName, $clientMime))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Profile picture updated.');

        $files = $this->storedFiles();
        $this->assertCount(1, $files, 'Exactly one stored file.');
        $this->assertSame($files[0], $this->rawPicturePath($user), 'The user points at it.');

        $stored = $this->storedBytes($files[0]);
        $decoded = ImageInspector::decode($stored);
        $this->assertNotFalse($decoded['image']);
        $this->assertSame([$width, $height], [imagesx($decoded['image']), imagesy($decoded['image'])]);

        // Shown on the profile page and in the navigation.
        $page = $this->document($this->actingAs($user->fresh())->get(route('profile.show'))->assertOk());
        $src = route('profile-pictures.show', $user);

        foreach (['main', 'header'] as $region) {
            $image = $page->querySelector($region.' img[data-avatar="picture"]');
            $this->assertNotNull($image, "The picture is shown in {$region}.");
            $this->assertSame($src, $image->getAttribute('src'), $region);
        }

        // ... and that address serves exactly the stored picture.
        $avatar = $this->get($src)->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->assertSame($stored, $avatar->getContent());
    }

    /** @return array<string, array{0: string, 1: list<int>, 2: string, 3: string, 4: int, 5: int}> */
    public static function allowedImages(): array
    {
        return [
            'JPEG 300 x 600' => ['jpeg', [300, 600], 'tall.jpg', 'image/jpeg', 256, 512],
            'PNG 600 x 300' => ['png', [600, 300], 'wide.png', 'image/png', 512, 256],
            'WebP 16 x 16' => ['webp', [16, 16], 'small.webp', 'image/webp', 16, 16],
            'C2 control: palette PNG 4000 x 4000' => ['pngMaxDimensionControl', [], 'max.png', 'image/png', 512, 512],
            'C1 control: PNG of exactly 2,097,152 bytes' => ['pngAtLimitControl', [], 'limit.png', 'image/png', 16, 16],
        ];
    }

    // ---------------------------------------------------------------------------------------------
    // 7.2 The content decides, not the name or the client type
    // ---------------------------------------------------------------------------------------------

    /**
     * 7.2: the same client name and client type give opposite outcomes for different bytes. A real
     * PNG is accepted (and stored as WebP) under a misleading name or type; a PHP script and a real
     * GIF under exactly the same name and type are refused.
     */
    #[DataProvider('clientNamesAndTypes')]
    #[Group('req-7.2')]
    public function test_7_2_type_decided_by_content_not_name_or_client_type(string $clientName, string $clientMime): void
    {
        $user = User::factory()->create();

        foreach (['phpScript' => 'A1/A3 PHP script', 'gif' => 'A6 real GIF'] as $builder => $label) {
            $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::make($builder), $clientName, $clientMime))
                ->assertRedirect(route('profile.show'))
                ->assertSessionHasErrors(['picture' => self::NOT_AN_ALLOWED_IMAGE]);

            $this->assertNothingStored($user);
        }

        $png = ImageFixtures::png();
        $this->uploadPicture($user, ImageFixtures::upload($png, $clientName, $clientMime))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasNoErrors();

        [$name] = $this->storedFiles();
        $this->assertMatchesRegularExpression(self::STORED_NAME, $name);
        $this->assertSame($name, $this->rawPicturePath($user));
        $this->assertSame('webp', ImageInspector::format($this->storedBytes($name)), 'Stored as WebP, whatever the name said.');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function clientNamesAndTypes(): array
    {
        $cases = [];

        foreach (ImageFixtures::misleadingNameCases() as $id => [, $clientName, $clientMime]) {
            $cases[$id] = [$clientName, $clientMime];
        }

        return $cases + [
            'A3 spoofed type: avatar.png sent as image/png' => ['avatar.png', 'image/png'],
            'photo.gif sent as image/gif' => ['photo.gif', 'image/gif'],
            'no extension, application/octet-stream' => ['photo', 'application/octet-stream'],
        ];
    }

    // ---------------------------------------------------------------------------------------------
    // 7.3 Files that do not decode as an allowed image
    // ---------------------------------------------------------------------------------------------

    /**
     * 7.3, TS2.1 A1-A7: a validation error (302 back with the field error, or 422 as JSON; never a
     * 500), nothing on the disk, no path on the user, nothing written elsewhere.
     */
    #[DataProviderExternal(ImageFixtures::class, 'payloadCases')]
    #[Group('req-7.3')]
    public function test_7_3_undecodable_file_rejected_and_nothing_stored(string $builder, string $clientName, string $clientMime): void
    {
        $user = User::factory()->create();
        $bytes = ImageFixtures::make($builder);

        // Control: not something that decodes as a JPEG, PNG or WebP (A6 is a real GIF).
        $decodesAsAllowed = ImageInspector::decode($bytes)['image'] !== false
            && in_array(ImageInspector::format($bytes), ['jpeg', 'png', 'webp'], true);
        $this->assertFalse($decodesAsAllowed, 'Control: not a decodable JPEG, PNG or WebP.');

        $this->uploadPicture($user, ImageFixtures::upload($bytes, $clientName, $clientMime))
            ->assertStatus(302)
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasErrors(['picture' => self::NOT_AN_ALLOWED_IMAGE]);

        $this->uploadPicture($user, ImageFixtures::upload($bytes, $clientName, $clientMime), json: true)
            ->assertStatus(422)
            ->assertJsonPath('errors.picture.0', self::NOT_AN_ALLOWED_IMAGE);

        $this->assertNothingStoredAnywhere($user);
    }

    // ---------------------------------------------------------------------------------------------
    // 7.4 Too many bytes or too many pixels
    // ---------------------------------------------------------------------------------------------

    /**
     * 7.4, TS2.3 C1-C5: one byte over 2 MB, one pixel over 4000 a side, and header bombs (a few
     * hundred bytes whose header claims 16383-65000 px a side) are refused with the matching
     * message and store nothing. The dimensions come from the header: the request's peak memory
     * grows by less than decoding even a 4000 x 4000 image would take (TS2.3: under 64 MB).
     */
    #[DataProviderExternal(ImageFixtures::class, 'oversizeCases')]
    #[Group('req-7.4')]
    public function test_7_4_oversize_file_or_dimensions_rejected_and_nothing_stored(string $builder, string $clientName, string $clientMime): void
    {
        $user = User::factory()->create();
        $bytes = ImageFixtures::make($builder);

        if ($builder === 'pngOneByteOverLimit') {
            $this->assertSame(2_097_153, strlen($bytes), 'Control: one byte over 2 MB.');
            $this->assertNotFalse(ImageInspector::decode($bytes)['image'], 'Control: otherwise a valid PNG.');
            $expected = self::TOO_LARGE;
        } else {
            $size = ImageInspector::headerSize($bytes)['size'];
            $this->assertIsArray($size);
            $this->assertGreaterThan(4000, max($size[0], $size[1]), 'Control: the header claims more than 4000 px.');
            $this->assertLessThan(64 * 1024, strlen($bytes), 'Control: a small file.');
            $expected = self::TOO_MANY_PIXELS;
        }

        // Built before the measurement, so only the request is measured.
        $upload = ImageFixtures::upload($bytes, $clientName, $clientMime);
        $before = memory_get_usage();
        memory_reset_peak_usage();

        $this->uploadPicture($user, $upload)
            ->assertStatus(302)
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasErrors(['picture' => $expected]);

        $this->assertLessThan(
            self::MEMORY_LIMIT_BYTES,
            memory_get_peak_usage() - $before,
            'The request allocated no pixel buffer for the claimed dimensions.',
        );
        $this->assertNothingStoredAnywhere($user);
    }

    // ---------------------------------------------------------------------------------------------
    // 7.5 / NFR-4 A newly encoded copy, without hidden data
    // ---------------------------------------------------------------------------------------------

    /**
     * 7.5: what is stored is a new encoding of the pixels, never the uploaded bytes: a different
     * SHA-256, a WebP that decodes, fitted within 512 px, with no EXIF/XMP chunk and none of the
     * hidden data (B2n: EXIF GPS with the marker; B6: PHP compressed in zTXt, ADR-36).
     *
     * @param  list<int>  $args
     */
    #[DataProvider('reencodedImages')]
    #[Group('req-7.5')]
    public function test_7_5_stored_copy_is_reencoded_without_hidden_data(string $builder, array $args, string $clientName, string $clientMime, int $width, int $height): void
    {
        $user = User::factory()->create();
        $bytes = [ImageFixtures::class, $builder](...$args);
        $this->assertNotFalse(ImageInspector::decode($bytes)['image'], 'Control: a valid image.');
        $this->assertFalse(stripos($bytes, '<?php'), 'Control: no raw PHP code (7.12 would refuse it).');

        $this->uploadPicture($user, ImageFixtures::upload($bytes, $clientName, $clientMime))
            ->assertSessionHasNoErrors();

        $stored = $this->storedBytes((string) $this->rawPicturePath($user));

        $this->assertNotSame(hash('sha256', $bytes), hash('sha256', $stored), 'Not the uploaded bytes.');
        $this->assertSame('webp', ImageInspector::format($stored));
        ImageInspector::assertCleanWebp($stored);
        ImageInspector::assertNoPayload($stored);
        $this->assertStringNotContainsString('Exif', $stored);
        $this->assertStringNotContainsString('zTXt', $stored);

        $decoded = ImageInspector::decode($stored);
        $this->assertNotFalse($decoded['image'], 'The stored file decodes.');
        $this->assertSame([], $decoded['warnings']);
        $this->assertSame([$width, $height], [imagesx($decoded['image']), imagesy($decoded['image'])]);
        $this->assertLessThanOrEqual(512, max($width, $height));
    }

    /** @return array<string, array{0: string, 1: list<int>, 2: string, 3: string, 4: int, 5: int}> */
    public static function reencodedImages(): array
    {
        return [
            'JPEG 300 x 600 fitted to 256 x 512' => ['jpeg', [300, 600], 'tall.jpg', 'image/jpeg', 256, 512],
            'PNG 600 x 300 fitted to 512 x 256' => ['png', [600, 300], 'wide.png', 'image/png', 512, 256],
            'WebP 16 x 16 re-encoded, not enlarged' => ['webp', [16, 16], 'small.webp', 'image/webp', 16, 16],
            'B2n JPEG with EXIF GPS and no PHP' => ['jpegWithExifGps', [], 'holiday.jpg', 'image/jpeg', 16, 16],
            'B6 PNG with PHP compressed in zTXt' => ['pngWithZtxtPayload', [], 'photo.png', 'image/png', 16, 16],
        ];
    }

    /** NFR-4: a JPEG whose EXIF holds a GPS position is accepted; the stored copy has no EXIF. */
    #[Group('req-nfr4')]
    #[Group('req-7.5')]
    public function test_nfr4_stored_picture_has_no_exif(): void
    {
        $user = User::factory()->create();
        $bytes = ImageFixtures::jpegWithExifGps();

        // Controls: an APP1 Exif segment with a GPS position (N 48 51 30, E 2 17 40).
        $tiff = ImageInspector::jpegExifTiff($bytes);
        $this->assertNotNull($tiff);
        $gps = ImageInspector::exifTags($tiff)['gps'];
        $this->assertSame('N', $gps[0x0001]);
        $this->assertSame([[48, 1], [51, 1], [30, 1]], $gps[0x0002]);

        $this->uploadPicture($user, ImageFixtures::upload($bytes, 'holiday.jpg', 'image/jpeg'))
            ->assertSessionHasNoErrors();

        $stored = $this->storedBytes((string) $this->rawPicturePath($user));
        $structure = ImageInspector::webpStructure($stored);

        $this->assertNotContains('EXIF', array_column($structure['chunks'], 'fourcc'));
        $this->assertNotContains('XMP ', array_column($structure['chunks'], 'fourcc'));
        if ($structure['chunks'][0]['fourcc'] === 'VP8X') {
            $this->assertSame(0, ord($structure['chunks'][0]['data'][0]) & 0x0C, 'VP8X declares no EXIF or XMP.');
        }
        $this->assertStringNotContainsString('Exif', $stored);
        $this->assertStringNotContainsString("II*\0", $stored, 'No little-endian TIFF (EXIF) header.');
        $this->assertStringNotContainsString("MM\0*", $stored, 'No big-endian TIFF (EXIF) header.');
        $this->assertStringNotContainsString('x:xmpmeta', $stored, 'No XMP.');
        $this->assertStringNotContainsString(ImageFixtures::MARKER, $stored, 'Nothing from the EXIF survives.');
    }

    // ---------------------------------------------------------------------------------------------
    // 7.6 A random server-generated name
    // ---------------------------------------------------------------------------------------------

    /**
     * 7.6: 40 random letters and digits plus ".webp", the extension of the format actually encoded;
     * never the client name or extension; the same bytes twice give two different names.
     */
    #[Group('req-7.6')]
    public function test_7_6_stored_name_is_random_with_encoded_format_extension(): void
    {
        $user = User::factory()->create();
        $bytes = ImageFixtures::png();
        $clientBase = 'MyHolidayPhotoFromTheBeach2026';

        $names = [];

        foreach ([1, 2] as $attempt) {
            $this->uploadPicture($user, ImageFixtures::upload($bytes, $clientBase.'.png', 'image/png'))
                ->assertSessionHasNoErrors();

            $name = $this->rawPicturePath($user);
            $this->assertIsString($name);
            $this->assertSame([$name], $this->storedFiles(), "Upload {$attempt}: the only file on the disk.");

            $this->assertMatchesRegularExpression('/\A[A-Za-z0-9]{40}\.webp\z/', $name);
            $this->assertStringNotContainsStringIgnoringCase($clientBase, $name, 'Never the client name.');
            $this->assertStringNotContainsStringIgnoringCase('.png', $name, 'Never the client extension.');

            // The extension is the format the server encoded.
            $type = ImageInspector::headerSize($this->storedBytes($name))['size'][2] ?? null;
            $this->assertSame(IMAGETYPE_WEBP, $type);
            $this->assertSame(image_type_to_extension(IMAGETYPE_WEBP, false), pathinfo($name, PATHINFO_EXTENSION));

            $names[] = $name;
        }

        $this->assertNotSame($names[0], $names[1], 'The same bytes twice get two different names.');
    }

    // ---------------------------------------------------------------------------------------------
    // 7.11 PHP-executable file names
    // ---------------------------------------------------------------------------------------------

    /**
     * 7.11: a real PNG whose client name ends in a PHP-executable extension, in any letter case and
     * with the usual disguises, is refused with the PHP-extension message and nothing is stored
     * anywhere (not on the disk, not under public/). Control: the same bytes under a harmless name
     * are accepted, so the name alone caused the refusal.
     */
    #[DataProvider('phpFileNames')]
    #[Group('req-7.11')]
    public function test_7_11_php_extension_names_rejected_even_for_real_images(string $clientName, string $clientMime): void
    {
        $user = User::factory()->create();
        $bytes = ImageFixtures::png();

        $this->uploadPicture($user, ImageFixtures::upload($bytes, $clientName, $clientMime))
            ->assertStatus(302)
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasErrors(['picture' => self::PHP_EXTENSION]);

        $this->assertNothingStoredAnywhere($user);

        $this->uploadPicture($user, ImageFixtures::upload($bytes, 'photo.png', 'image/png'))
            ->assertSessionHasNoErrors();
        $this->assertCount(1, $this->storedFiles(), 'Control: the same bytes under a harmless name are accepted.');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function phpFileNames(): array
    {
        $names = [
            'photo.php', 'photo.PHP', 'photo.Php', 'photo.php3', 'photo.php4', 'photo.php5', 'photo.php6',
            'photo.php7', 'photo.PHP8', 'x.phtml', 'x.PHTML', 'x.phar', 'x.Phar',
            'trailing dot: photo.php.' => 'photo.php.',
            'trailing space: photo.php ' => 'photo.php ',
            'trailing dots and spaces: photo.php. .' => 'photo.php. .',
        ];

        $cases = [];

        foreach ($names as $key => $name) {
            $cases[is_string($key) ? $key : $name] = [$name, 'image/png'];
        }

        foreach (ImageFixtures::phpExtensionNameCases() as $id => [, $clientName, $clientMime]) {
            $cases[$id] = [$clientName, $clientMime];
        }

        return $cases;
    }

    // ---------------------------------------------------------------------------------------------
    // 7.12 PHP code in the bytes
    // ---------------------------------------------------------------------------------------------

    /**
     * 7.12, ADR-36: a valid image with an allowed name whose raw bytes contain "<?php" (any letter
     * case) or a "__HALT_COMPILER" phar stub is refused with the PHP-code message before decoding,
     * nothing is stored. Control: the same base image without the code, under the same name, is
     * accepted, so the code alone caused the refusal.
     */
    #[DataProvider('phpCodeCarriers')]
    #[Group('req-7.12')]
    public function test_7_12_php_code_in_bytes_rejected_even_for_valid_jpg(string $builder, string $clientName, string $clientMime, ?string $payload = null): void
    {
        $user = User::factory()->create();
        $bytes = $payload === null ? ImageFixtures::make($builder) : [ImageFixtures::class, $builder]($payload);

        // Controls: a valid image of an allowed format, carrying PHP code.
        $decoded = ImageInspector::decode($bytes);
        $this->assertNotFalse($decoded['image'], 'Control: a valid image.');
        $this->assertSame([], $decoded['warnings'], 'Control: decodes without warnings.');
        $this->assertContains(ImageInspector::format($bytes), ['jpeg', 'png']);
        $this->assertTrue(
            stripos($bytes, '<?php') !== false || stripos($bytes, '__halt_compiler') !== false,
            'Control: the bytes carry PHP code.',
        );

        $this->uploadPicture($user, ImageFixtures::upload($bytes, $clientName, $clientMime))
            ->assertStatus(302)
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasErrors(['picture' => self::PHP_CODE]);

        $this->assertNothingStoredAnywhere($user);

        $clean = ImageInspector::format($bytes) === 'jpeg' ? ImageFixtures::jpeg() : ImageFixtures::png();
        $this->uploadPicture($user, ImageFixtures::upload($clean, $clientName, $clientMime))
            ->assertSessionHasNoErrors();
        $this->assertCount(1, $this->storedFiles(), 'Control: the image without the code is accepted.');
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3?: string}> */
    public static function phpCodeCarriers(): array
    {
        return ImageFixtures::carrierCases() + [
            // Only an upper/mixed-case open tag: no lowercase "<?php" anywhere.
            'mixed case <?PhP in a JPEG COM segment' => ['jpegWithCommentPayload', 'photo.jpg', 'image/jpeg', '<?PhP /*'.ImageFixtures::MARKER.'*/ ?>'],
            'upper case <?PHP in a PNG tEXt chunk' => ['pngWithTextPayload', 'photo.png', 'image/png', '<?PHP echo 1; ?>'],
            // Only a phar stub: no open tag at all.
            '__HALT_COMPILER stub in a JPEG COM segment' => ['jpegWithCommentPayload', 'photo.jpg', 'image/jpeg', '__HALT_COMPILER();'],
            '__halt_compiler stub after the PNG IEND' => ['pngWithTrailingPayload', 'photo.png', 'image/png', '__halt_compiler();'],
        ];
    }

    /** The variants above each hold exactly the one marker they are named after. */
    #[Group('req-7.12')]
    public function test_7_12_each_code_variant_carries_only_its_own_marker(): void
    {
        foreach (self::phpCodeCarriers() as $id => $case) {
            if (! isset($case[3])) {
                continue;
            }

            $bytes = [ImageFixtures::class, $case[0]]($case[3]);

            if (str_contains($id, 'stub')) {
                $this->assertFalse(stripos($bytes, '<?php'), "{$id}: no open tag.");
                $this->assertNotFalse(stripos($bytes, '__halt_compiler'), $id);
            } else {
                $this->assertStringNotContainsString('<?php', $bytes, "{$id}: no lowercase open tag.");
                $this->assertNotFalse(stripos($bytes, '<?php'), $id);
            }
        }
    }

    // ---------------------------------------------------------------------------------------------
    // 8.2 and 8.3: the mandated standalone tests
    // ---------------------------------------------------------------------------------------------

    /** 8.2: a PHP script renamed to shell.jpg (A1) is rejected and no file is stored. */
    #[Group('req-8.2')]
    public function test_8_2_php_script_renamed_to_jpg_rejected_and_nothing_stored(): void
    {
        $user = User::factory()->create();
        $bytes = ImageFixtures::phpScript();

        $this->assertStringStartsWith('<?php', $bytes, 'Control: a PHP script.');
        $this->assertFalse(ImageInspector::decode($bytes)['image'], 'Control: not an image.');

        $this->uploadPicture($user, ImageFixtures::upload($bytes, 'shell.jpg', 'image/jpeg'))
            ->assertStatus(302)
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasErrors(['picture' => self::NOT_AN_ALLOWED_IMAGE]);

        $this->assertSame([], Storage::disk('profile_pictures')->allFiles(), 'No file on the picture disk.');
        $this->assertNull($this->rawPicturePath($user), 'No picture path on the user.');
        $this->assertSame($this->filesBefore, $this->filesOutsideThePictureDisk(), 'Nothing under public/ or storage/app.');
    }

    /** 8.3 (a), 7.12: a real JPEG named photo.jpg with PHP in a COM segment (B1) is rejected. */
    #[Group('req-8.3')]
    public function test_8_3_real_image_with_embedded_php_is_rejected(): void
    {
        $user = User::factory()->create();
        $bytes = ImageFixtures::jpegWithCommentPayload();

        $this->assertSame('jpeg', ImageInspector::format($bytes));
        $this->assertNotFalse(ImageInspector::decode($bytes)['image'], 'Control: a valid JPEG.');
        $this->assertStringContainsString(ImageFixtures::PAYLOAD, $bytes, 'Control: it carries PHP code.');

        $this->uploadPicture($user, ImageFixtures::upload($bytes, 'photo.jpg', 'image/jpeg'))
            ->assertStatus(302)
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasErrors(['picture' => self::PHP_CODE]);

        $this->assertSame([], Storage::disk('profile_pictures')->allFiles(), 'No file on the picture disk.');
        $this->assertNull($this->rawPicturePath($user), 'No picture path on the user.');
        $this->assertSame($this->filesBefore, $this->filesOutsideThePictureDisk(), 'Nothing under public/ or storage/app.');
    }

    /**
     * 8.3 (b), ADR-36: PHP compressed inside a PNG zTXt chunk (B6) is invisible to the byte scan, so
     * the upload is accepted; what is stored is a re-encoded WebP under a server-generated name that
     * keeps none of the hidden data.
     */
    #[Group('req-8.3')]
    public function test_8_3_payload_hidden_from_the_scan_is_neutralised(): void
    {
        $user = User::factory()->create();
        $bytes = ImageFixtures::pngWithZtxtPayload();
        $compressed = substr((string) ImageInspector::pngChunkData($bytes, 'zTXt'), strlen("Comment\0\0"));

        // Controls: a valid PNG hiding the payload; the raw bytes show neither PHP code nor the marker.
        $this->assertNotFalse(ImageInspector::decode($bytes)['image'], 'Control: a valid PNG.');
        $this->assertSame(ImageFixtures::PAYLOAD, ImageFixtures::inflateZtxt($bytes), 'Control: zTXt holds the payload.');
        $this->assertFalse(stripos($bytes, '<?php'), 'Control: no raw "<?php".');
        $this->assertFalse(stripos($bytes, '__halt_compiler'), 'Control: no raw phar stub.');
        $this->assertStringNotContainsString(ImageFixtures::MARKER, $bytes, 'Control: no raw marker.');

        $this->uploadPicture($user, ImageFixtures::upload($bytes, 'photo.png', 'image/png'))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasNoErrors();

        $files = Storage::disk('profile_pictures')->allFiles();
        $this->assertCount(1, $files);
        [$name] = $files;
        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9]{40}\.webp\z/', $name, 'A server-generated name.');
        $this->assertStringNotContainsString('photo', $name);
        $this->assertSame($name, $this->rawPicturePath($user));

        $stored = $this->storedBytes($name);
        $this->assertSame('webp', ImageInspector::format($stored), 'Re-encoded as WebP.');
        $this->assertNotSame(hash('sha256', $bytes), hash('sha256', $stored));
        $this->assertNotFalse(ImageInspector::decode($stored)['image'], 'The stored file decodes.');
        ImageInspector::assertCleanWebp($stored);
        $this->assertStringNotContainsString(ImageFixtures::MARKER, $stored, 'The marker is gone.');
        $this->assertFalse(stripos($stored, '<?php'), 'No PHP open tag.');
        $this->assertStringNotContainsString('zTXt', $stored, 'No zTXt chunk.');
        $this->assertStringNotContainsString($compressed, $stored, 'Not even the compressed payload.');
    }

    // ---------------------------------------------------------------------------------------------

    /** 7.3, 7.4, 7.11, 7.12: nothing on the picture disk, no path, and nothing new elsewhere (TS2.4). */
    private function assertNothingStoredAnywhere(User $user): void
    {
        $this->assertNothingStored($user);
        $this->assertSame($this->filesBefore, $this->filesOutsideThePictureDisk(), 'Nothing under public/ or storage/app.');
    }

    /**
     * TS2.4 extra: every file under public/ and storage/app, with its size, so a file written by an
     * upload outside the (fake) picture disk shows up as a difference.
     *
     * @return list<string>
     */
    private function filesOutsideThePictureDisk(): array
    {
        $files = [];

        foreach ([public_path(), storage_path('app')] as $root) {
            if (! is_dir($root)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                $files[] = $file->getPathname().' '.$file->getSize();
            }
        }

        sort($files);

        return $files;
    }
}
