<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use RuntimeException;

/**
 * Refuses a password that is on the bundled list of common passwords (10.9, ADR-35).
 *
 * The list is resources/security/common-passwords.txt (SecLists, the 1,000,000 most common
 * passwords, filtered to the 46,146 entries of 12 or more characters, about 660 KB; MIT; source,
 * filter and licence in COMMON-PASSWORDS-LICENSE.md next to it). It is read from disk at most once
 * per PHP process (under PHP-FPM, once per request that validates a password) into a hash set of
 * about 4.3 MB, and compared case-insensitively. No network call is made, unlike
 * Password::uncompromised(), which asks the Have I Been Pwned API.
 *
 * A missing, unreadable or empty list is an error, never a pass: registration must not silently
 * accept every password because a file went missing from the image.
 */
final class NotCommonPassword implements ValidationRule
{
    /** Relative to resource_path(). */
    public const LIST = 'security/common-passwords.txt';

    /** @var array<string, true>|null lower-cased password => true, cached per process */
    private static ?array $passwords = null;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // The "string" rule reports a value of the wrong type.
        if (! is_string($value)) {
            return;
        }

        if (isset(self::passwords()[mb_strtolower($value, 'UTF-8')])) {
            $fail('This password is too common. Choose a password that is harder to guess.');
        }
    }

    /**
     * The bundled list as a set of lower-cased passwords, read once per process.
     *
     * @return array<string, true>
     *
     * @throws RuntimeException when the list cannot be read or is empty
     */
    public static function passwords(): array
    {
        return self::$passwords ??= self::load(resource_path(self::LIST));
    }

    /**
     * Read a list file: one password per line, LF or CRLF, blank lines ignored.
     *
     * @return array<string, true>
     *
     * @throws RuntimeException when the file cannot be read or holds no passwords
     */
    public static function load(string $path): array
    {
        // Checked first: a failed file_get_contents() would also raise a PHP warning.
        $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;

        if (! is_string($contents)) {
            throw new RuntimeException('The common-password list cannot be read.');
        }

        $passwords = [];

        // Only CR, LF and CRLF end a line: \R would also split inside a UTF-8 character that
        // contains byte 0x85.
        foreach (preg_split('/\r\n|\n|\r/', $contents) ?: [] as $line) {
            if ($line !== '') {
                $passwords[mb_strtolower($line, 'UTF-8')] = true;
            }
        }

        if ($passwords === []) {
            throw new RuntimeException('The common-password list is empty.');
        }

        return $passwords;
    }
}
