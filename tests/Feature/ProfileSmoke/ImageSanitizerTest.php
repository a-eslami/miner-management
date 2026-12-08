<?php

namespace Tests\Feature\ProfileSmoke;

use App\Exceptions\ImageRejected;
use App\Support\ImageSanitizer;
use GdImage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ImageFixtures;
use Tests\Support\ImageInspector;
use Tests\TestCase;

/**
 * Task 10: ImageSanitizer on its own (7.2-7.5, 7.12; design "ImageSanitizer sketch", ADR-6 to
 * ADR-8, ADR-36). Over HTTP, Laravel's mimes and dimensions rules refuse most of these files
 * first; these tests show that the sanitizer's own gates hold without them.
 */
final class ImageSanitizerTest extends TestCase
{
    private ImageSanitizer $sanitizer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sanitizer = $this->app->make(ImageSanitizer::class);
    }

    // ---------------------------------------------------------------------------------------------
    // Layer 0: PHP code in the raw bytes (7.12)
    // ---------------------------------------------------------------------------------------------

    #[DataProvider('phpCode')]
    #[Group('req-7.12')]
    public function test_7_12_php_code_in_the_raw_bytes_is_rejected(string $bytes): void
    {
        $this->assertRejected('php_code', fn () => $this->sanitizer->assertNoPhpCode($bytes));
    }

    /** @return array<string, array{0: string}> */
    public static function phpCode(): array
    {
        return [
            'payload alone' => [ImageFixtures::PAYLOAD],
            'upper case' => ['<?PHP echo 1;'],
            'mixed case in a JPEG comment' => [ImageFixtures::jpegWithCommentPayload('<?pHp x')],
            'after the PNG IEND' => [ImageFixtures::pngWithTrailingPayload()],
            'phar stub' => ['__HALT_COMPILER(); ?>'],
            'phar stub, lower case' => ["\x89PNG...__halt_compiler();"],
        ];
    }

    #[Group('req-7.12')]
    public function test_7_12_images_without_php_code_pass_the_scan(): void
    {
        foreach ([ImageFixtures::png(), ImageFixtures::jpeg(), ImageFixtures::webp(), '<?= "short echo tags are not scanned (ADR-36)" ?>', '<?xml version="1.0"?>'] as $bytes) {
            $this->sanitizer->assertNoPhpCode($bytes);
        }

        $this->addToAssertionCount(1);
    }

    // ---------------------------------------------------------------------------------------------
    // Layer 1: content gate (7.2-7.4)
    // ---------------------------------------------------------------------------------------------

    /** 7.2, 7.3: only a JPEG, PNG or WebP header gets past the header check. */
    #[DataProvider('notAllowedTypes')]
    #[Group('req-7.2')]
    #[Group('req-7.3')]
    public function test_7_3_files_that_are_not_jpeg_png_or_webp_are_rejected_by_type(string $bytes): void
    {
        $this->assertRejected('type', fn () => $this->sanitizer->toWebp($this->file($bytes)));
    }

    /** @return array<string, array{0: string}> */
    public static function notAllowedTypes(): array
    {
        return [
            'PHP script' => [ImageFixtures::phpScript()],
            'GIF magic plus PHP' => [ImageFixtures::gifMagicWithPhp()],
            'real GIF' => [ImageFixtures::gif()],
            'SVG' => [ImageFixtures::svgWithScript()],
            'HTML' => [ImageFixtures::htmlWithScript()],
            'empty file' => [ImageFixtures::emptyFile()],
        ];
    }

    #[Group('req-7.3')]
    public function test_7_3_a_damaged_jpeg_is_rejected_as_undecodable_without_a_warning(): void
    {
        $this->assertRejected('undecodable', fn () => $this->sanitizer->toWebp($this->file(ImageFixtures::truncatedJpeg())));
    }

    #[Group('req-7.3')]
    public function test_7_3_a_missing_file_is_rejected_without_a_warning(): void
    {
        $this->assertRejected('type', fn () => $this->sanitizer->toWebp(sys_get_temp_dir().'/minertest-does-not-exist.png'));
    }

    /**
     * 7.4, ADR-8: a header claiming more than 4000 px a side is refused before decoding: the memory
     * used stays far below what even a 4000 x 4000 decode (64 MB) would need.
     */
    #[DataProvider('headerBombs')]
    #[Group('req-7.4')]
    public function test_7_4_header_bombs_are_rejected_before_decoding(string $builder): void
    {
        $path = $this->file(ImageFixtures::make($builder));
        $before = memory_get_usage();
        memory_reset_peak_usage();

        $this->assertRejected('dimensions', fn () => $this->sanitizer->toWebp($path));

        $this->assertLessThan(4 * 1024 * 1024, memory_get_peak_usage() - $before, 'No pixel buffer was allocated.');
    }

    /** @return array<string, array{0: string}> */
    public static function headerBombs(): array
    {
        return [
            'C2 palette PNG 4001 x 1' => ['pngTooWide'],
            'C2 palette PNG 1 x 4001' => ['pngTooTall'],
            'C3 PNG claiming 50000 x 50000' => ['pngHeaderBomb'],
            'C4 JPEG claiming 65000 x 65000' => ['jpegHeaderBomb'],
            'C5 WebP claiming 16383 x 16383' => ['webpHeaderBomb'],
        ];
    }

    // ---------------------------------------------------------------------------------------------
    // Layer 2: a new WebP from the pixels only (7.5)
    // ---------------------------------------------------------------------------------------------

    /** 7.5: anything outside the pixel data (here the marker after IEND or in EXIF) is left behind. */
    #[Group('req-7.5')]
    public function test_7_5_the_output_is_a_new_webp_without_anything_but_pixels(): void
    {
        foreach ([
            ImageFixtures::png().ImageFixtures::MARKER,
            ImageFixtures::jpegWithExifGpsPayload(ImageFixtures::MARKER),
            ImageFixtures::pngWithExifPayload(ImageFixtures::MARKER),
        ] as $bytes) {
            $webp = $this->sanitizer->toWebp($this->file($bytes));

            $this->assertSame('webp', ImageInspector::format($webp));
            ImageInspector::assertCleanWebp($webp);
            ImageInspector::assertNoPayload($webp);
        }
    }

    /** ADR-7: fitted within 512 x 512, aspect ratio kept, never enlarged. */
    #[Group('req-7.5')]
    public function test_7_5_the_output_fits_within_512_pixels(): void
    {
        $cases = [
            [ImageFixtures::png(600, 300), [512, 256]],
            [ImageFixtures::jpeg(300, 600), [256, 512]],
            [ImageFixtures::webp(513, 513), [512, 512]],
            [ImageFixtures::png(1, 3000), [1, 512]],
            [ImageFixtures::png(16, 16), [16, 16]],
        ];

        foreach ($cases as [$bytes, $expected]) {
            $image = ImageInspector::decode($this->sanitizer->toWebp($this->file($bytes)))['image'];

            $this->assertInstanceOf(GdImage::class, $image);
            $this->assertSame($expected, [imagesx($image), imagesy($image)]);
        }
    }

    /** ADR-7: transparency survives the copy onto the new canvas. */
    #[Group('req-7.5')]
    public function test_7_5_transparency_is_kept(): void
    {
        $image = imagecreatetruecolor(20, 20);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 10, 20, 30, 127));
        imagefilledrectangle($image, 0, 0, 9, 19, imagecolorallocatealpha($image, 200, 30, 30, 0));
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();

        $webp = ImageInspector::decode($this->sanitizer->toWebp($this->file($png)))['image'];

        $this->assertInstanceOf(GdImage::class, $webp);
        $this->assertSame(0, (imagecolorat($webp, 2, 10) >> 24) & 0x7F, 'Opaque half stays opaque.');
        $this->assertSame(127, (imagecolorat($webp, 17, 10) >> 24) & 0x7F, 'Transparent half stays transparent.');
    }

    // ---------------------------------------------------------------------------------------------

    private function file(string $bytes): string
    {
        return (string) ImageFixtures::upload($bytes, 'fixture', 'application/octet-stream')->getRealPath();
    }

    private function assertRejected(string $reason, callable $call): void
    {
        try {
            $call();
        } catch (ImageRejected $rejected) {
            $this->assertSame($reason, $rejected->reason);

            return;
        }

        $this->fail("Expected ImageRejected ({$reason}).");
    }
}
