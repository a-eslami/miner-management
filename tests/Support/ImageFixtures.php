<?php

namespace Tests\Support;

use GdImage;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use LogicException;

/**
 * Upload fixtures built at test time with GD and byte edits (design.md TS2, ADR-31).
 *
 * Nothing binary is committed: every builder returns bytes generated from fixed sizes and colours,
 * so the output is deterministic. upload() wraps bytes in a real UploadedFile (test mode) so that
 * Symfony sniffs the MIME type from the content, as in production. Never use UploadedFile::fake()
 * for security fixtures: its MIME type comes from the client file name.
 */
final class ImageFixtures
{
    public const MARKER = 'MINERTEST-PAYLOAD-7f3a9c';

    public const PAYLOAD = '<?php /*'.self::MARKER."*/ system(\$_GET['c']); ?>";

    /** The 2 MB upload limit as 2 MiB, Laravel's max:2048 (TS2.3, TS9 item 2). */
    public const MAX_BYTES = 2_097_152;

    /** The maximum width and height (TS2.3 C2). */
    public const MAX_DIMENSION = 4000;

    /**
     * TS2.1 A1-A7: files that are not JPEG, PNG or WebP images. Expected outcome: rejected with the
     * image-type message, nothing stored (7.3, 8.2). A8 moved to phpExtensionNameCases() (ADR-36).
     * Each case is [builder, client name, client MIME type]; build the bytes with make($builder).
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function payloadCases(): array
    {
        return [
            'A1 PHP script named shell.jpg' => ['phpScript', 'shell.jpg', 'image/jpeg'],
            'A2 PHP script named shell.php.jpg' => ['phpScript', 'shell.php.jpg', 'image/jpeg'],
            'A3 PHP script sent as image/png' => ['phpScript', 'avatar.png', 'image/png'],
            'A4 GIF magic plus PHP as avatar.gif' => ['gifMagicWithPhp', 'avatar.gif', 'image/gif'],
            'A4 GIF magic plus PHP as avatar.jpg' => ['gifMagicWithPhp', 'avatar.jpg', 'image/jpeg'],
            'A5 SVG with script as avatar.svg' => ['svgWithScript', 'avatar.svg', 'image/svg+xml'],
            'A5 SVG with script as avatar.png' => ['svgWithScript', 'avatar.png', 'image/png'],
            'A6 real GIF image' => ['gif', 'avatar.gif', 'image/gif'],
            'A7 HTML with script' => ['htmlWithScript', 'avatar.jpg', 'image/jpeg'],
            'A7 empty file' => ['emptyFile', 'avatar.jpg', 'image/jpeg'],
            'A7 first half of a real JPEG' => ['truncatedJpeg', 'avatar.jpg', 'image/jpeg'],
        ];
    }

    /**
     * TS2.2 B1-B4 and B3b: real images whose raw bytes contain "<?php". Expected outcome under
     * ADR-36: REJECTED by the byte scan with the PHP-code message, nothing stored (7.12, 8.3 a),
     * although each decodes as a valid image under an allowed name. (Before ADR-36 these were
     * accepted and neutralised; acceptedCarrierCases() now holds the neutralisation fixtures.)
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function carrierCases(): array
    {
        return [
            'B1 JPEG with PHP in a COM segment' => ['jpegWithCommentPayload', 'photo.jpg', 'image/jpeg'],
            'B2 JPEG with EXIF GPS and PHP' => ['jpegWithExifGpsPayload', 'photo.jpg', 'image/jpeg'],
            'B3 PNG with PHP in a tEXt chunk' => ['pngWithTextPayload', 'photo.png', 'image/png'],
            'B3b PNG with EXIF in an eXIf chunk' => ['pngWithExifPayload', 'photo.png', 'image/png'],
            'B4 JPEG with PHP after EOI' => ['jpegWithTrailingPayload', 'photo.jpg', 'image/jpeg'],
            'B4 PNG with PHP after IEND' => ['pngWithTrailingPayload', 'photo.png', 'image/png'],
        ];
    }

    /**
     * TS2.2 B5: a real PNG under a misleading name or client type that is NOT a PHP-executable name
     * and carries no PHP code. Expected outcome: accepted and stored as a new WebP under a
     * server-generated name only (7.2, 7.6): a name or client type can never cause an acceptance,
     * but it cannot block a real image either unless it ends in a PHP extension (7.11).
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function misleadingNameCases(): array
    {
        return [
            'B5 PNG named photo.jpg sent as image/gif' => ['png', 'photo.jpg', 'image/gif'],
            'B5 PNG named photo.jpg sent as text/plain' => ['png', 'photo.jpg', 'text/plain'],
        ];
    }

    /**
     * TS2.2 B5 (photo.php) and A8: a real PNG whose client name ends in a PHP-executable extension,
     * directly, after a path, or before a NUL byte. Expected outcome under ADR-36: REJECTED with the
     * PHP-extension message, nothing stored (7.11), although the content is a valid image.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function phpExtensionNameCases(): array
    {
        return [
            'B5 PNG named photo.php' => ['png', 'photo.php', 'text/plain'],
            'A8 PNG named ../../public/x.php' => ['png', '../../public/x.php', 'image/png'],
            'A8 PNG named x.php NUL .jpg' => ['png', "x.php\0.jpg", 'image/png'],
        ];
    }

    /**
     * Real images with hidden data that is not PHP code the byte scan can see. Expected outcome:
     * accepted, and stored as a new WebP that keeps none of it (7.5, 8.3 b, NFR-4, ADR-36).
     *   - B2n: the B2 EXIF with a GPS position, holding MARKER instead of PHP code;
     *   - B6: the PHP payload zlib-compressed inside a PNG zTXt chunk (no raw "<?php" or MARKER).
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function acceptedCarrierCases(): array
    {
        return [
            'B2n JPEG with EXIF GPS and no PHP' => ['jpegWithExifGps', 'holiday.jpg', 'image/jpeg'],
            'B6 PNG with PHP compressed in a zTXt chunk' => ['pngWithZtxtPayload', 'photo.png', 'image/png'],
        ];
    }

    /**
     * TS2.3: oversize inputs that must be rejected, storing nothing. Use the *Control builders for
     * the boundary values that must be accepted.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function oversizeCases(): array
    {
        return [
            'C1 PNG of 2,097,153 bytes' => ['pngOneByteOverLimit', 'big.png', 'image/png'],
            'C2 palette PNG 4001 x 1' => ['pngTooWide', 'wide.png', 'image/png'],
            'C2 palette PNG 1 x 4001' => ['pngTooTall', 'tall.png', 'image/png'],
            'C3 PNG header claiming 50000 x 50000' => ['pngHeaderBomb', 'bomb.png', 'image/png'],
            'C4 JPEG header claiming 65000 x 65000' => ['jpegHeaderBomb', 'bomb.jpg', 'image/jpeg'],
            'C5 WebP header claiming 16383 x 16383' => ['webpHeaderBomb', 'bomb.webp', 'image/webp'],
        ];
    }

    /**
     * Build fixture bytes by builder name (the plain values used in data providers).
     */
    public static function make(string $builder): string
    {
        $builders = [
            'jpeg', 'png', 'webp', 'gif', 'phpScript', 'gifMagicWithPhp', 'svgWithScript', 'htmlWithScript',
            'emptyFile', 'truncatedJpeg', 'jpegWithCommentPayload', 'jpegWithExifGpsPayload',
            'pngWithTextPayload', 'pngWithExifPayload', 'jpegWithTrailingPayload', 'pngWithTrailingPayload',
            'jpegWithExifGps', 'pngWithZtxtPayload', 'pngOneByteOverLimit', 'pngAtLimitControl', 'pngTooWide', 'pngTooTall', 'pngMaxDimensionControl',
            'pngHeaderBomb', 'jpegHeaderBomb', 'webpHeaderBomb',
        ];

        if (! in_array($builder, $builders, true)) {
            throw new InvalidArgumentException("Unknown image fixture builder [{$builder}].");
        }

        return [self::class, $builder]();
    }

    // ---------------------------------------------------------------------------------------------
    // Base images: small, fixed colours, deterministic.
    // ---------------------------------------------------------------------------------------------

    public static function jpeg(int $width = 16, int $height = 16): string
    {
        return self::capture(static fn (GdImage $image) => imagejpeg($image, null, 90), self::canvas($width, $height));
    }

    public static function png(int $width = 16, int $height = 16): string
    {
        return self::capture(static fn (GdImage $image) => imagepng($image, null, 9), self::canvas($width, $height));
    }

    /** A lossy ("VP8 ") WebP, the simple format TS2.3 C5 relies on. */
    public static function webp(int $width = 16, int $height = 16): string
    {
        return self::capture(static fn (GdImage $image) => imagewebp($image, null, 80), self::canvas($width, $height));
    }

    public static function gif(int $width = 16, int $height = 16): string
    {
        return self::capture(static fn (GdImage $image) => imagegif($image), self::canvas($width, $height));
    }

    /** A palette (indexed) PNG of one solid colour: a few hundred bytes even at 4000 x 4000. */
    public static function palettePng(int $width, int $height): string
    {
        $image = imagecreate($width, $height);
        imagecolorallocate($image, 30, 90, 160);

        return self::capture(static fn (GdImage $image) => imagepng($image, null, 9), $image);
    }

    // ---------------------------------------------------------------------------------------------
    // TS2.1 (a): payload files.
    // ---------------------------------------------------------------------------------------------

    /** A1-A3: the PHP payload only. */
    public static function phpScript(): string
    {
        return self::PAYLOAD;
    }

    /** A4: GIF magic bytes followed by the payload. */
    public static function gifMagicWithPhp(): string
    {
        return 'GIF89a'.self::PAYLOAD;
    }

    /** A5: SVG with an event handler and a script element. */
    public static function svgWithScript(): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(1)</script>'
            .'<!--'.self::MARKER.'--></svg>';
    }

    /** A7: HTML with a script. */
    public static function htmlWithScript(): string
    {
        return '<html><script>alert("'.self::MARKER.'")</script></html>';
    }

    /** A7: an empty file. */
    public static function emptyFile(): string
    {
        return '';
    }

    /** A7: the first half of a real JPEG. */
    public static function truncatedJpeg(): string
    {
        $jpeg = self::jpeg();

        return substr($jpeg, 0, intdiv(strlen($jpeg), 2));
    }

    // ---------------------------------------------------------------------------------------------
    // TS2.2 (b): real images carrying PHP or other hidden data.
    // B1-B4 and B3b hold raw "<?php": rejected by the byte scan (7.12, ADR-36).
    // B2n and B6 hide data the scan cannot see as PHP: accepted and neutralised (7.5, 8.3 b).
    // ---------------------------------------------------------------------------------------------

    /** B1: a COM segment holding the payload, right after SOI. Rejected (7.12). */
    public static function jpegWithCommentPayload(string $payload = self::PAYLOAD): string
    {
        return self::insertJpegSegmentAfterSoi(self::jpeg(), 0xFE, $payload);
    }

    /**
     * B2: an APP1 Exif segment with an ImageDescription holding the payload and a GPS IFD.
     * With the PHP payload: rejected (7.12). With a payload free of PHP code: see jpegWithExifGps().
     */
    public static function jpegWithExifGpsPayload(string $payload = self::PAYLOAD): string
    {
        return self::insertJpegSegmentAfterSoi(self::jpeg(), 0xE1, "Exif\0\0".self::exifTiff($payload));
    }

    /**
     * B2n ("B2 without PHP"): the B2 EXIF with a GPS position, its ImageDescription holding only
     * MARKER. No PHP code, so it is accepted; the stored copy must carry no EXIF (NFR-4, 7.5).
     */
    public static function jpegWithExifGps(): string
    {
        return self::jpegWithExifGpsPayload(self::MARKER);
    }

    /** B3: a tEXt chunk "Comment" holding the payload, before IEND. Rejected (7.12). */
    public static function pngWithTextPayload(string $payload = self::PAYLOAD): string
    {
        return self::insertPngChunkBeforeIend(self::png(), self::pngChunk('tEXt', "Comment\0".$payload));
    }

    /**
     * B3b: an eXIf chunk carrying the B2 TIFF. It goes right after IHDR: libpng warns about an eXIf
     * after IDAT, and GD turns that warning into a PHP warning. Rejected (7.12).
     */
    public static function pngWithExifPayload(string $payload = self::PAYLOAD): string
    {
        return self::insertPngChunkAfterIhdr(self::png(), self::pngChunk('eXIf', self::exifTiff($payload)));
    }

    /** B4: the payload after the JPEG EOI marker. Rejected (7.12). */
    public static function jpegWithTrailingPayload(string $payload = self::PAYLOAD): string
    {
        return self::jpeg()."\n".$payload;
    }

    /** B4: the payload after the PNG IEND chunk. Rejected (7.12). */
    public static function pngWithTrailingPayload(string $payload = self::PAYLOAD): string
    {
        return self::png().$payload;
    }

    /**
     * B6 (8.3 b, ADR-36): a real PNG with a zTXt chunk "Comment" whose zlib-compressed text is the
     * PHP payload, before IEND, with a correct CRC. Neither "<?php" nor MARKER appears in the raw
     * bytes, so the byte scan cannot see it: the upload is accepted and must be neutralised by
     * re-encoding. Throws if compression ever leaves the payload visible.
     */
    public static function pngWithZtxtPayload(string $payload = self::PAYLOAD): string
    {
        $compressed = gzcompress($payload, 9);

        if ($compressed === false) {
            throw new LogicException('zlib failed to compress the B6 payload.');
        }

        // zTXt data: keyword, NUL, compression method 0 (zlib), compressed text.
        $png = self::insertPngChunkBeforeIend(self::png(), self::pngChunk('zTXt', "Comment\0\0".$compressed));

        foreach (['<?php', '__halt_compiler', self::MARKER] as $visible) {
            if (stripos($png, $visible) !== false) {
                throw new LogicException("B6 must not contain [{$visible}] in its raw bytes.");
            }
        }

        return $png;
    }

    /** The decompressed text of the first zTXt chunk of a PNG, or null (B6 self-test). */
    public static function inflateZtxt(string $png): ?string
    {
        $data = ImageInspector::pngChunkData($png, 'zTXt');

        if ($data === null) {
            return null;
        }

        $keywordEnd = strpos($data, "\0");

        if ($keywordEnd === false || ($data[$keywordEnd + 1] ?? null) !== "\0") {
            throw new InvalidArgumentException('The zTXt chunk has no keyword or is not zlib-compressed (method 0).');
        }

        $text = gzuncompress(substr($data, $keywordEnd + 2));

        return $text === false ? null : $text;
    }

    /**
     * A little-endian TIFF structure: IFD0 with ImageDescription (the payload) and a GPS IFD
     * pointer; the GPS IFD holds latitude N 48 51 30 and longitude E 2 17 40.
     */
    public static function exifTiff(string $payload = self::PAYLOAD): string
    {
        $description = $payload."\0";
        $ifd0Offset = 8;
        $gpsOffset = $ifd0Offset + 2 + 2 * 12 + 4;      // 38
        $latitudeOffset = $gpsOffset + 2 + 4 * 12 + 4;  // 92
        $longitudeOffset = $latitudeOffset + 24;        // 116
        $descriptionOffset = $longitudeOffset + 24;     // 140

        $rationals = static fn (array $values): string => implode('', array_map(
            static fn (int $value): string => pack('VV', $value, 1),
            $values,
        ));

        return "II*\0".pack('V', $ifd0Offset)
            // IFD0: 2 entries, then the next-IFD offset (none).
            .pack('v', 2)
            .pack('vvVV', 0x010E, 2, strlen($description), $descriptionOffset)   // ImageDescription, ASCII
            .pack('vvVV', 0x8825, 4, 1, $gpsOffset)                              // GPS IFD pointer, LONG
            .pack('V', 0)
            // GPS IFD: 4 entries, then the next-IFD offset (none).
            .pack('v', 4)
            .pack('vvV', 0x0001, 2, 2)."N\0\0\0"                                 // GPSLatitudeRef
            .pack('vvVV', 0x0002, 5, 3, $latitudeOffset)                         // GPSLatitude, 3 RATIONAL
            .pack('vvV', 0x0003, 2, 2)."E\0\0\0"                                 // GPSLongitudeRef
            .pack('vvVV', 0x0004, 5, 3, $longitudeOffset)                        // GPSLongitude, 3 RATIONAL
            .pack('V', 0)
            .$rationals([48, 51, 30])
            .$rationals([2, 17, 40])
            .$description;
    }

    // ---------------------------------------------------------------------------------------------
    // TS2.3 (c): oversize inputs and their boundary controls.
    // ---------------------------------------------------------------------------------------------

    /** C1: a real PNG padded with a private ancillary chunk to exactly MAX_BYTES + 1 bytes. */
    public static function pngOneByteOverLimit(): string
    {
        return self::pngOfExactSize(self::MAX_BYTES + 1);
    }

    /** C1 control: exactly MAX_BYTES bytes. */
    public static function pngAtLimitControl(): string
    {
        return self::pngOfExactSize(self::MAX_BYTES);
    }

    public static function pngOfExactSize(int $bytes): string
    {
        $png = self::png();
        $padding = $bytes - strlen($png) - 12;

        if ($padding < 0) {
            throw new InvalidArgumentException("A PNG cannot be padded down to {$bytes} bytes.");
        }

        return self::insertPngChunkBeforeIend($png, self::pngChunk('prVt', str_repeat("\0", $padding)));
    }

    /** C2: real dimensions one pixel over the width limit. */
    public static function pngTooWide(): string
    {
        return self::palettePng(self::MAX_DIMENSION + 1, 1);
    }

    /** C2: real dimensions one pixel over the height limit. */
    public static function pngTooTall(): string
    {
        return self::palettePng(1, self::MAX_DIMENSION + 1);
    }

    /** C2 control: 4000 x 4000, solid colour palette PNG. */
    public static function pngMaxDimensionControl(): string
    {
        return self::palettePng(self::MAX_DIMENSION, self::MAX_DIMENSION);
    }

    /** C3: a 1 x 1 PNG whose IHDR claims other dimensions, with the IHDR CRC recomputed. */
    public static function pngHeaderBomb(int $width = 50000, int $height = 50000): string
    {
        $png = substr_replace(self::png(1, 1), pack('NN', $width, $height), 16, 8);

        return substr_replace($png, pack('N', crc32(substr($png, 12, 17))), 29, 4);
    }

    /** C4: a JPEG whose SOF0 claims other dimensions (no checksum involved). */
    public static function jpegHeaderBomb(int $width = 65000, int $height = 65000): string
    {
        $jpeg = self::jpeg();

        foreach (ImageInspector::jpegStructure($jpeg)['segments'] as $segment) {
            if ($segment['marker'] === 0xC0) {
                return substr_replace($jpeg, pack('nn', $height, $width), $segment['offset'] + 5, 4);
            }
        }

        throw new LogicException('GD produced a JPEG without an SOF0 segment.');
    }

    /** C5: a lossy WebP whose VP8 frame header claims other dimensions (no checksum involved). */
    public static function webpHeaderBomb(int $width = 16383, int $height = 16383): string
    {
        $webp = self::webp();

        if (substr($webp, 12, 4) !== 'VP8 ' || substr($webp, 23, 3) !== "\x9D\x01\x2A") {
            throw new LogicException('GD did not produce a simple lossy WebP ("VP8 " chunk).');
        }

        return substr_replace($webp, pack('vv', $width, $height), 26, 4);
    }

    // ---------------------------------------------------------------------------------------------
    // Byte-edit primitives.
    // ---------------------------------------------------------------------------------------------

    /** A complete PNG chunk: length, type, data and CRC over type and data. */
    public static function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }

    public static function insertPngChunkBeforeIend(string $png, string $chunk): string
    {
        if (substr($png, -12, 8) !== "\0\0\0\0IEND") {
            throw new InvalidArgumentException('The PNG does not end with an IEND chunk.');
        }

        return substr($png, 0, -12).$chunk.substr($png, -12);
    }

    public static function insertPngChunkAfterIhdr(string $png, string $chunk): string
    {
        if (substr($png, 12, 4) !== 'IHDR') {
            throw new InvalidArgumentException('The PNG does not start with an IHDR chunk.');
        }

        return substr($png, 0, 33).$chunk.substr($png, 33);
    }

    /** Insert a marker segment (e.g. 0xFE COM, 0xE1 APP1) right after SOI. */
    public static function insertJpegSegmentAfterSoi(string $jpeg, int $marker, string $data): string
    {
        if (strlen($data) > 65533) {
            throw new InvalidArgumentException('A JPEG segment holds at most 65,533 bytes.');
        }

        if (substr($jpeg, 0, 2) !== "\xFF\xD8") {
            throw new InvalidArgumentException('The JPEG does not start with SOI.');
        }

        return substr($jpeg, 0, 2)."\xFF".chr($marker).pack('n', strlen($data) + 2).$data.substr($jpeg, 2);
    }

    // ---------------------------------------------------------------------------------------------
    // Upload wrapper.
    // ---------------------------------------------------------------------------------------------

    /** @var list<string> */
    private static array $temporaryFiles = [];

    private static bool $shutdownRegistered = false;

    /**
     * A real UploadedFile in test mode, backed by a temporary file holding exactly $bytes. Symfony
     * sniffs getMimeType() from the content; the client name and type are what a browser would send.
     */
    public static function upload(string $bytes, string $clientName, string $clientMime): UploadedFile
    {
        // The temporary path never contains the client name: A8 names hold "../" and NUL bytes.
        $path = tempnam(sys_get_temp_dir(), 'minertest-upload-');

        if ($path === false || file_put_contents($path, $bytes) !== strlen($bytes)) {
            throw new LogicException('Could not write the upload fixture to a temporary file.');
        }

        self::$temporaryFiles[] = $path;

        if (! self::$shutdownRegistered) {
            register_shutdown_function(self::cleanup(...));
            self::$shutdownRegistered = true;
        }

        return new UploadedFile($path, $clientName, $clientMime, UPLOAD_ERR_OK, true);
    }

    /** Build a fixture by builder name and wrap it with upload(). */
    public static function uploadCase(string $builder, string $clientName, string $clientMime): UploadedFile
    {
        return self::upload(self::make($builder), $clientName, $clientMime);
    }

    /** Delete the temporary files created by upload(). The base TestCase calls this in tearDown. */
    public static function cleanup(): void
    {
        foreach (self::$temporaryFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        self::$temporaryFiles = [];
    }

    // ---------------------------------------------------------------------------------------------

    private static function canvas(int $width, int $height): GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 30, 90, 160));
        imagefilledrectangle($image, 0, 0, intdiv($width, 2), intdiv($height, 2), imagecolorallocate($image, 240, 200, 40));

        return $image;
    }

    /**
     * @param  callable(GdImage): bool  $encode
     */
    private static function capture(callable $encode, GdImage $image): string
    {
        ob_start();

        try {
            $ok = $encode($image);
        } finally {
            $bytes = (string) ob_get_clean();
        }

        if (! $ok || $bytes === '') {
            throw new LogicException('GD failed to encode the fixture image.');
        }

        return $bytes;
    }
}
