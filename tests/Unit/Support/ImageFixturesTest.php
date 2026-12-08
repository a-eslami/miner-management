<?php

namespace Tests\Unit\Support;

use Illuminate\Http\Testing\File as FakeFile;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\ImageFixtures;
use Tests\Support\ImageInspector;

/**
 * Self-checks for the TS2 upload fixtures: each fixture is what its ID says it is, before any
 * application test relies on it (design.md TS2 "Control" lines).
 */
#[Group('support')]
final class ImageFixturesTest extends TestCase
{
    protected function tearDown(): void
    {
        ImageFixtures::cleanup();
        parent::tearDown();
    }

    #[DataProviderExternal(ImageFixtures::class, 'payloadCases')]
    public function test_ts2_1_payload_files_are_not_jpeg_png_or_webp_images(string $builder, string $clientName, string $clientMime): void
    {
        $bytes = ImageFixtures::make($builder);

        if ($builder === 'gif') {
            // A6 is a real GIF: it decodes, but GIF is not an allowed format.
            $this->assertSame('gif', ImageInspector::format($bytes));
            $this->assertNotFalse(ImageInspector::decode($bytes)['image']);

            return;
        }

        if ($builder === 'truncatedJpeg') {
            $this->assertSame('jpeg', ImageInspector::format($bytes), 'A7 keeps the JPEG magic bytes but not the rest.');
        } else {
            $this->assertNotContains(ImageInspector::format($bytes), ['jpeg', 'png', 'webp']);
        }

        $this->assertFalse(ImageInspector::decode($bytes)['image'], "{$builder} must not decode as an image.");
    }

    public function test_ts2_1_payload_files_hold_the_php_payload_where_ts2_says(): void
    {
        $this->assertSame(ImageFixtures::PAYLOAD, ImageFixtures::phpScript());
        $this->assertStringStartsWith('<?php', ImageFixtures::PAYLOAD);
        $this->assertStringContainsString(ImageFixtures::MARKER, ImageFixtures::PAYLOAD);
        $this->assertSame('GIF89a'.ImageFixtures::PAYLOAD, ImageFixtures::gifMagicWithPhp());
        $this->assertStringContainsString('<script>', ImageFixtures::svgWithScript());
        $this->assertStringContainsString('onload=', ImageFixtures::svgWithScript());
        $this->assertSame('', ImageFixtures::emptyFile());
        $this->assertSame(substr(ImageFixtures::jpeg(), 0, intdiv(strlen(ImageFixtures::jpeg()), 2)), ImageFixtures::truncatedJpeg());
    }

    #[DataProviderExternal(ImageFixtures::class, 'carrierCases')]
    public function test_ts2_2_carriers_are_real_images_that_contain_the_payload(string $builder, string $clientName, string $clientMime): void
    {
        $bytes = ImageFixtures::make($builder);
        $decoded = ImageInspector::decode($bytes);

        $this->assertNotFalse($decoded['image'], "{$builder} must decode.");
        $this->assertSame([], $decoded['warnings'], "{$builder} must decode without GD warnings.");
        $this->assertSame([16, 16], [imagesx($decoded['image']), imagesy($decoded['image'])]);
        $this->assertSame(explode('/', $clientMime)[1], ImageInspector::format($bytes));
        $this->assertStringContainsString('<?php', $bytes);
        $this->assertStringContainsString(ImageFixtures::MARKER, $bytes);
    }

    public function test_ts2_2_b1_payload_is_a_com_segment_right_after_soi(): void
    {
        $segments = ImageInspector::jpegStructure(ImageFixtures::jpegWithCommentPayload())['segments'];

        $this->assertSame(0xFE, $segments[1]['marker']);
        $this->assertSame(2, $segments[1]['offset']);
        $this->assertSame(ImageFixtures::PAYLOAD, $segments[1]['data']);
    }

    public function test_ts2_2_b2_exif_carries_the_payload_and_gps_coordinates(): void
    {
        $jpeg = ImageFixtures::jpegWithExifGpsPayload();
        $segments = ImageInspector::jpegStructure($jpeg)['segments'];

        $this->assertSame(0xE1, $segments[1]['marker'], 'APP1 comes right after SOI.');

        $tags = ImageInspector::exifTags((string) ImageInspector::jpegExifTiff($jpeg));

        $this->assertSame(ImageFixtures::PAYLOAD, $tags['ifd0'][0x010E], 'ImageDescription holds the payload.');
        $this->assertSame('N', $tags['gps'][0x0001]);
        $this->assertSame([[48, 1], [51, 1], [30, 1]], $tags['gps'][0x0002]);
        $this->assertSame('E', $tags['gps'][0x0003]);
        $this->assertSame([[2, 1], [17, 1], [40, 1]], $tags['gps'][0x0004]);
    }

    public function test_ts2_2_b3_text_chunk_has_the_payload_and_valid_crcs(): void
    {
        $png = ImageFixtures::pngWithTextPayload();

        $this->assertSame("Comment\0".ImageFixtures::PAYLOAD, ImageInspector::pngChunkData($png, 'tEXt'));

        foreach (ImageInspector::pngStructure($png)['chunks'] as $chunk) {
            $this->assertTrue($chunk['crcValid'], "{$chunk['type']} CRC");
        }

        $chunks = array_column(ImageInspector::pngStructure($png)['chunks'], 'type');
        $this->assertSame(['tEXt', 'IEND'], array_slice($chunks, -2), 'tEXt is inserted before IEND.');
    }

    public function test_ts2_2_b3b_exif_chunk_carries_the_b2_tiff_before_idat(): void
    {
        $png = ImageFixtures::pngWithExifPayload();
        $types = array_column(ImageInspector::pngStructure($png)['chunks'], 'type');

        $this->assertSame(['IHDR', 'eXIf'], array_slice($types, 0, 2));
        $this->assertSame(ImageFixtures::exifTiff(), ImageInspector::pngChunkData($png, 'eXIf'));
        $this->assertSame('N', ImageInspector::exifTags(ImageFixtures::exifTiff())['gps'][0x0001]);
    }

    public function test_ts2_2_b4_payload_follows_eoi_and_iend(): void
    {
        $this->assertSame("\n".ImageFixtures::PAYLOAD, ImageInspector::jpegStructure(ImageFixtures::jpegWithTrailingPayload())['trailing']);
        $this->assertSame(ImageFixtures::PAYLOAD, ImageInspector::pngStructure(ImageFixtures::pngWithTrailingPayload())['trailing']);
    }

    public function test_ts2_2_b2n_has_exif_gps_and_the_marker_but_no_php_code(): void
    {
        $jpeg = ImageFixtures::jpegWithExifGps();
        $decoded = ImageInspector::decode($jpeg);

        $this->assertNotFalse($decoded['image']);
        $this->assertSame([], $decoded['warnings']);

        $tags = ImageInspector::exifTags((string) ImageInspector::jpegExifTiff($jpeg));
        $this->assertSame(ImageFixtures::MARKER, $tags['ifd0'][0x010E]);
        $this->assertSame([[48, 1], [51, 1], [30, 1]], $tags['gps'][0x0002]);
        $this->assertFalse(stripos($jpeg, '<?php'), 'No PHP open tag: the 7.12 scan lets it through.');
        $this->assertFalse(stripos($jpeg, '__halt_compiler'));
    }

    /** B6 (8.3 b, ADR-36): the payload exists only compressed, so a byte scan cannot see it. */
    public function test_ts2_2_b6_ztxt_chunk_hides_the_payload_from_a_byte_scan(): void
    {
        $png = ImageFixtures::pngWithZtxtPayload();
        $decoded = ImageInspector::decode($png);

        $this->assertNotFalse($decoded['image'], 'B6 must decode.');
        $this->assertSame([], $decoded['warnings'], 'B6 must decode without GD warnings.');
        $this->assertSame([16, 16], [imagesx($decoded['image']), imagesy($decoded['image'])]);
        $this->assertSame('png', ImageInspector::format($png));

        $structure = ImageInspector::pngStructure($png);
        foreach ($structure['chunks'] as $chunk) {
            $this->assertTrue($chunk['crcValid'], "{$chunk['type']} CRC");
        }
        $this->assertSame(['zTXt', 'IEND'], array_slice(array_column($structure['chunks'], 'type'), -2), 'zTXt is inserted before IEND.');
        $this->assertSame('', $structure['trailing']);
        $this->assertStringStartsWith("Comment\0\0", (string) ImageInspector::pngChunkData($png, 'zTXt'), 'Keyword, NUL, method 0.');

        // Raw bytes: nothing the 7.12 scan or a marker search would find.
        $this->assertStringNotContainsString(ImageFixtures::MARKER, $png);
        $this->assertFalse(stripos($png, '<?php'));
        $this->assertFalse(stripos($png, '__halt_compiler'));

        // Inflated: the full payload, marker included.
        $inflated = ImageFixtures::inflateZtxt($png);
        $this->assertSame(ImageFixtures::PAYLOAD, $inflated);
        $this->assertStringContainsString(ImageFixtures::MARKER, (string) $inflated);
    }

    #[DataProviderExternal(ImageFixtures::class, 'misleadingNameCases')]
    #[DataProviderExternal(ImageFixtures::class, 'phpExtensionNameCases')]
    public function test_ts2_2_b5_and_a8_are_real_pngs_under_misleading_names(string $builder, string $clientName, string $clientMime): void
    {
        $upload = ImageFixtures::uploadCase($builder, $clientName, $clientMime);

        $this->assertSame('png', ImageInspector::format((string) file_get_contents($upload->getPathname())));
        $this->assertSame('image/png', $upload->getMimeType(), 'Symfony sniffs the content.');
        $this->assertSame($clientMime, $upload->getClientMimeType());
        $this->assertStringNotContainsString('x.php', $upload->getPathname(), 'The client name never reaches the temp path.');
    }

    public function test_ts2_3_c1_sizes_are_exact_and_both_files_are_valid_images(): void
    {
        $over = ImageFixtures::pngOneByteOverLimit();
        $control = ImageFixtures::pngAtLimitControl();

        $this->assertSame(2_097_153, strlen($over));
        $this->assertSame(2_097_152, strlen($control));

        foreach (['C1' => $over, 'C1 control' => $control] as $id => $bytes) {
            $decoded = ImageInspector::decode($bytes);
            $this->assertNotFalse($decoded['image'], "{$id} must decode: only its size is wrong.");
            $this->assertSame([], $decoded['warnings'], "{$id} must decode without GD warnings.");
            $this->assertContains('prVt', array_column(ImageInspector::pngStructure($bytes)['chunks'], 'type'));
        }
    }

    public function test_ts2_3_c2_real_dimensions_and_small_files(): void
    {
        $cases = [
            'C2 4001 x 1' => [ImageFixtures::pngTooWide(), 4001, 1],
            'C2 1 x 4001' => [ImageFixtures::pngTooTall(), 1, 4001],
            'C2 control 4000 x 4000' => [ImageFixtures::pngMaxDimensionControl(), 4000, 4000],
        ];

        foreach ($cases as $id => [$bytes, $width, $height]) {
            $size = ImageInspector::headerSize($bytes)['size'];

            $this->assertSame([$width, $height, IMAGETYPE_PNG], [$size[0], $size[1], $size[2]], $id);
            $this->assertLessThan(64 * 1024, strlen($bytes), "{$id} stays far below the size limit.");
            $this->assertSame("\x03", ImageInspector::pngStructure($bytes)['chunks'][0]['data'][9], "{$id} is a palette PNG (colour type 3).");
        }
    }

    public function test_ts2_3_c3_to_c5_headers_claim_dimensions_the_pixels_do_not_have(): void
    {
        $cases = [
            'C3 PNG' => [ImageFixtures::pngHeaderBomb(), 50000, 50000, IMAGETYPE_PNG],
            'C4 JPEG' => [ImageFixtures::jpegHeaderBomb(), 65000, 65000, IMAGETYPE_JPEG],
            'C5 WebP' => [ImageFixtures::webpHeaderBomb(), 16383, 16383, IMAGETYPE_WEBP],
        ];

        foreach ($cases as $id => [$bytes, $width, $height, $type]) {
            $size = ImageInspector::headerSize($bytes)['size'];

            $this->assertSame([$width, $height, $type], [$size[0], $size[1], $size[2]], $id.' header');
            $this->assertLessThan(4096, strlen($bytes), "{$id} is a tiny file.");
        }

        $ihdr = ImageInspector::pngStructure(ImageFixtures::pngHeaderBomb())['chunks'][0];
        $this->assertSame('IHDR', $ihdr['type']);
        $this->assertTrue($ihdr['crcValid'], 'C3 recomputes the IHDR CRC.');
    }

    public function test_ts2_fixtures_are_deterministic(): void
    {
        foreach (['jpeg', 'png', 'webp', 'gif', 'jpegWithExifGpsPayload', 'pngWithTextPayload', 'pngWithZtxtPayload', 'jpegHeaderBomb', 'webpHeaderBomb'] as $builder) {
            $this->assertSame(hash('sha256', ImageFixtures::make($builder)), hash('sha256', ImageFixtures::make($builder)), $builder);
        }
    }

    public function test_ts2_unknown_builder_names_are_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ImageFixtures::make('upload');
    }

    /** ADR-31: a real UploadedFile whose MIME type Symfony sniffs from the bytes, not from the name. */
    public function test_ts2_upload_returns_a_real_uploaded_file_sniffed_by_content(): void
    {
        $upload = ImageFixtures::upload(ImageFixtures::PAYLOAD, 'shell.jpg', 'image/jpeg');

        $this->assertInstanceOf(UploadedFile::class, $upload);
        $this->assertNotInstanceOf(FakeFile::class, $upload);
        $this->assertTrue($upload->isValid(), 'Test mode: valid without is_uploaded_file().');
        $this->assertSame('shell.jpg', $upload->getClientOriginalName());
        $this->assertSame('image/jpeg', $upload->getClientMimeType());
        $this->assertSame('text/x-php', $upload->getMimeType());
        $this->assertSame(ImageFixtures::PAYLOAD, file_get_contents($upload->getPathname()));
        $this->assertSame('image/webp', ImageFixtures::upload(ImageFixtures::webp(), 'a.png', 'image/png')->getMimeType());
    }

    public function test_ts2_cleanup_deletes_the_temporary_files(): void
    {
        $path = ImageFixtures::upload('x', 'a.jpg', 'image/jpeg')->getPathname();
        $this->assertFileExists($path);

        ImageFixtures::cleanup();

        $this->assertFileDoesNotExist($path);
    }

    /** @return array<string, array{0: string}> */
    public static function builderNames(): array
    {
        $cases = ImageFixtures::payloadCases() + ImageFixtures::carrierCases() + ImageFixtures::acceptedCarrierCases()
            + ImageFixtures::misleadingNameCases() + ImageFixtures::phpExtensionNameCases() + ImageFixtures::oversizeCases();

        return array_map(static fn (array $case): array => [$case[0]], $cases);
    }

    #[DataProvider('builderNames')]
    public function test_ts2_every_catalogued_builder_exists(string $builder): void
    {
        $this->assertIsString(ImageFixtures::make($builder));
    }
}
