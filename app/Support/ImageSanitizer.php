<?php

namespace App\Support;

use App\Exceptions\ImageRejected;
use GdImage;
use ValueError;

/**
 * The content checks and the re-encoding of an uploaded profile picture (7.2-7.5, 7.12; design
 * "Upload: why a disguised script can never run", layers 0-2, and "ImageSanitizer sketch"; ADR-6,
 * ADR-7, ADR-8, ADR-36). Plain GD, no image library, so every step is visible here.
 *
 *   assertNoPhpCode()  layer 0: refuse raw bytes that contain PHP code, before anything parses them.
 *   toWebp()           layer 1: accept only what decodes as JPEG, PNG or WebP within the limits,
 *                      reading the header before any pixel is decoded;
 *                      layer 2: return a NEW lossy WebP drawn from the decoded pixels only, at most
 *                      512 px a side. The uploaded bytes are never returned or written anywhere.
 *
 * The file name and the content type the browser sent play no part here (7.2). Every refusal is an
 * ImageRejected with a fixed reason code; StoreProfilePicture logs it and shows a field error.
 */
final class ImageSanitizer
{
    /** 7.4: 2 MB, read as 2 MiB (Laravel's max:2048, in kilobytes). */
    public const MAX_BYTES = 2 * 1024 * 1024;

    /** 7.4: the largest width and height accepted. */
    public const MAX_SIDE = 4000;

    /** ADR-7: the stored picture fits within 512 x 512 pixels. */
    public const OUTPUT_MAX_SIDE = 512;

    /** ADR-7: lossy WebP quality. */
    public const WEBP_QUALITY = 80;

    /**
     * 7.12: a PHP open tag (stripos(), so any letter case) and the stub that ends every phar archive.
     * Not "<?=": three bytes that appear by chance in about 1 in 8 compressed photos (ADR-36).
     */
    public const PHP_CODE_MARKERS = ['<?php', '__halt_compiler'];

    /**
     * The only formats accepted, each decoded by the GD loader for exactly that format. Never
     * imagecreatefromstring(): it guesses the format and would also read GIF, BMP, WBMP, XBM, ...
     */
    private const LOADERS = [
        IMAGETYPE_JPEG => 'imagecreatefromjpeg',
        IMAGETYPE_PNG => 'imagecreatefrompng',
        IMAGETYPE_WEBP => 'imagecreatefromwebp',
    ];

    /**
     * Layer 0 (7.12, ADR-36). Reject the upload when its raw bytes contain PHP code, even if the
     * file is a valid image with an innocent name such as photo.jpg. Runs on the bytes exactly as
     * uploaded, before any decoding.
     *
     * @throws ImageRejected php_code
     */
    public function assertNoPhpCode(string $bytes): void
    {
        foreach (self::PHP_CODE_MARKERS as $marker) {
            if (stripos($bytes, $marker) !== false) {
                throw ImageRejected::phpCode();
            }
        }
    }

    /**
     * Layers 1 and 2 (7.2-7.5). Decode the image file at $path and return a newly encoded WebP of
     * it. Payloads a byte scan cannot see (for example PHP compressed inside a PNG zTXt chunk) and
     * all metadata (EXIF with GPS location, comments, trailing bytes) are left behind, because only
     * decoded pixels are copied into the new file.
     *
     * @throws ImageRejected type, dimensions, undecodable or encode
     */
    public function toWebp(string $path): string
    {
        // 1a. The header only: no pixel is decoded yet. The type must be JPEG, PNG or WebP, and
        //     each side 1-4000 px, which bounds the memory the decoder may allocate (ADR-8), so a
        //     small file claiming 50000 x 50000 pixels is refused here.
        $header = self::gd(static fn () => getimagesize($path));

        if (! is_array($header) || ! isset(self::LOADERS[$header[2]])) {
            throw ImageRejected::type();
        }

        [$width, $height, $type] = $header;

        if ($width < 1 || $height < 1 || $width > self::MAX_SIDE || $height > self::MAX_SIDE) {
            throw ImageRejected::dimensions();
        }

        // 1b. Decode every pixel with that format's own loader. Damaged data (a GD warning or
        //     error), or pixels that do not match the size the header claimed, are refused.
        $source = self::gd(static fn () => (self::LOADERS[$type])($path));

        if (! $source instanceof GdImage || imagesx($source) !== $width || imagesy($source) !== $height) {
            throw ImageRejected::undecodable();
        }

        // 2a. Copy the pixels onto a NEW truecolor canvas, scaled to fit within 512 x 512 (never
        //     enlarged), keeping transparency. A truecolor canvas also takes palette PNGs safely.
        $scale = min(1, self::OUTPUT_MAX_SIDE / max($width, $height));
        $canvas = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, imagesx($canvas), imagesy($canvas), $width, $height);

        // 2b. Encode the canvas as a lossy WebP. GD writes pixels only: no EXIF, no comments, none
        //     of the uploaded bytes.
        ob_start();

        try {
            $encoded = self::gd(static fn () => imagewebp($canvas, null, self::WEBP_QUALITY));
        } finally {
            $webp = (string) ob_get_clean();
        }

        // 2c. Check that what will be stored really is a WebP file ("RIFF", size, "WEBP").
        if ($encoded !== true || strlen($webp) < 12 || ! str_starts_with($webp, 'RIFF') || substr($webp, 8, 4) !== 'WEBP') {
            throw ImageRejected::encode();
        }

        return $webp;
    }

    /**
     * Run one GD call. Any warning or notice it raises (libjpeg, libpng and libwebp report damaged
     * data that way), or a ValueError, makes the result false: a file GD complains about is refused,
     * whatever the application's global error handler would do with the warning. Nothing is printed.
     *
     * @template T
     *
     * @param  callable(): T  $call
     * @return T|false
     */
    private static function gd(callable $call): mixed
    {
        $warned = false;

        set_error_handler(static function () use (&$warned): bool {
            $warned = true;

            return true;
        }, E_WARNING | E_NOTICE);

        try {
            $result = $call();
        } catch (ValueError) {
            return false;
        } finally {
            restore_error_handler();
        }

        return $warned ? false : $result;
    }
}
