<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Fortify\Fortify;

/**
 * The 2FA settings page, GET /settings/two-factor (2.1-2.4, 2.11; design "2FA settings page").
 *
 * The page only shows state; every change is a form posting to Fortify's own routes
 * (two-factor.enable, .confirm, .disable, .regenerate-recovery-codes), which carry `auth` and
 * `password.confirm` like this route does (TH17). Three states:
 *   - off:     no secret; an Enable button;
 *   - pending: a secret that no code has confirmed yet; the QR code, the same secret as text and
 *              the confirmation form;
 *   - on:      confirmed; the recovery codes, Regenerate and Disable.
 * The secret is decrypted only in the pending state and the recovery codes only in the on state,
 * for display. The response is never stored by the browser or a cache (Cache-Control: no-store).
 */
final class TwoFactorSettingsController extends Controller
{
    public const STATE_OFF = 'off';

    public const STATE_PENDING = 'pending';

    public const STATE_ON = 'on';

    public function show(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $state = match (true) {
            $user->two_factor_secret === null => self::STATE_OFF,
            $user->two_factor_confirmed_at === null => self::STATE_PENDING,
            default => self::STATE_ON,
        };

        $data = ['state' => $state, 'qrCodeSvg' => null, 'secretGroups' => [], 'recoveryCodes' => []];

        if ($state === self::STATE_PENDING) {
            $data['qrCodeSvg'] = $user->twoFactorQrCodeSvg();
            $data['secretGroups'] = str_split(Fortify::currentEncrypter()->decrypt($user->two_factor_secret), 4);
        }

        if ($state === self::STATE_ON) {
            $data['recoveryCodes'] = array_values(array_filter((array) $user->recoveryCodes(), 'is_string'));
        }

        return response()
            ->view('settings.two-factor', $data)
            ->header('Cache-Control', 'no-store, private');
    }
}
