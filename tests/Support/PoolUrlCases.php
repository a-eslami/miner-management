<?php

namespace Tests\Support;

/**
 * Pool URL cases from requirements.md Requirement 5 and design.md "PoolUrl rules" (ADR-32, A3,
 * TS9 items 3-5). Plain values only, so they can feed static data providers before the app boots:
 *
 *     #[DataProviderExternal(PoolUrlCases::class, 'valid')]
 *     public function test_5_1_accepts_valid_pool_urls(string $input, string $canonical, string $source): void
 *
 * Dataset keys are printable labels, never the raw URL, because some inputs hold control bytes.
 * Hosts use reserved names only: example.com, the .example TLD, the IANA IDN test TLD xn--zckzah,
 * and documentation addresses (RFC 5737, RFC 3849).
 */
final class PoolUrlCases
{
    /** The design's limit: at most 255 bytes (5.5). */
    public const MAX_LENGTH = 255;

    /**
     * Accepted URLs: [input, canonical form (A3: lower(scheme)://lower(host):port, no lone "/"), source].
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function valid(): array
    {
        return [
            'R5 example: domain host' => ['stratum+tcp://pool.example.com:3333', 'stratum+tcp://pool.example.com:3333', 'requirements 5 examples'],
            'R5 example: bracketed IPv6 host' => ['stratum+ssl://[2001:db8::1]:443', 'stratum+ssl://[2001:db8::1]:443', 'requirements 5 examples'],
            'scheme in upper case is stored in lower case' => ['STRATUM+TCP://pool.example.com:3333', 'stratum+tcp://pool.example.com:3333', '5.1'],
            'mixed-case scheme and host' => ['Stratum+Ssl://Pool.Example.COM:443', 'stratum+ssl://pool.example.com:443', '5.1, A3'],
            'lone trailing slash is dropped' => ['stratum+tcp://pool.example.com:3333/', 'stratum+tcp://pool.example.com:3333', '5.4, A3'],
            'IPv4 host' => ['stratum+tcp://192.0.2.10:3333', 'stratum+tcp://192.0.2.10:3333', '5.2'],
            'IPv4 host, last octet 255' => ['stratum+tcp://203.0.113.255:3333', 'stratum+tcp://203.0.113.255:3333', '5.2'],
            'IPv6 host in upper case is lower-cased' => ['stratum+ssl://[2001:DB8::1]:443', 'stratum+ssl://[2001:db8::1]:443', '5.2, A3'],
            'two-label domain' => ['stratum+tcp://example.com:3333', 'stratum+tcp://example.com:3333', 'ADR-32'],
            'alphabetic TLD other than com' => ['stratum+tcp://pool.example:3333', 'stratum+tcp://pool.example:3333', 'ADR-32'],
            'hyphen inside a label' => ['stratum+tcp://eu-west-1.pool.example.com:3333', 'stratum+tcp://eu-west-1.pool.example.com:3333', 'ADR-32'],
            'label starting with a digit' => ['stratum+tcp://3pool.example.com:3333', 'stratum+tcp://3pool.example.com:3333', 'ADR-32'],
            'punycode label' => ['stratum+tcp://xn--bcher-kva.example.com:3333', 'stratum+tcp://xn--bcher-kva.example.com:3333', 'ADR-32'],
            'punycode TLD' => ['stratum+tcp://pool.example.xn--zckzah:3333', 'stratum+tcp://pool.example.xn--zckzah:3333', 'ADR-32'],
            'label of 63 characters' => [self::withLabel(63), self::withLabel(63), 'ADR-32'],
            'lowest port 1' => ['stratum+tcp://pool.example.com:1', 'stratum+tcp://pool.example.com:1', '5.3'],
            'highest port 65535' => ['stratum+tcp://pool.example.com:65535', 'stratum+tcp://pool.example.com:65535', '5.3'],
            'exactly 255 characters' => [self::ofLength(255), self::ofLength(255), '5.5'],
        ];
    }

    /**
     * Rejected URLs: [input, criterion, source].
     *
     * The criterion is the one that the rule refusing the row belongs to (design "PoolUrl rules",
     * first failure wins; App\Support\PoolUrl::failure()): rules 1 and 2 are 5.5; rule 3, the
     * anchored form, is 5.1, 5.3 or 5.4 by the part it rejects, and 5.1 for a host it cannot
     * capture; rule 4, the host, is 5.2; rule 5, the port, is 5.3. The source is where the case
     * comes from. Tests\Unit\Support\PoolUrlCasesTest checks every label against the rule.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function invalid(): array
    {
        return [
            // 5.1 scheme
            'R5 example: http scheme' => ['http://pool.example.com:3333', '5.1', 'requirements 5 examples'],
            'R5 example: stratum+udp scheme' => ['stratum+udp://pool.example.com:3333', '5.1', 'requirements 5 examples'],
            'R5 example: javascript URL' => ['javascript:alert(1)', '5.1', 'requirements 5 examples'],
            'stratum without transport' => ['stratum://pool.example.com:3333', '5.1', '5.1'],
            'stratum+tcps scheme' => ['stratum+tcps://pool.example.com:3333', '5.1', '5.1'],
            'no scheme' => ['pool.example.com:3333', '5.1', '5.1'],
            'scheme-relative URL' => ['//pool.example.com:3333', '5.1', '5.1'],
            'scheme without slashes, so no host' => ['stratum+tcp:pool.example.com:3333', '5.1', 'PoolUrl rule 3'],
            'empty string' => ['', '5.1', 'PoolUrl rule 3'],

            // Host. 5.2 where rule 4 refuses the host; 5.1 where rule 3's pattern cannot capture
            // it (no host, characters or a form the pattern does not allow), so rule 4 never runs.
            'no host' => ['stratum+tcp://:3333', '5.1', '5.2'],
            'single-label host' => ['stratum+tcp://localhost:3333', '5.2', 'ADR-32'],
            'trailing dot' => ['stratum+tcp://pool.example.com.:3333', '5.1', 'ADR-32'],
            'empty label' => ['stratum+tcp://pool..example.com:3333', '5.2', 'ADR-32'],
            'label starting with a hyphen' => ['stratum+tcp://-pool.example.com:3333', '5.1', 'ADR-32'],
            'label ending with a hyphen' => ['stratum+tcp://pool-.example.com:3333', '5.2', 'ADR-32'],
            'label of 64 characters' => [self::withLabel(64), '5.2', 'ADR-32'],
            'numeric TLD' => ['stratum+tcp://pool.example.123:3333', '5.2', 'ADR-32'],
            'underscore in host' => ['stratum+tcp://pool_1.example.com:3333', '5.1', 'ADR-32'],
            'Unicode host' => ["stratum+tcp://p\u{00F6}\u{00F6}l.example.com:3333", '5.1', 'ADR-32, A3'],
            'zero-width space in host' => ["stratum+tcp://pool\u{200B}.example.com:3333", '5.1', 'ADR-32'],
            'percent-encoded host' => ['stratum+tcp://pool%2Eexample.com:3333', '5.1', 'TH31'],
            'IPv4 with a leading zero' => ['stratum+tcp://192.0.2.010:3333', '5.2', 'ADR-32'],
            'IPv4 octet over 255' => ['stratum+tcp://192.0.2.256:3333', '5.2', '5.2'],
            'IPv4 with three octets' => ['stratum+tcp://192.0.2:3333', '5.2', '5.2'],
            'unbracketed IPv6' => ['stratum+tcp://2001:db8::1:3333', '5.1', '5.2, ADR-32'],
            'bracketed IPv4' => ['stratum+tcp://[192.0.2.10]:3333', '5.2', 'ADR-32'],
            'IPv6 with a zone ID' => ['stratum+tcp://[2001:db8::1%25eth0]:3333', '5.1', 'PoolUrl rule 3'],
            'bracketed non-address' => ['stratum+tcp://[2001:db8::g]:3333', '5.1', 'PoolUrl rule 3'],

            // 5.3 port
            'R5 example: no port' => ['stratum+tcp://pool.example.com', '5.3', 'requirements 5 examples'],
            'empty port' => ['stratum+tcp://pool.example.com:', '5.3', '5.3'],
            'port 0' => ['stratum+tcp://pool.example.com:0', '5.3', '5.3'],
            'port 65536' => ['stratum+tcp://pool.example.com:65536', '5.3', '5.3'],
            'port 99999' => ['stratum+tcp://pool.example.com:99999', '5.3', '5.3'],
            'six-digit port' => ['stratum+tcp://pool.example.com:123456', '5.3', '5.3'],
            'port with a leading zero' => ['stratum+tcp://pool.example.com:03333', '5.3', 'TS9 item 4'],
            'port with a plus sign' => ['stratum+tcp://pool.example.com:+3333', '5.3', 'TS9 item 4'],
            'negative port' => ['stratum+tcp://pool.example.com:-1', '5.3', '5.3'],
            'port with a letter' => ['stratum+tcp://pool.example.com:33a3', '5.3', '5.3'],

            // 5.4 user info, path, query, fragment
            'R5 example: user and password' => ['stratum+tcp://user:secret@pool.example.com:3333', '5.4', 'requirements 5 examples'],
            'user name only' => ['stratum+tcp://user@pool.example.com:3333', '5.4', '5.4'],
            'user info that looks like a host' => ['stratum+tcp://pool.example.com@evil.example.net:3333', '5.4', 'TH31'],
            'path' => ['stratum+tcp://pool.example.com:3333/path', '5.4', '5.4'],
            'double slash path' => ['stratum+tcp://pool.example.com:3333//', '5.4', '5.4'],
            'query string' => ['stratum+tcp://pool.example.com:3333?x=1', '5.4', '5.4'],
            'empty query string' => ['stratum+tcp://pool.example.com:3333/?', '5.4', '5.4'],
            'fragment' => ['stratum+tcp://pool.example.com:3333#frag', '5.4', '5.4'],

            // 5.5 whitespace, control characters, length
            'leading space' => [' stratum+tcp://pool.example.com:3333', '5.5', 'TS9 item 5, ADR-16'],
            'trailing space' => ['stratum+tcp://pool.example.com:3333 ', '5.5', 'TS9 item 5, ADR-16'],
            'trailing newline' => ["stratum+tcp://pool.example.com:3333\n", '5.5', 'TS9 item 7 (\z anchoring)'],
            'inner space' => ['stratum+tcp://pool.exa mple.com:3333', '5.5', '5.5'],
            'tab' => ["stratum+tcp://pool.example.com:3333\t", '5.5', '5.5'],
            'NUL byte' => ["stratum+tcp://pool.example.com\0:3333", '5.5', '5.5'],
            'DEL character' => ["stratum+tcp://pool.example.com:3333\x7F", '5.5', '5.5'],
            'carriage return' => ["stratum+tcp://pool.example.com:3333\r", '5.5', '5.5'],
            'no-break space' => ["stratum+tcp://pool.example.com:3333\u{00A0}", '5.5', 'TS9 item 5'],
            'line separator' => ["stratum+tcp://pool.example.com:3333\u{2028}", '5.5', 'TS9 item 5'],
            'invalid UTF-8' => ["stratum+tcp://pool.example.com:3333\xFF", '5.5', 'PoolUrl rule 2'],
            '256 characters' => [self::ofLength(256), '5.5', '5.5'],
        ];
    }

    /**
     * Rejected cases for one criterion.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function invalidFor(string $criterion): array
    {
        return array_filter(self::invalid(), static fn (array $case): bool => $case[1] === $criterion);
    }

    /**
     * The two valid and five invalid examples printed under Requirement 5.
     *
     * @return array{valid: list<string>, invalid: list<string>}
     */
    public static function requirementExamples(): array
    {
        return [
            'valid' => ['stratum+tcp://pool.example.com:3333', 'stratum+ssl://[2001:db8::1]:443'],
            'invalid' => [
                'http://pool.example.com:3333',
                'stratum+udp://pool.example.com:3333',
                'stratum+tcp://pool.example.com',
                'stratum+tcp://user:secret@pool.example.com:3333',
                'javascript:alert(1)',
            ],
        ];
    }

    /** A valid URL of exactly $length characters (224 <= $length <= 286): only the length varies. */
    public static function ofLength(int $length): string
    {
        // "stratum+tcp://" (14) + host + ":3333" (5); host = a{63}.b{63}.c{63}.d{n}.example.com
        $n = $length - 14 - 5 - (3 * 64) - 12;

        return 'stratum+tcp://'.str_repeat('a', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'
            .str_repeat('d', $n).'.example.com:3333';
    }

    /** A URL whose first label has $length characters. */
    public static function withLabel(int $length): string
    {
        return 'stratum+tcp://'.str_repeat('a', $length).'.example.com:3333';
    }
}
