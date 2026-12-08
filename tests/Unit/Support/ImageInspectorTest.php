<?php

namespace Tests\Unit\Support;

use GdImage;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\ImageFixtures;
use Tests\Support\ImageInspector;

/**
 * Self-checks for the TS2.4 byte-level inspector: clean GD output passes, and every metadata
 * carrier, trailing payload and malformed container is caught.
 */
#[Group('support')]
final class ImageInspectorTest extends TestCase
{
    public function test_ts2_4_clean_gd_output_passes_every_check(): void
    {
        foreach (['jpeg' => ImageFixtures::jpeg(), 'png' => ImageFixtures::png(), 'webp' => ImageFixtures::webp()] as $format => $bytes) {
            $this->assertSame($format, ImageInspector::format($bytes));
            ImageInspector::assertNoMetadata($bytes);
            ImageInspector::assertNoPayload($bytes);
        }
    }

    /** TS8: GD writes its own COM segment, which the JPEG check must allow. */
    public function test_ts8_gd_jpeg_output_carries_a_creator_comment(): void
    {
        $comments = array_values(array_filter(
            ImageInspector::jpegStructure(ImageFixtures::jpeg())['segments'],
            static fn (array $segment): bool => $segment['marker'] === 0xFE,
        ));

        $this->assertCount(1, $comments);
        $this->assertStringStartsWith('CREATOR: gd-jpeg v1.0 (using IJG JPEG v', $comments[0]['data']);
        ImageInspector::assertCleanJpeg(ImageFixtures::jpeg());
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function carriers(): array
    {
        return [
            'B1 COM payload' => ['jpegWithCommentPayload', '/COM segment at offset 2: the bytes contain "<\?php"/'],
            'B2 EXIF APP1' => ['jpegWithExifGpsPayload', '/APP1 \(Exif\/XMP\) segment at offset 2/'],
            'B4 after EOI' => ['jpegWithTrailingPayload', '/bytes after EOI/'],
            'B3 tEXt' => ['pngWithTextPayload', '/PNG has a tEXt chunk/'],
            'B3b eXIf' => ['pngWithExifPayload', '/PNG has a eXIf chunk/'],
            'B4 after IEND' => ['pngWithTrailingPayload', '/bytes after IEND/'],
            'C1 private chunk' => ['pngAtLimitControl', '/PNG has a prVt chunk/'],
        ];
    }

    #[DataProvider('carriers')]
    public function test_ts2_4_metadata_walk_flags_each_carrier(string $builder, string $expectedFailure): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageMatches($expectedFailure);

        ImageInspector::assertNoMetadata(ImageFixtures::make($builder));
    }

    public function test_ts2_4_webp_exif_and_xmp_chunks_are_flagged_even_with_a_correct_riff_size(): void
    {
        foreach (['EXIF' => ImageFixtures::exifTiff(), 'XMP ' => '<x:xmpmeta>'.ImageFixtures::MARKER.'</x:xmpmeta>'] as $fourcc => $data) {
            $webp = self::webpWithChunk(ImageFixtures::webp(), $fourcc, $data);
            $structure = ImageInspector::webpStructure($webp);

            $this->assertSame(strlen($webp) - 8, $structure['riffSize'], 'Precondition: the RIFF size is consistent.');
            $this->assertSame($fourcc, $structure['chunks'][1]['fourcc']);

            try {
                ImageInspector::assertCleanWebp($webp);
                $this->fail("A WebP with a {$fourcc} chunk passed.");
            } catch (AssertionFailedError $e) {
                $this->assertStringContainsString("WebP has a {$fourcc} chunk", $e->getMessage());
            }
        }
    }

    public function test_ts2_4_webp_trailing_bytes_break_the_riff_size_check(): void
    {
        $webp = ImageFixtures::webp().ImageFixtures::PAYLOAD;

        $this->assertSame(ImageFixtures::PAYLOAD, ImageInspector::webpStructure($webp)['trailing']);
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('WebP RIFF size does not match the file length.');

        ImageInspector::assertCleanWebp($webp);
    }

    public function test_ts2_4_jpeg_walk_reads_through_entropy_data_to_the_real_eoi(): void
    {
        $noisy = self::encode(self::noise(96, 96), 'jpeg');
        $structure = ImageInspector::jpegStructure($noisy);
        $sos = array_values(array_filter($structure['segments'], static fn (array $s): bool => $s['marker'] === 0xDA))[0];
        $scan = substr($noisy, $sos['offset'] + 2 + $sos['length'], -2);

        $this->assertStringContainsString("\xFF\x00", $scan, 'Precondition: the scan data has stuffed FF bytes.');
        $this->assertSame('', $structure['trailing']);
        $this->assertSame(0xD9, end($structure['segments'])['marker']);
        $this->assertSame(strlen($noisy) - 2, end($structure['segments'])['offset']);

        // A COM segment holding the bytes of an EOI marker does not end the walk early.
        $withFakeEoi = ImageFixtures::insertJpegSegmentAfterSoi($noisy, 0xFE, "\xFF\xD9 not an EOI");
        $this->assertSame('', ImageInspector::jpegStructure($withFakeEoi)['trailing']);
        ImageInspector::assertCleanJpeg($withFakeEoi);
    }

    public function test_ts2_4_jpeg_walk_handles_progressive_scans(): void
    {
        $image = self::noise(64, 64);
        imageinterlace($image, true);
        $progressive = self::encode($image, 'jpeg');
        $scans = array_filter(ImageInspector::jpegStructure($progressive)['segments'], static fn (array $s): bool => $s['marker'] === 0xDA);

        $this->assertGreaterThan(1, count($scans), 'Precondition: GD wrote a progressive JPEG.');
        ImageInspector::assertCleanJpeg($progressive);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('JPEG has 1 bytes after EOI.');

        ImageInspector::assertCleanJpeg($progressive."\0");
    }

    public function test_ts2_4_payload_check_catches_tags_in_any_case_and_the_marker(): void
    {
        foreach (['<?php echo 1;', '<?PHP echo 1;', '<?= 1 ?>', 'xx'.ImageFixtures::MARKER.'xx'] as $bytes) {
            try {
                ImageInspector::assertNoPayload(ImageFixtures::png().$bytes);
                $this->fail('Not caught: '.$bytes);
            } catch (AssertionFailedError $e) {
                $this->assertStringContainsString('the bytes contain', $e->getMessage());
            }
        }

        ImageInspector::assertNoPayload(ImageFixtures::png().'<? xml');
    }

    /** The approach the upload pipeline relies on: decode, then re-encode, drops every carrier. */
    #[DataProvider('carrierBuilders')]
    public function test_ts2_4_gd_reencoding_removes_payload_and_metadata(string $builder): void
    {
        $decoded = ImageInspector::decode(ImageFixtures::make($builder));
        $this->assertNotFalse($decoded['image']);

        foreach (['webp', 'png', 'jpeg'] as $format) {
            $reencoded = self::encode($decoded['image'], $format);

            ImageInspector::assertNoMetadata($reencoded);
            ImageInspector::assertNoPayload($reencoded);
        }
    }

    /** @return array<string, array{0: string}> */
    public static function carrierBuilders(): array
    {
        return array_map(static fn (array $case): array => [$case[0]], ImageFixtures::carrierCases());
    }

    public function test_ts2_4_malformed_files_fail_the_check_instead_of_erroring(): void
    {
        $cases = [
            'truncated PNG' => substr(ImageFixtures::png(), 0, 40),
            'JPEG without EOI' => substr(ImageFixtures::jpeg(), 0, -2),
            'WebP chunk overrunning RIFF' => substr_replace(ImageFixtures::webp(), pack('V', 0xFFFF), 16, 4),
            'not an image' => ImageFixtures::PAYLOAD,
        ];

        foreach ($cases as $id => $bytes) {
            try {
                ImageInspector::assertNoMetadata($bytes);
                $this->fail("{$id} passed.");
            } catch (AssertionFailedError $e) {
                $this->assertMatchesRegularExpression('/Malformed image|Expected a JPEG, PNG or WebP image/', $e->getMessage(), $id);
            }
        }
    }

    public function test_ts2_4_decode_collects_gd_warnings_instead_of_raising_them(): void
    {
        $result = ImageInspector::decode(ImageFixtures::truncatedJpeg());

        $this->assertFalse($result['image']);
        $this->assertNotSame([], $result['warnings']);
        $this->assertFalse(ImageInspector::decode('')['image']);
    }

    // ---------------------------------------------------------------------------------------------

    private static function webpWithChunk(string $webp, string $fourcc, string $data): string
    {
        $chunk = $fourcc.pack('V', strlen($data)).$data.(strlen($data) % 2 === 1 ? "\0" : '');
        $bytes = $webp.$chunk;

        return substr_replace($bytes, pack('V', strlen($bytes) - 8), 4, 4);
    }

    private static function noise(int $width, int $height): GdImage
    {
        mt_srand(20261207);
        $image = imagecreatetruecolor($width, $height);

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }

        mt_srand();

        return $image;
    }

    private static function encode(GdImage $image, string $format): string
    {
        ob_start();
        match ($format) {
            'jpeg' => imagejpeg($image, null, 90),
            'png' => imagepng($image),
            'webp' => imagewebp($image, null, 80),
        };

        return (string) ob_get_clean();
    }
}
