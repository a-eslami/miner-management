<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * An uploaded profile picture was refused by ImageSanitizer or StoreProfilePicture (7.3-7.5, 7.12;
 * design "Error handling" > Upload rejected).
 *
 * $reason is the code written to the security log (one of App\Support\SecurityLog::REASONS) and the
 * exception message is the field error the user sees. Both are fixed strings: neither ever holds
 * the file name or any byte of the file (NFR-4). StoreProfilePicture turns this exception into a
 * `picture` validation error, so a rejected image is never a 500.
 */
final class ImageRejected extends RuntimeException
{
    public const NOT_AN_ALLOWED_IMAGE = 'The file must be a JPEG, PNG or WebP image.';

    public const TOO_LARGE = 'The image must be 2 MB or smaller.';

    public const TOO_MANY_PIXELS = 'The image must be at most 4000 × 4000 pixels.';

    public const CONTAINS_PHP_CODE = 'Files that contain PHP code are not accepted.';

    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    /** 7.12: the raw bytes contain "<?php" or "__HALT_COMPILER". */
    public static function phpCode(): self
    {
        return new self('php_code', self::CONTAINS_PHP_CODE);
    }

    /** 7.4: more bytes than the 2 MB limit. */
    public static function tooLarge(): self
    {
        return new self('max', self::TOO_LARGE);
    }

    /** 7.2, 7.3: the header is not a JPEG, PNG or WebP header. */
    public static function type(): self
    {
        return new self('type', self::NOT_AN_ALLOWED_IMAGE);
    }

    /** 7.4: the header claims a width or height outside 1-4000 pixels. */
    public static function dimensions(): self
    {
        return new self('dimensions', self::TOO_MANY_PIXELS);
    }

    /** 7.3: the pixel data does not decode cleanly, or not to the size its header claims. */
    public static function undecodable(): self
    {
        return new self('undecodable', self::NOT_AN_ALLOWED_IMAGE);
    }

    /** The re-encoded WebP could not be produced (never seen in practice; not a 500 either). */
    public static function encode(): self
    {
        return new self('encode', self::NOT_AN_ALLOWED_IMAGE);
    }
}
