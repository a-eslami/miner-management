<?php

namespace App\Rules;

use App\Support\PoolUrl;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The pool URL rules of Requirement 5 as a validation rule. It is the only check on a pool URL, and
 * both adding a miner and changing its pool URL use it (5.6).
 *
 * The rules themselves, their order and their messages live in App\Support\PoolUrl; the field gets
 * the message of the first rule the value breaks. The message never repeats the value, which may
 * hold a password.
 *
 * Like every rule that is not implicit, it is skipped for a missing value and for a string that is
 * empty or only whitespace, so the field also needs "required". A value that is not a string fails.
 * Store PoolUrl::parse($value)->value, the canonical form, never the raw input.
 */
final class StratumPoolUrl implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $failure = PoolUrl::failure($value);

        if ($failure !== null) {
            $fail(PoolUrl::MESSAGES[$failure]);
        }
    }
}
