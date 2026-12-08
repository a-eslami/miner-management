<?php

namespace App\Support;

use InvalidArgumentException;
use Stringable;

/**
 * A valid stratum pool URL in its canonical form (Requirement 5; design "PoolUrl rules", ADR-32,
 * assumption A3).
 *
 * The rules are checked in this order on the raw string, never trimmed (ADR-16), and the first one
 * that fails decides the result:
 *   1. TOO_LONG:           at most 255 bytes (5.5).
 *   2. INVALID_CHARACTERS: no whitespace (Unicode included) or control characters; a string that is
 *                          not valid UTF-8 fails here too (5.5).
 *   3. INVALID_FORMAT:     the whole string is `stratum+tcp` or `stratum+ssl` (any letter case),
 *                          "://", a host, ":", a port of 1-5 digits, and at most one trailing "/".
 *                          Anything else fails: other schemes, a user name or password, any other
 *                          path, a query string, a fragment, a missing port (5.1, 5.3, 5.4).
 *   4. INVALID_HOST:       the host is (5.2)
 *                            - "[...]": an IPv6 address (FILTER_FLAG_IPV6; no zone ID), or
 *                            - digits and dots only: an IPv4 address (FILTER_FLAG_IPV4) with no
 *                              leading zeros, or
 *                            - otherwise an ASCII domain name of 2 or more labels, each 1-63
 *                              letters, digits or hyphens with no hyphen at either end, at most 253
 *                              characters in all, no trailing dot, and a last label that is
 *                              alphabetic or "xn--" punycode.
 *                          So an unbracketed IPv6 address, a bracketed IPv4 address and a Unicode
 *                          host are all refused.
 *   5. INVALID_PORT:       the port is 1-65535, with no leading zero (5.3; a sign never matches 3).
 *
 * The canonical form ($value) is lower(scheme)://lower(host):port, without the trailing "/"; an IPv6
 * host stays in brackets and is only lower-cased. It is what is stored, and two pool URLs are "the
 * same" (4.7) when their canonical forms are equal.
 *
 * Messages never repeat the input: a refused URL may carry a password (user:secret@host).
 */
final class PoolUrl implements Stringable
{
    /** Rule 1: the longest accepted input, in bytes. */
    public const MAX_BYTES = 255;

    /** Rule 2: any whitespace or control character. With /u, \s also matches Unicode spaces. */
    public const FORBIDDEN_CHARACTERS = '/[\s\x00-\x1F\x7F]/u';

    /** Rule 3, verbatim from design.md "PoolUrl rules": groups are scheme, host and port. */
    public const PATTERN = '~\A(stratum\+(?:tcp|ssl))://(\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?):([0-9]{1,5})/?\z~i';

    /** Rule 4: one domain label. */
    private const LABEL = '/\A[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\z/';

    /** Rule 4: the last domain label. */
    private const TOP_LABEL = '/\A(?:[A-Za-z]+|xn--[A-Za-z0-9-]+)\z/i';

    /** Rule 4: the longest domain name, in characters. */
    private const MAX_DOMAIN_LENGTH = 253;

    public const TOO_LONG = 'too_long';

    public const INVALID_CHARACTERS = 'invalid_characters';

    public const INVALID_FORMAT = 'invalid_format';

    public const INVALID_HOST = 'invalid_host';

    public const INVALID_PORT = 'invalid_port';

    /**
     * One message per rule, in rule order. ":attribute" is the field name, as in Laravel's own
     * validation messages.
     *
     * @var array<string, string>
     */
    public const MESSAGES = [
        self::TOO_LONG => 'The :attribute must not be longer than 255 characters.',
        self::INVALID_CHARACTERS => 'The :attribute must not contain spaces, line breaks or other control characters.',
        self::INVALID_FORMAT => 'The :attribute must have the form stratum+tcp://host:port or stratum+ssl://host:port, with no user name, password, path, query or fragment.',
        self::INVALID_HOST => 'The :attribute must have a valid host: a domain name such as pool.example.com, an IPv4 address such as 192.0.2.10, or an IPv6 address in square brackets.',
        self::INVALID_PORT => 'The :attribute must have a port from 1 to 65535, written without a leading zero.',
    ];

    /**
     * @param  string  $value  the canonical form
     * @param  string  $scheme  "stratum+tcp" or "stratum+ssl"
     * @param  string  $host  lower-cased; an IPv6 address keeps its brackets
     * @param  int<1, 65535>  $port
     */
    private function __construct(
        public readonly string $value,
        public readonly string $scheme,
        public readonly string $host,
        public readonly int $port,
    ) {}

    /**
     * Parse a pool URL.
     *
     * @throws InvalidArgumentException when it breaks a rule; the message names the rule, never the
     *                                  input
     */
    public static function parse(mixed $input): self
    {
        $result = self::analyse($input);

        if (is_string($result)) {
            throw new InvalidArgumentException(str_replace(':attribute', 'pool URL', self::MESSAGES[$result]));
        }

        return $result;
    }

    /** Parse a pool URL, or null when it breaks a rule. */
    public static function tryParse(mixed $input): ?self
    {
        $result = self::analyse($input);

        return $result instanceof self ? $result : null;
    }

    /**
     * The first rule the input breaks (one of the MESSAGES keys), or null when it is a valid pool
     * URL. A value that is not a string breaks rule 3: it cannot have the required form.
     */
    public static function failure(mixed $input): ?string
    {
        $result = self::analyse($input);

        return is_string($result) ? $result : null;
    }

    public function __toString(): string
    {
        return $this->value;
    }

    /**
     * @return self|string the parsed URL, or the code of the first rule it breaks
     */
    private static function analyse(mixed $input): self|string
    {
        if (! is_string($input)) {
            return self::INVALID_FORMAT;
        }

        // Rule 1.
        if (strlen($input) > self::MAX_BYTES) {
            return self::TOO_LONG;
        }

        // Rule 2. preg_match() returns false for a string that is not valid UTF-8.
        if (preg_match(self::FORBIDDEN_CHARACTERS, $input) !== 0) {
            return self::INVALID_CHARACTERS;
        }

        // Rule 3.
        if (preg_match(self::PATTERN, $input, $parts) !== 1) {
            return self::INVALID_FORMAT;
        }

        [, $scheme, $host, $port] = $parts;

        // Rule 4.
        if (! self::isValidHost($host)) {
            return self::INVALID_HOST;
        }

        // Rule 5. The pattern allows only 1-5 digits, so there is no sign and no overflow.
        $number = (int) $port;

        if ($port[0] === '0' || $number < 1 || $number > 65535) {
            return self::INVALID_PORT;
        }

        $scheme = strtolower($scheme);
        $host = strtolower($host);

        return new self($scheme.'://'.$host.':'.$number, $scheme, $host, $number);
    }

    /** Rule 4, on the host as rule 3 captured it (ASCII only, no ":" outside brackets). */
    private static function isValidHost(string $host): bool
    {
        if (str_starts_with($host, '[')) {
            return filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        if (preg_match('/\A[0-9.]+\z/', $host) === 1) {
            // FILTER_VALIDATE_IP also refuses leading zeros; checked here too, as the design says.
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
                && preg_match('/(?:\A|\.)0[0-9]/', $host) !== 1;
        }

        if (strlen($host) > self::MAX_DOMAIN_LENGTH || str_ends_with($host, '.')) {
            return false;
        }

        $labels = explode('.', $host);

        if (count($labels) < 2) {
            return false;
        }

        foreach ($labels as $label) {
            if (preg_match(self::LABEL, $label) !== 1) {
                return false;
            }
        }

        return preg_match(self::TOP_LABEL, $labels[array_key_last($labels)]) === 1;
    }
}
