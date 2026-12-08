<?php

namespace App\Http\Requests;

use App\Rules\StratumPoolUrl;
use App\Support\PoolUrl;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Changing a miner's pool URL (4.5, 4.6, 5.6; design "API contracts" > miners.pool-url.update).
 *
 * Only `pool_url` is validated and read. Anything else in the request (name, ip_address,
 * worker_name, user_id, miner_id, ...) is ignored: the Action writes the pool URL alone (4.5,
 * TH02). The same StratumPoolUrl rule as adding a miner (5.6). TrimStrings does not trim
 * `pool_url` (ADR-16), so leading or trailing spaces are refused.
 */
final class UpdateMinerPoolUrlRequest extends FormRequest
{
    /**
     * MinerPolicy::update already ran as the can:update,miner route middleware, before validation:
     * another user's miner never gets here (4.3).
     */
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
            // StratumPoolUrl is not implicit, so "required" handles an empty value.
            'pool_url' => ['required', 'string', new StratumPoolUrl],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'pool_url' => 'pool URL',
        ];
    }

    /** The validated new pool URL; its ->value is the canonical form that is stored. */
    public function poolUrl(): PoolUrl
    {
        return PoolUrl::parse($this->validated('pool_url'));
    }
}
