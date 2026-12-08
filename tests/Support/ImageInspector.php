<?php

namespace Tests\Support;

use GdImage;
use PHPUnit\Framework\Assert;
use UnexpectedValueException;
use ValueError;

/**
 * Byte-level checks on image files (design.md TS2.4). No dependency on ext-exif.
 *
 * The walkers throw UnexpectedValueException on malformed input; the assert* methods turn that
 * into a test failure. GD's own "CREATOR: gd-jpeg" COM segment is allowed.
 */
final class ImageInspector
{
    /** PNG chunk types a re-encoded image may contain (TS2.4). */
    public const PNG_ALLOWED_CHUNKS = ['IHDR', 'PLTE', 'tRNS', 'IDAT', 'IEND', 'sRGB', 'gAMA', 'cHRM', 'pHYs', 'bKGD'];

    /** Metadata blocks that must never survive re-encoding, by format. */
    public const JPEG_FORBIDDEN_MARKERS = [0xE1 => 'APP1 (Exif/XMP)', 0xED => 'APP13 (Photoshop/IPTC)'];

    public const PNG_FORBIDDEN_CHUNKS = ['tEXt', 'zTXt', 'iTXt', 'eXIf', 'prVt'];

    public const WEBP_FORBIDDEN_CHUNKS = ['EXIF', 'XMP '];

    /** The image format from its magic bytes: jpeg, png, webp, gif or null. */
    public static function format(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'jpeg',
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => 'png',
            strlen($bytes) >= 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'webp',
            str_starts_with($bytes, 'GIF87a'), str_starts_with($bytes, 'GIF89a') => 'gif',
            default => null,
        };
    }

    /**
     * Decode with GD, collecting warnings instead of emitting them (a GD warning is a test failure
     * in the base runner and a WARN line in Collision's output).
     *
     * @return array{image: GdImage|false, warnings: list<string>}
     */
    public static function decode(string $bytes): array
    {
        return self::quietly(static function () use ($bytes) {
            try {
                return imagecreatefromstring($bytes);
            } catch (ValueError) {
                return false;   // empty input
            }
        });
    }

    /**
     * getimagesizefromstring() without emitting warnings: reads the header only, no pixel decode.
     *
     * @return array{size: array<int|string, mixed>|false, warnings: list<string>}
     */
    public static function headerSize(string $bytes): array
    {
        $result = self::quietly(static function () use ($bytes) {
            try {
                return getimagesizefromstring($bytes);
            } catch (ValueError) {
                return false;
            }
        });

        return ['size' => $result['image'], 'warnings' => $result['warnings']];
    }

    // ---------------------------------------------------------------------------------------------
    // Walkers
    // ---------------------------------------------------------------------------------------------

    /**
     * Walk every JPEG marker segment from SOI to EOI, skipping entropy-coded data (FF00 stuffing,
     * RST0-7 and fill bytes), so the EOI found is the real one and not a stray FFD9 in a segment.
     * Each segment's offset is the position of its 0xFF byte.
     *
     * @return array{segments: list<array{marker: int, offset: int, length: int, data: string}>, trailing: string}
     */
    public static function jpegStructure(string $bytes): array
    {
        if (! str_starts_with($bytes, "\xFF\xD8")) {
            throw new UnexpectedValueException('Not a JPEG: no SOI marker.');
        }

        $length = strlen($bytes);
        $segments = [['marker' => 0xD8, 'offset' => 0, 'length' => 0, 'data' => '']];
        $position = 2;

        while ($position < $length) {
            if ($bytes[$position] !== "\xFF") {
                throw new UnexpectedValueException("JPEG: expected a marker at offset {$position}.");
            }

            while ($position + 1 < $length && $bytes[$position + 1] === "\xFF") {
                $position++;   // fill bytes
            }

            if ($position + 1 >= $length) {
                break;
            }

            $marker = ord($bytes[$position + 1]);

            if ($marker === 0xD9) {
                $segments[] = ['marker' => 0xD9, 'offset' => $position, 'length' => 0, 'data' => ''];

                return ['segments' => $segments, 'trailing' => (string) substr($bytes, $position + 2)];
            }

            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                $segments[] = ['marker' => $marker, 'offset' => $position, 'length' => 0, 'data' => ''];
                $position += 2;

                continue;
            }

            if ($position + 4 > $length) {
                break;
            }

            $segmentLength = unpack('n', substr($bytes, $position + 2, 2))[1];

            if ($segmentLength < 2 || $position + 2 + $segmentLength > $length) {
                throw new UnexpectedValueException(sprintf('JPEG: segment FF%02X at offset %d overruns the file.', $marker, $position));
            }

            $segments[] = [
                'marker' => $marker,
                'offset' => $position,
                'length' => $segmentLength,
                'data' => substr($bytes, $position + 4, $segmentLength - 2),
            ];
            $position += 2 + $segmentLength;

            if ($marker === 0xDA) {
                $position = self::endOfEntropyCodedData($bytes, $position);
            }
        }

        throw new UnexpectedValueException('JPEG: no EOI marker.');
    }

    /**
     * Walk every PNG chunk from the signature to IEND.
     *
     * @return array{chunks: list<array{type: string, offset: int, length: int, data: string, crcValid: bool}>, trailing: string}
     */
    public static function pngStructure(string $bytes): array
    {
        if (! str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            throw new UnexpectedValueException('Not a PNG: bad signature.');
        }

        $length = strlen($bytes);
        $chunks = [];
        $position = 8;

        while ($position + 12 <= $length) {
            $chunkLength = unpack('N', substr($bytes, $position, 4))[1];
            $type = substr($bytes, $position + 4, 4);

            if ($position + 12 + $chunkLength > $length) {
                throw new UnexpectedValueException("PNG: chunk {$type} at offset {$position} overruns the file.");
            }

            $data = substr($bytes, $position + 8, $chunkLength);
            $crc = unpack('N', substr($bytes, $position + 8 + $chunkLength, 4))[1];

            $chunks[] = [
                'type' => $type,
                'offset' => $position,
                'length' => $chunkLength,
                'data' => $data,
                'crcValid' => $crc === crc32($type.$data),
            ];
            $position += 12 + $chunkLength;

            if ($type === 'IEND') {
                return ['chunks' => $chunks, 'trailing' => (string) substr($bytes, $position)];
            }
        }

        throw new UnexpectedValueException('PNG: no IEND chunk.');
    }

    /**
     * Walk the chunks of a WebP RIFF container. Chunks are read up to the end the RIFF header
     * declares (or the end of the file, if shorter); bytes beyond the declared end are "trailing".
     *
     * @return array{riffSize: int, fileSize: int, chunks: list<array{fourcc: string, offset: int, size: int, data: string}>, trailing: string}
     */
    public static function webpStructure(string $bytes): array
    {
        if (self::format($bytes) !== 'webp') {
            throw new UnexpectedValueException('Not a WebP: no RIFF/WEBP header.');
        }

        $fileSize = strlen($bytes);
        $riffSize = unpack('V', substr($bytes, 4, 4))[1];
        $end = min($fileSize, 8 + $riffSize);
        $chunks = [];
        $position = 12;

        while ($position + 8 <= $end) {
            $fourcc = substr($bytes, $position, 4);
            $size = unpack('V', substr($bytes, $position + 4, 4))[1];

            if ($position + 8 + $size > $end) {
                throw new UnexpectedValueException("WebP: chunk {$fourcc} at offset {$position} overruns the RIFF data.");
            }

            $chunks[] = ['fourcc' => $fourcc, 'offset' => $position, 'size' => $size, 'data' => substr($bytes, $position + 8, $size)];
            $position += 8 + $size + ($size % 2);
        }

        if ($position < $end) {
            throw new UnexpectedValueException("WebP: {$position} is not a chunk boundary.");
        }

        return ['riffSize' => $riffSize, 'fileSize' => $fileSize, 'chunks' => $chunks, 'trailing' => (string) substr($bytes, $end)];
    }

    /** The TIFF part of the first APP1 "Exif" segment of a JPEG, or null. */
    public static function jpegExifTiff(string $jpeg): ?string
    {
        foreach (self::jpegStructure($jpeg)['segments'] as $segment) {
            if ($segment['marker'] === 0xE1 && str_starts_with($segment['data'], "Exif\0\0")) {
                return substr($segment['data'], 6);
            }
        }

        return null;
    }

    /** The data of the first PNG chunk of the given type, or null. */
    public static function pngChunkData(string $png, string $type): ?string
    {
        foreach (self::pngStructure($png)['chunks'] as $chunk) {
            if ($chunk['type'] === $type) {
                return $chunk['data'];
            }
        }

        return null;
    }

    /**
     * Read IFD0 and the GPS IFD of a TIFF structure (APP1 Exif / eXIf payload). ASCII values are
     * returned without the trailing NUL, SHORT/LONG as int, RATIONAL as a list of [numerator, denominator].
     *
     * @return array{ifd0: array<int, mixed>, gps: array<int, mixed>}
     */
    public static function exifTags(string $tiff): array
    {
        $order = substr($tiff, 0, 2);

        if ($order !== 'II' && $order !== 'MM') {
            throw new UnexpectedValueException('TIFF: unknown byte order.');
        }

        $short = $order === 'II' ? 'v' : 'n';
        $long = $order === 'II' ? 'V' : 'N';
        $u16 = static fn (int $at): int => unpack($short, substr($tiff, $at, 2))[1];
        $u32 = static fn (int $at): int => unpack($long, substr($tiff, $at, 4))[1];

        if ($u16(2) !== 42) {
            throw new UnexpectedValueException('TIFF: bad magic number.');
        }

        $readIfd = static function (int $offset) use ($tiff, $u16, $u32): array {
            if ($offset + 2 > strlen($tiff)) {
                throw new UnexpectedValueException("TIFF: IFD offset {$offset} is outside the data.");
            }

            $tags = [];

            for ($i = 0, $count = $u16($offset); $i < $count; $i++) {
                $entry = $offset + 2 + 12 * $i;
                [$tag, $type, $n] = [$u16($entry), $u16($entry + 2), $u32($entry + 4)];
                $size = [1 => 1, 2 => 1, 3 => 2, 4 => 4, 5 => 8][$type] ?? 0;
                $valueAt = $size * $n <= 4 ? $entry + 8 : $u32($entry + 8);

                $tags[$tag] = match ($type) {
                    2 => rtrim(substr($tiff, $valueAt, $n), "\0"),
                    3 => $u16($valueAt),
                    4 => $u32($valueAt),
                    5 => array_map(static fn (int $k): array => [$u32($valueAt + 8 * $k), $u32($valueAt + 8 * $k + 4)], range(0, $n - 1)),
                    default => substr($tiff, $valueAt, $size * $n),
                };
            }

            return $tags;
        };

        $ifd0 = $readIfd($u32(4));

        return ['ifd0' => $ifd0, 'gps' => isset($ifd0[0x8825]) ? $readIfd($ifd0[0x8825]) : []];
    }

    // ---------------------------------------------------------------------------------------------
    // Assertions (TS2.4)
    // ---------------------------------------------------------------------------------------------

    /** No PHP open tag (any case), no short echo tag and no fixture marker anywhere in the bytes. */
    public static function assertNoPayload(string $bytes, string $message = ''): void
    {
        $prefix = $message === '' ? '' : $message.': ';

        Assert::assertFalse(stripos($bytes, '<?php') !== false, $prefix.'the bytes contain "<?php".');
        Assert::assertFalse(str_contains($bytes, '<?='), $prefix.'the bytes contain "<?=".');
        Assert::assertFalse(str_contains($bytes, ImageFixtures::MARKER), $prefix.'the bytes contain the fixture marker.');
    }

    /** The metadata walk for the file's format: JPEG, PNG or WebP. */
    public static function assertNoMetadata(string $bytes): void
    {
        match (self::format($bytes)) {
            'jpeg' => self::assertCleanJpeg($bytes),
            'png' => self::assertCleanPng($bytes),
            'webp' => self::assertCleanWebp($bytes),
            default => Assert::fail('Expected a JPEG, PNG or WebP image.'),
        };
    }

    /** No APP1 or APP13, no marker in any COM segment, nothing after EOI. */
    public static function assertCleanJpeg(string $bytes): void
    {
        $structure = self::walkOrFail(static fn () => self::jpegStructure($bytes));

        foreach ($structure['segments'] as $segment) {
            Assert::assertArrayNotHasKey(
                $segment['marker'],
                self::JPEG_FORBIDDEN_MARKERS,
                sprintf('JPEG has a %s segment at offset %d.', self::JPEG_FORBIDDEN_MARKERS[$segment['marker']] ?? '', $segment['offset']),
            );

            if ($segment['marker'] === 0xFE) {
                self::assertNoPayload($segment['data'], sprintf('JPEG COM segment at offset %d', $segment['offset']));
            }
        }

        Assert::assertSame(0, strlen($structure['trailing']), 'JPEG has '.strlen($structure['trailing']).' bytes after EOI.');
    }

    /** Only allowed chunk types, valid CRCs, nothing after IEND. */
    public static function assertCleanPng(string $bytes): void
    {
        $structure = self::walkOrFail(static fn () => self::pngStructure($bytes));

        foreach ($structure['chunks'] as $chunk) {
            Assert::assertNotContains($chunk['type'], self::PNG_FORBIDDEN_CHUNKS, "PNG has a {$chunk['type']} chunk at offset {$chunk['offset']}.");
            Assert::assertContains($chunk['type'], self::PNG_ALLOWED_CHUNKS, "PNG has an unexpected {$chunk['type']} chunk at offset {$chunk['offset']}.");
            Assert::assertTrue($chunk['crcValid'], "PNG chunk {$chunk['type']} at offset {$chunk['offset']} has a bad CRC.");
        }

        Assert::assertSame(0, strlen($structure['trailing']), 'PNG has '.strlen($structure['trailing']).' bytes after IEND.');
    }

    /** RIFF size equals the file length minus 8, and no EXIF or XMP chunk. */
    public static function assertCleanWebp(string $bytes): void
    {
        $structure = self::walkOrFail(static fn () => self::webpStructure($bytes));

        Assert::assertSame($structure['fileSize'] - 8, $structure['riffSize'], 'WebP RIFF size does not match the file length.');

        foreach ($structure['chunks'] as $chunk) {
            Assert::assertNotContains($chunk['fourcc'], self::WEBP_FORBIDDEN_CHUNKS, "WebP has a {$chunk['fourcc']} chunk at offset {$chunk['offset']}.");
        }
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * @template T
     *
     * @param  callable(): T  $walk
     * @return T
     */
    private static function walkOrFail(callable $walk): mixed
    {
        try {
            return $walk();
        } catch (UnexpectedValueException $e) {
            Assert::fail('Malformed image: '.$e->getMessage());
        }
    }

    /** Position of the marker that ends the entropy-coded data starting at $position. */
    private static function endOfEntropyCodedData(string $bytes, int $position): int
    {
        $length = strlen($bytes);

        while (true) {
            $next = strpos($bytes, "\xFF", $position);

            if ($next === false || $next + 1 >= $length) {
                throw new UnexpectedValueException('JPEG: entropy-coded data runs to the end of the file.');
            }

            $following = ord($bytes[$next + 1]);

            if ($following === 0x00 || ($following >= 0xD0 && $following <= 0xD7)) {
                $position = $next + 2;   // byte stuffing or a restart marker: still entropy-coded data

                continue;
            }

            if ($following === 0xFF) {
                $position = $next + 1;   // fill byte; look again from the next 0xFF

                continue;
            }

            return $next;
        }
    }

    /**
     * Run $call with an error handler that records warnings instead of reporting them.
     *
     * @param  callable(): mixed  $call
     * @return array{image: mixed, warnings: list<string>}
     */
    private static function quietly(callable $call): array
    {
        $warnings = [];

        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            $result = $call();
        } finally {
            restore_error_handler();
        }

        return ['image' => $result, 'warnings' => $warnings];
    }
}
