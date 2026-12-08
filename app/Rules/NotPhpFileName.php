<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * Layer 0 of the upload (7.11, ADR-36): refuse a file whose client file name ends in a
 * PHP-executable extension, in any letter case, even when its content is a valid image.
 *
 * The name is never used for anything else: it can only cause a rejection, never an acceptance
 * (7.2), and the stored file gets a random server-generated name (7.6). Laravel's own mimes rule
 * also refuses most of these extensions (ValidatesAttributes::shouldBlockPhpUpload), but not
 * ".php6"; this rule is the explicit, complete check.
 *
 * Two forms of the name are checked, so the obvious disguises are caught as well:
 *   - with trailing dots and spaces removed ("shell.php." and "shell.php " are still .php);
 *   - cut at the first NUL byte ("shell.php\0.jpg" is "shell.php" to anything written in C).
 */
final class NotPhpFileName implements ValidationRule
{
    public const MESSAGE = 'Files with a PHP file extension are not accepted.';

    /** .php, .php3 to .php8, .phtml and .phar, at the very end of the name, any letter case. */
    public const PATTERN = '/\.(?:php[3-8]?|phtml|phar)\z/i';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Not a file: the `file` rule reports that.
        if (! $value instanceof UploadedFile) {
            return;
        }

        if (self::isPhpFileName($value->getClientOriginalName())) {
            $fail(self::MESSAGE);
        }
    }

    public static function isPhpFileName(string $name): bool
    {
        foreach ([$name, explode("\0", $name, 2)[0]] as $candidate) {
            if (preg_match(self::PATTERN, rtrim($candidate, ". \t\n\r\v")) === 1) {
                return true;
            }
        }

        return false;
    }
}
