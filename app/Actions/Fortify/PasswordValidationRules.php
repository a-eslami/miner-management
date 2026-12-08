<?php

namespace App\Actions\Fortify;

use App\Rules\NotCommonPassword;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rules\Password;

trait PasswordValidationRules
{
    /**
     * The password policy (1.3, 1.4, 10.9; ADR-34, ADR-35).
     *
     * Password::default() is Password::min(12), set in AppServiceProvider, the one place that
     * defines it. Password::uncompromised() is deliberately not used: it calls the Have I Been Pwned
     * API, and the application makes no outbound calls. The bundled list is checked instead.
     * No maximum length: Argon2id hashes the whole password (NFR-1 amendment).
     *
     * @return array<int, ValidationRule|Password|string>
     */
    protected function passwordRules(): array
    {
        return ['required', 'string', 'confirmed', Password::default(), new NotCommonPassword];
    }
}
