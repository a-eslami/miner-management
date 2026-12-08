<?php

namespace App\Http\Requests;

use App\Rules\PlainText;
use App\Rules\StratumPoolUrl;
use App\Support\PoolUrl;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Adding a miner (3.1-3.6, 10.10; design "API contracts" > miners.store).
 *
 * The route is behind `auth`, so every request here has a signed-in user. Only the four fields
 * below are read; anything else in the request, such as user_id or id, is ignored (3.2, TH02).
 *
 * TrimStrings trims `name` and `ip_address` before validation, so a name of spaces only is empty.
 * It does not trim `pool_url` or `worker_name` (bootstrap/app.php, ADR-16): they are validated
 * exactly as sent, so leading or trailing spaces are refused.
 */
final class StoreMinerRequest extends FormRequest
{
    /** 3.6: letters, digits, dot, underscore and hyphen only; \z, so no trailing line break. */
    public const WORKER_NAME_PATTERN = '/\A[A-Za-z0-9._-]+\z/';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<ValidationRule|string>>
     */
    public function rules(): array
    {
        return [
            // 3.3, 10.10
            'name' => ['required', 'string', 'max:100', new PlainText],
            // 3.4: an IPv4 or IPv6 address (FILTER_VALIDATE_IP; no zone ID). 45 characters fit
            // the longest IPv6 form, so the column can hold every accepted value.
            'ip_address' => ['required', 'string', 'ip'],
            // 3.5, 5.1-5.6: StratumPoolUrl is not implicit, so "required" handles an empty value.
            'pool_url' => ['required', 'string', new StratumPoolUrl],
            // 3.6
            'worker_name' => ['required', 'string', 'max:64', 'regex:'.self::WORKER_NAME_PATTERN],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'ip_address' => 'IP address',
            'pool_url' => 'pool URL',
            'worker_name' => 'worker name',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ip_address.ip' => 'The :attribute must be a valid IPv4 or IPv6 address.',
            'worker_name.regex' => 'The :attribute may only contain letters, digits, dots, underscores and hyphens.',
        ];
    }

    /**
     * The new miner's attributes: exactly the four validated fields, with the pool URL in its
     * canonical form. The owner is never among them; the controller creates the miner through the
     * signed-in user's relation.
     *
     * @return array{name: string, ip_address: string, pool_url: string, worker_name: string}
     */
    public function minerAttributes(): array
    {
        $validated = $this->validated();

        return [
            'name' => $validated['name'],
            'ip_address' => $validated['ip_address'],
            'pool_url' => PoolUrl::parse($validated['pool_url'])->value,
            'worker_name' => $validated['worker_name'],
        ];
    }
}
