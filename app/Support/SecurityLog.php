<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Security event log (NFR-5, NFR-11; design "Error handling" > Logging, ADR-26).
 *
 * Every entry goes to the `security` channel (config/logging.php) at WARNING level, as one JSON
 * line on stderr. An entry holds only:
 *   - event:    one of the EVENTS below (the log message is the same name);
 *   - user_id:  the account the event is about, by ID;
 *   - ip:       the client address ($request->ip(); no proxies are trusted, so the TCP peer);
 *   - route:    the route NAME (a code-defined value, never the requested path);
 *   - method:   the HTTP method;
 *   - reason:   one or more fixed REASONS codes, or null;
 *   - miner_id: only when the caller passes it.
 * The time is the record's own `datetime` (the app timezone is UTC).
 *
 * Nothing from the request body, query string, headers, cookies or session is ever written
 * (NFR-4): callers pass constants and IDs only, and anything else is refused. To add an event or
 * a reason, add a constant or a code here.
 */
final class SecurityLog
{
    public const CHANNEL = 'security';

    // NFR-5. Callers: MinerPolicy (miner.access_denied), the pool-change limiter in
    // AppServiceProvider (pool_change.rate_limited), UpdateProfilePictureRequest::failedValidation()
    // and StoreProfilePicture (upload.rejected).
    public const MINER_ACCESS_DENIED = 'miner.access_denied';

    public const POOL_CHANGE_RATE_LIMITED = 'pool_change.rate_limited';

    public const UPLOAD_REJECTED = 'upload.rejected';

    // NFR-11. Callers: the login and two-factor limiter callbacks (task 5) and the
    // LogAuthenticationEvents listener (task 6).
    public const LOGIN_FAILED = 'auth.login_failed';

    public const LOGIN_LOCKED_OUT = 'auth.login_locked_out';

    public const TWO_FACTOR_FAILED = 'auth.two_factor_failed';

    public const TWO_FACTOR_LOCKED_OUT = 'auth.two_factor_locked_out';

    public const RECOVERY_CODE_USED = 'auth.recovery_code_used';

    public const TWO_FACTOR_ENABLED = 'auth.two_factor_enabled';

    public const TWO_FACTOR_CONFIRMED = 'auth.two_factor_confirmed';

    public const TWO_FACTOR_DISABLED = 'auth.two_factor_disabled';

    public const RECOVERY_CODES_REGENERATED = 'auth.recovery_codes_regenerated';

    // 10.11, ADR-37. Callers: App\Actions\Fortify\ConfirmPassword (a wrong password at the
    // password confirmation, reason invalid_credentials) and the password-confirm limiter in
    // AppServiceProvider (reason too_many_attempts).
    public const PASSWORD_CONFIRM_FAILED = 'auth.password_confirm_failed';

    public const PASSWORD_CONFIRM_LOCKED_OUT = 'auth.password_confirm_locked_out';

    /** @var list<string> */
    public const EVENTS = [
        self::MINER_ACCESS_DENIED,
        self::POOL_CHANGE_RATE_LIMITED,
        self::UPLOAD_REJECTED,
        self::LOGIN_FAILED,
        self::LOGIN_LOCKED_OUT,
        self::TWO_FACTOR_FAILED,
        self::TWO_FACTOR_LOCKED_OUT,
        self::RECOVERY_CODE_USED,
        self::TWO_FACTOR_ENABLED,
        self::TWO_FACTOR_CONFIRMED,
        self::TWO_FACTOR_DISABLED,
        self::RECOVERY_CODES_REGENERATED,
        self::PASSWORD_CONFIRM_FAILED,
        self::PASSWORD_CONFIRM_LOCKED_OUT,
    ];

    /** @var list<string> */
    public const REASONS = [
        // miner.access_denied
        'not_owner',
        // pool_change.rate_limited, auth.login_locked_out, auth.two_factor_locked_out,
        // auth.password_confirm_locked_out, and upload.rejected from the profile-picture limiter
        'too_many_attempts',
        // upload.rejected from StoreProfilePicture / ImageSanitizer; "undecodable" also from the
        // ReadableImageHeader rule
        'type',
        'dimensions',
        'undecodable',
        'encode',
        // upload.rejected for a visible PHP attack (7.11, 7.12, ADR-36): a PHP-executable client
        // file name (the NotPhpFileName rule) or PHP code in the raw bytes (ImageSanitizer)
        'php_extension',
        'php_code',
        // upload.rejected from failed validation: UpdateProfilePictureRequest::REASONS maps each
        // failed rule to one of these codes ("dimensions" and "undecodable" are listed above).
        'required',
        'file',
        'uploaded',
        'image',
        'mimes',
        'mimetypes',
        'extensions',
        'max',
        'size',
        // auth.login_failed, auth.password_confirm_failed
        'invalid_credentials',
        // auth.two_factor_failed
        'invalid_code',
        'invalid_recovery_code',
    ];

    /** The context keys an entry can have, in order. */
    public const CONTEXT_KEYS = ['event', 'user_id', 'ip', 'route', 'method', 'reason', 'miner_id'];

    private const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

    /**
     * Write one security event.
     *
     * @param  string  $event  one of self::EVENTS
     * @param  string|list<string>|null  $reason  one or more codes from self::REASONS
     * @param  int|null  $userId  the account the event is about; defaults to the signed-in user.
     *                            Pass it when nobody is signed in yet but the account exists
     *                            (a failed sign-in of a real account, the pending 2FA user).
     * @param  int|null  $minerId  the miner the event is about, if any
     * @param  Request|null  $request  defaults to the current request
     *
     * @throws InvalidArgumentException when the event or a reason is not a known code. The
     *                                  message never repeats the value, in case a caller passed
     *                                  request data by mistake.
     */
    public static function record(
        string $event,
        string|array|null $reason = null,
        ?int $userId = null,
        ?int $minerId = null,
        ?Request $request = null,
    ): void {
        if (! in_array($event, self::EVENTS, true)) {
            throw new InvalidArgumentException('SecurityLog: unknown event name.');
        }

        $request ??= request();

        $context = [
            'event' => $event,
            'user_id' => $userId ?? self::signedInUserId($request),
            'ip' => $request->ip(),
            'route' => self::routeName($request),
            'method' => self::method($request),
            'reason' => self::reason($reason),
        ];

        if ($minerId !== null) {
            $context['miner_id'] = $minerId;
        }

        Log::channel(self::CHANNEL)->warning($event, $context);
    }

    /**
     * @param  string|list<string>|null  $reason
     */
    private static function reason(string|array|null $reason): ?string
    {
        if ($reason === null) {
            return null;
        }

        $codes = array_values(array_unique((array) $reason));

        if ($codes === []) {
            return null;
        }

        foreach ($codes as $code) {
            if (! is_string($code) || ! in_array($code, self::REASONS, true)) {
                throw new InvalidArgumentException('SecurityLog: unknown reason code.');
            }
        }

        return implode(',', $codes);
    }

    private static function signedInUserId(Request $request): ?int
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;
    }

    /** The route name; for an unnamed route, its URI pattern. Both are defined in code. */
    private static function routeName(Request $request): ?string
    {
        $route = $request->route();

        return $route instanceof Route ? ($route->getName() ?? $route->uri()) : null;
    }

    private static function method(Request $request): string
    {
        $method = strtoupper($request->getMethod());

        return in_array($method, self::METHODS, true) ? $method : 'OTHER';
    }
}
