<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses text that could hide or reorder what other people see (10.10): user names and miner
 * names.
 *
 * Refused:
 *   - Unicode control characters (general category Cc: U+0000-U+001F and U+007F-U+009F), which
 *     includes tabs and line breaks;
 *   - bidirectional formatting characters: U+061C ARABIC LETTER MARK, U+200E LEFT-TO-RIGHT MARK,
 *     U+200F RIGHT-TO-LEFT MARK, U+202A-U+202E (embeddings and overrides) and U+2066-U+2069
 *     (isolates);
 *   - a value that is not valid UTF-8, because it cannot be checked.
 *
 * Values that are not strings are left to the "string" rule.
 */
final class PlainText implements ValidationRule
{
    public const PATTERN = '/[\p{Cc}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        // 1: a refused character was found; false: the value is not valid UTF-8.
        if (preg_match(self::PATTERN, $value) !== 0) {
            $fail('The :attribute must not contain control characters or text direction characters.');
        }
    }
}
