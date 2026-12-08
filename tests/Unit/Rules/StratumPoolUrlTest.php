<?php

namespace Tests\Unit\Rules;

use App\Rules\StratumPoolUrl;
use App\Support\PoolUrl;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\PoolUrlCases;

/**
 * Requirements 5.1-5.5: the StratumPoolUrl rule and App\Support\PoolUrl, called directly with no
 * application (task 13a; design "Traceability table" rows 5.1-5.5, "PoolUrl rules", ADR-16, ADR-32,
 * TS9 items 3-5).
 *
 * Every case states the rule that must refuse it (design "PoolUrl rules", first failure wins) or
 * that it is accepted. A refusal is checked four ways: PoolUrl::failure() names the rule,
 * tryParse() gives null, parse() throws without repeating the input, and the rule gives exactly that
 * rule's message. An acceptance is checked for its stored (canonical) form. Each criterion selects
 * its own cases by dataset key, because a PoolUrlCases criterion label names the rule that refuses
 * a case, which for a malformed host is the format rule (5.1), not 5.2.
 */
final class StratumPoolUrlTest extends TestCase
{
    /**
     * Rows are [input, the rule that refuses it or null when accepted, the canonical form].
     *
     * @return array<string, array{0: string, 1: ?string, 2?: string}>
     */
    public static function schemes(): array
    {
        return [
            'stratum+tcp, lower case' => ['stratum+tcp://pool.example.com:3333', null, 'stratum+tcp://pool.example.com:3333'],
            'stratum+ssl, lower case' => ['stratum+ssl://pool.example.com:443', null, 'stratum+ssl://pool.example.com:443'],
            'STRATUM+TCP, upper case' => ['STRATUM+TCP://pool.example.com:3333', null, 'stratum+tcp://pool.example.com:3333'],
            'STRATUM+SSL, upper case' => ['STRATUM+SSL://pool.example.com:443', null, 'stratum+ssl://pool.example.com:443'],
            'Stratum+Tcp, mixed case' => ['Stratum+Tcp://pool.example.com:3333', null, 'stratum+tcp://pool.example.com:3333'],
            'sTrAtUm+sSl, mixed case' => ['sTrAtUm+sSl://pool.example.com:443', null, 'stratum+ssl://pool.example.com:443'],
            ...self::pick(PoolUrl::INVALID_FORMAT, [
                'R5 example: http scheme',
                'R5 example: stratum+udp scheme',
                'R5 example: javascript URL',
                'stratum without transport',
                'stratum+tcps scheme',
                'no scheme',
                'scheme-relative URL',
                'scheme without slashes, so no host',
                'empty string',
            ]),
            'https scheme' => ['https://pool.example.com:3333', PoolUrl::INVALID_FORMAT],
            'tcp scheme' => ['tcp://pool.example.com:3333', PoolUrl::INVALID_FORMAT],
            'stratum+udp in upper case' => ['STRATUM+UDP://pool.example.com:3333', PoolUrl::INVALID_FORMAT],
            'stratum+tls scheme' => ['stratum+tls://pool.example.com:3333', PoolUrl::INVALID_FORMAT],
            'stratum2+tcp scheme' => ['stratum2+tcp://pool.example.com:3333', PoolUrl::INVALID_FORMAT],
            'prefix before the scheme' => ['xstratum+tcp://pool.example.com:3333', PoolUrl::INVALID_FORMAT],
            'two transports' => ['stratum+tcp+ssl://pool.example.com:3333', PoolUrl::INVALID_FORMAT],
            'percent-encoded plus sign' => ['stratum%2Btcp://pool.example.com:3333', PoolUrl::INVALID_FORMAT],
            'one slash after the scheme' => ['stratum+tcp:/pool.example.com:3333', PoolUrl::INVALID_FORMAT],
            'three slashes after the scheme' => ['stratum+tcp:///pool.example.com:3333', PoolUrl::INVALID_FORMAT],
            'scheme only' => ['stratum+tcp://', PoolUrl::INVALID_FORMAT],
            'second URL after a valid one' => ['stratum+tcp://pool.example.com:3333http://pool.example.com:3333', PoolUrl::INVALID_FORMAT],
        ];
    }

    #[DataProvider('schemes')]
    #[Group('req-5.1')]
    public function test_5_1_accepts_only_stratum_tcp_and_ssl_any_case(string $input, ?string $rule, ?string $canonical = null): void
    {
        $this->assertVerdict($input, $rule, $canonical);

        if ($rule === null) {
            $this->assertContains(PoolUrl::parse($input)->scheme, ['stratum+tcp', 'stratum+ssl'], 'The scheme is kept in lower case.');
        }
    }

    /** @return array<string, array{0: string, 1: ?string, 2?: string}> */
    public static function hosts(): array
    {
        return [
            'domain' => ['stratum+tcp://pool.example.com:3333', null, 'stratum+tcp://pool.example.com:3333'],
            'two-label domain' => ['stratum+tcp://example.com:3333', null, 'stratum+tcp://example.com:3333'],
            'domain in upper case' => ['stratum+tcp://POOL.EXAMPLE.COM:3333', null, 'stratum+tcp://pool.example.com:3333'],
            'punycode labels' => ['stratum+tcp://xn--bcher-kva.example.xn--zckzah:3333', null, 'stratum+tcp://xn--bcher-kva.example.xn--zckzah:3333'],
            'label of 63 characters' => [PoolUrlCases::withLabel(63), null, PoolUrlCases::withLabel(63)],
            'IPv4' => ['stratum+tcp://192.0.2.10:3333', null, 'stratum+tcp://192.0.2.10:3333'],
            'IPv4 with a zero octet' => ['stratum+tcp://192.0.2.0:3333', null, 'stratum+tcp://192.0.2.0:3333'],
            'IPv4 with octet 255' => ['stratum+tcp://203.0.113.255:3333', null, 'stratum+tcp://203.0.113.255:3333'],
            'bracketed IPv6' => ['stratum+ssl://[2001:db8::1]:443', null, 'stratum+ssl://[2001:db8::1]:443'],
            'bracketed IPv6 in upper case' => ['stratum+ssl://[2001:DB8::ABCD]:443', null, 'stratum+ssl://[2001:db8::abcd]:443'],
            'bracketed IPv6, full form' => ['stratum+ssl://[2001:db8:0:0:0:0:0:1]:443', null, 'stratum+ssl://[2001:db8:0:0:0:0:0:1]:443'],

            // Missing host, and hosts the anchored form (rule 3) cannot hold.
            ...self::pick(PoolUrl::INVALID_FORMAT, [
                'no host',
                'scheme without slashes, so no host',
                'trailing dot',
                'label starting with a hyphen',
                'underscore in host',
                'Unicode host',
                'zero-width space in host',
                'percent-encoded host',
                'unbracketed IPv6',
                'IPv6 with a zone ID',
                'bracketed non-address',
            ]),
            'empty brackets' => ['stratum+tcp://[]:3333', PoolUrl::INVALID_FORMAT],
            'bracketed domain' => ['stratum+tcp://[pool.example.com]:3333', PoolUrl::INVALID_FORMAT],
            'unbracketed IPv6 without a port' => ['stratum+tcp://2001:db8::1', PoolUrl::INVALID_FORMAT],
            'Cyrillic look-alike letters' => ["stratum+tcp://p\u{043E}\u{043E}l.example.com:3333", PoolUrl::INVALID_FORMAT],
            'full-width dot' => ["stratum+tcp://pool\u{FF0E}example.com:3333", PoolUrl::INVALID_FORMAT],
            'Unicode TLD' => ["stratum+tcp://pool.example.\u{30C6}\u{30B9}\u{30C8}:3333", PoolUrl::INVALID_FORMAT],

            // Hosts of the right shape that are not a domain name, an IPv4 address or an IPv6 address (rule 4).
            ...self::pick(PoolUrl::INVALID_HOST, [
                'single-label host',
                'empty label',
                'label ending with a hyphen',
                'label of 64 characters',
                'numeric TLD',
                'IPv4 with a leading zero',
                'IPv4 octet over 255',
                'IPv4 with three octets',
                'bracketed IPv4',
            ]),
            'IPv4 with a leading zero in the first octet' => ['stratum+tcp://0192.0.2.10:3333', PoolUrl::INVALID_HOST],
            'IPv4 with a padded octet' => ['stratum+tcp://192.000.2.10:3333', PoolUrl::INVALID_HOST],
            'IPv4 with five octets' => ['stratum+tcp://192.0.2.10.1:3333', PoolUrl::INVALID_HOST],
            'IPv4 with an empty octet' => ['stratum+tcp://192.0..10:3333', PoolUrl::INVALID_HOST],
            'TLD with a hyphen' => ['stratum+tcp://pool.example.c-m:3333', PoolUrl::INVALID_HOST],
            'TLD with a digit' => ['stratum+tcp://pool.example.c0m:3333', PoolUrl::INVALID_HOST],
            'bracketed IPv6 with two double colons' => ['stratum+tcp://[2001:db8::1::2]:3333', PoolUrl::INVALID_HOST],
            'bracketed IPv6 with too many groups' => ['stratum+tcp://[2001:db8:0:0:0:0:0:0:1]:3333', PoolUrl::INVALID_HOST],
            'bracketed lone colon' => ['stratum+tcp://[:]:3333', PoolUrl::INVALID_HOST],
        ];
    }

    #[DataProvider('hosts')]
    #[Group('req-5.2')]
    public function test_5_2_rejects_missing_or_invalid_host(string $input, ?string $rule, ?string $canonical = null): void
    {
        $this->assertVerdict($input, $rule, $canonical);
    }

    /** @return array<string, array{0: string, 1: ?string, 2?: string}> */
    public static function ports(): array
    {
        return [
            'lowest port 1' => ['stratum+tcp://pool.example.com:1', null, 'stratum+tcp://pool.example.com:1'],
            'port 10' => ['stratum+tcp://pool.example.com:10', null, 'stratum+tcp://pool.example.com:10'],
            'port 3333' => ['stratum+tcp://pool.example.com:3333', null, 'stratum+tcp://pool.example.com:3333'],
            'highest port 65535' => ['stratum+tcp://pool.example.com:65535', null, 'stratum+tcp://pool.example.com:65535'],
            'highest port, IPv6 host' => ['stratum+ssl://[2001:db8::1]:65535', null, 'stratum+ssl://[2001:db8::1]:65535'],

            ...self::pick(PoolUrl::INVALID_FORMAT, [
                'R5 example: no port',
                'empty port',
                'six-digit port',
                'port with a plus sign',
                'negative port',
                'port with a letter',
            ]),
            'no port after an IPv6 host' => ['stratum+ssl://[2001:db8::1]', PoolUrl::INVALID_FORMAT],
            'no port, trailing slash' => ['stratum+tcp://pool.example.com/', PoolUrl::INVALID_FORMAT],
            'decimal port' => ['stratum+tcp://pool.example.com:33.3', PoolUrl::INVALID_FORMAT],
            'hexadecimal port' => ['stratum+tcp://pool.example.com:0x10', PoolUrl::INVALID_FORMAT],
            'two ports' => ['stratum+tcp://pool.example.com:3333:4444', PoolUrl::INVALID_FORMAT],
            'Arabic-Indic digits' => ["stratum+tcp://pool.example.com:\u{0663}\u{0663}", PoolUrl::INVALID_FORMAT],
            'full-width digits' => ["stratum+tcp://pool.example.com:\u{FF13}\u{FF13}", PoolUrl::INVALID_FORMAT],

            ...self::pick(PoolUrl::INVALID_PORT, [
                'port 0',
                'port 65536',
                'port 99999',
                'port with a leading zero',
            ]),
            'port 00000' => ['stratum+tcp://pool.example.com:00000', PoolUrl::INVALID_PORT],
            'port 01' => ['stratum+tcp://pool.example.com:01', PoolUrl::INVALID_PORT],
            'port 06553' => ['stratum+tcp://pool.example.com:06553', PoolUrl::INVALID_PORT],
            'port 65536 after an IPv6 host' => ['stratum+ssl://[2001:db8::1]:65536', PoolUrl::INVALID_PORT],
        ];
    }

    #[DataProvider('ports')]
    #[Group('req-5.3')]
    public function test_5_3_rejects_missing_or_out_of_range_port(string $input, ?string $rule, ?string $canonical = null): void
    {
        $this->assertVerdict($input, $rule, $canonical);

        if ($rule === null) {
            $port = PoolUrl::parse($input)->port;
            $this->assertGreaterThanOrEqual(1, $port);
            $this->assertLessThanOrEqual(65535, $port);
        }
    }

    /** @return array<string, array{0: string, 1: ?string, 2?: string}> */
    public static function extras(): array
    {
        return [
            'no path' => ['stratum+tcp://pool.example.com:3333', null, 'stratum+tcp://pool.example.com:3333'],
            'path "/" only, dropped' => ['stratum+tcp://pool.example.com:3333/', null, 'stratum+tcp://pool.example.com:3333'],
            'path "/" only after an IPv6 host' => ['stratum+ssl://[2001:db8::1]:443/', null, 'stratum+ssl://[2001:db8::1]:443'],

            ...self::pick(PoolUrl::INVALID_FORMAT, [
                'R5 example: user and password',
                'user name only',
                'user info that looks like a host',
                'path',
                'double slash path',
                'query string',
                'empty query string',
                'fragment',
            ]),
            'empty user info' => ['stratum+tcp://@pool.example.com:3333', PoolUrl::INVALID_FORMAT],
            'password only' => ['stratum+tcp://:secret@pool.example.com:3333', PoolUrl::INVALID_FORMAT],
            'user info before an IPv6 host' => ['stratum+ssl://user:secret@[2001:db8::1]:443', PoolUrl::INVALID_FORMAT],
            'percent-encoded at sign' => ['stratum+tcp://user%40pool.example.com:3333', PoolUrl::INVALID_FORMAT],
            'path with a trailing slash' => ['stratum+tcp://pool.example.com:3333/path/', PoolUrl::INVALID_FORMAT],
            'path of a dot' => ['stratum+tcp://pool.example.com:3333/.', PoolUrl::INVALID_FORMAT],
            'percent-encoded slash' => ['stratum+tcp://pool.example.com:3333%2F', PoolUrl::INVALID_FORMAT],
            'backslash path' => ['stratum+tcp://pool.example.com:3333\\', PoolUrl::INVALID_FORMAT],
            'path parameters' => ['stratum+tcp://pool.example.com:3333;x=1', PoolUrl::INVALID_FORMAT],
            'question mark only' => ['stratum+tcp://pool.example.com:3333?', PoolUrl::INVALID_FORMAT],
            'hash only' => ['stratum+tcp://pool.example.com:3333#', PoolUrl::INVALID_FORMAT],
            'fragment after "/"' => ['stratum+tcp://pool.example.com:3333/#frag', PoolUrl::INVALID_FORMAT],
            'query and fragment' => ['stratum+tcp://pool.example.com:3333?x=1#frag', PoolUrl::INVALID_FORMAT],
        ];
    }

    #[DataProvider('extras')]
    #[Group('req-5.4')]
    public function test_5_4_rejects_credentials_path_query_and_fragment(string $input, ?string $rule, ?string $canonical = null): void
    {
        $this->assertVerdict($input, $rule, $canonical);
    }

    /** @return array<string, array{0: string, 1: ?string, 2?: string}> */
    public static function charactersAndLength(): array
    {
        return [
            'exactly 255 characters' => [PoolUrlCases::ofLength(255), null, PoolUrlCases::ofLength(255)],
            '254 characters' => [PoolUrlCases::ofLength(254), null, PoolUrlCases::ofLength(254)],

            ...self::pick(PoolUrl::TOO_LONG, ['256 characters']),
            '286 characters' => [PoolUrlCases::ofLength(286), PoolUrl::TOO_LONG],
            '256 characters ending in a space' => [substr(PoolUrlCases::ofLength(255), 0, 255).' ', PoolUrl::TOO_LONG],

            ...self::pick(PoolUrl::INVALID_CHARACTERS, [
                'leading space',
                'trailing space',
                'trailing newline',
                'inner space',
                'tab',
                'NUL byte',
                'DEL character',
                'carriage return',
                'no-break space',
                'line separator',
                'invalid UTF-8',
            ]),
            'leading and trailing spaces' => [' stratum+tcp://pool.example.com:3333 ', PoolUrl::INVALID_CHARACTERS],
            'leading tab' => ["\tstratum+tcp://pool.example.com:3333", PoolUrl::INVALID_CHARACTERS],
            'leading newline' => ["\nstratum+tcp://pool.example.com:3333", PoolUrl::INVALID_CHARACTERS],
            'CRLF at the end' => ["stratum+tcp://pool.example.com:3333\r\n", PoolUrl::INVALID_CHARACTERS],
            'space before the port' => ['stratum+tcp://pool.example.com: 3333', PoolUrl::INVALID_CHARACTERS],
            'space in the scheme' => ['stratum+ tcp://pool.example.com:3333', PoolUrl::INVALID_CHARACTERS],
            'vertical tab' => ["stratum+tcp://pool.example.com:3333\v", PoolUrl::INVALID_CHARACTERS],
            'form feed' => ["stratum+tcp://pool.example.com:3333\f", PoolUrl::INVALID_CHARACTERS],
            'escape character' => ["stratum+tcp://pool.example.com\e:3333", PoolUrl::INVALID_CHARACTERS],
            'bell character' => ["stratum+tcp://pool.\x07example.com:3333", PoolUrl::INVALID_CHARACTERS],
            'unit separator U+001F' => ["stratum+tcp://pool.example.com:3333\x1F", PoolUrl::INVALID_CHARACTERS],
            'next line U+0085' => ["stratum+tcp://pool.example.com:3333\u{0085}", PoolUrl::INVALID_CHARACTERS],
            'em space U+2003' => ["stratum+tcp://pool.example.com:\u{2003}3333", PoolUrl::INVALID_CHARACTERS],
            'ideographic space U+3000' => ["stratum+tcp://pool.example.com:3333\u{3000}", PoolUrl::INVALID_CHARACTERS],
            'paragraph separator U+2029' => ["stratum+tcp://pool.example.com:3333\u{2029}", PoolUrl::INVALID_CHARACTERS],
            'lone UTF-8 continuation byte' => ["stratum+tcp://pool.example.com\x80:3333", PoolUrl::INVALID_CHARACTERS],
            'overlong UTF-8 encoding of "/"' => ["stratum+tcp://pool.example.com:3333\xC0\xAF", PoolUrl::INVALID_CHARACTERS],
            // C1 control characters are outside rule 2's pattern (design "PoolUrl rules"); being
            // non-ASCII, the anchored form (rule 3) refuses them.
            'C1 control U+0081' => ["stratum+tcp://pool.example.com:3333\u{0081}", PoolUrl::INVALID_FORMAT],
            'C1 control U+009B (CSI)' => ["stratum+tcp://pool.\u{009B}example.com:3333", PoolUrl::INVALID_FORMAT],
        ];
    }

    #[DataProvider('charactersAndLength')]
    #[Group('req-5.5')]
    public function test_5_5_rejects_whitespace_control_characters_and_over_255_characters(string $input, ?string $rule, ?string $canonical = null): void
    {
        $this->assertVerdict($input, $rule, $canonical);
    }

    /** The rule checks the raw value: it never trims, so the trimmed value's acceptance does not carry over (ADR-16). */
    #[Group('req-5.5')]
    public function test_5_5_the_rule_never_trims_the_value(): void
    {
        $url = 'stratum+tcp://pool.example.com:3333';
        $this->assertSame([], $this->ruleMessages($url), 'Control: the trimmed value is accepted.');

        foreach ([' '.$url, $url.' ', "\t{$url}\n", "\u{00A0}{$url}", "{$url}\u{FEFF}"] as $padded) {
            $this->assertNotNull(PoolUrl::failure($padded), json_encode($padded, JSON_INVALID_UTF8_SUBSTITUTE));
            $this->assertCount(1, $this->ruleMessages($padded), json_encode($padded, JSON_INVALID_UTF8_SUBSTITUTE));
        }
    }

    /** The two valid and five invalid examples printed under Requirement 5. */
    #[Group('req-5.1')]
    #[Group('req-5.2')]
    #[Group('req-5.3')]
    #[Group('req-5.4')]
    public function test_5_requirement_examples(): void
    {
        $examples = PoolUrlCases::requirementExamples();

        $this->assertSame(['stratum+tcp://pool.example.com:3333', 'stratum+ssl://[2001:db8::1]:443'], $examples['valid']);
        $this->assertSame([
            'http://pool.example.com:3333',
            'stratum+udp://pool.example.com:3333',
            'stratum+tcp://pool.example.com',
            'stratum+tcp://user:secret@pool.example.com:3333',
            'javascript:alert(1)',
        ], $examples['invalid']);

        foreach ($examples['valid'] as $url) {
            $this->assertVerdict($url, null, $url);
        }

        foreach ($examples['invalid'] as $url) {
            $this->assertVerdict($url, PoolUrl::INVALID_FORMAT);
        }
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * Dataset rows from PoolUrlCases::invalid(), by key, with the rule expected to refuse them.
     *
     * @param  list<string>  $keys
     * @return array<string, array{0: string, 1: string}>
     */
    private static function pick(string $rule, array $keys): array
    {
        $invalid = PoolUrlCases::invalid();
        $rows = [];

        foreach ($keys as $key) {
            if (! isset($invalid[$key])) {
                throw new \LogicException("No PoolUrlCases::invalid() row \"{$key}\".");
            }

            $rows['dataset: '.$key] = [$invalid[$key][0], $rule];
        }

        return $rows;
    }

    /**
     * Assert the verdict on one input: accepted in $canonical form when $rule is null, otherwise
     * refused by exactly $rule.
     */
    private function assertVerdict(string $input, ?string $rule, ?string $canonical = null): void
    {
        $shown = json_encode($input, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);

        if ($rule === null) {
            $this->assertNotNull($canonical, 'An accepted case names its canonical form.');
            $this->assertNull(PoolUrl::failure($input), $shown.' is accepted.');
            $this->assertSame([], $this->ruleMessages($input), $shown);
            $this->assertSame($canonical, PoolUrl::tryParse($input)?->value, $shown.' is stored in canonical form.');
            $this->assertSame($canonical, PoolUrl::parse($input)->value);

            return;
        }

        $this->assertSame($rule, PoolUrl::failure($input), $shown.' is refused by the '.$rule.' rule.');
        $this->assertNull(PoolUrl::tryParse($input), $shown);
        $this->assertSame([PoolUrl::MESSAGES[$rule]], $this->ruleMessages($input), $shown.' gets that rule\'s message, once.');

        try {
            PoolUrl::parse($input);
            $this->fail($shown.': parse() did not throw.');
        } catch (InvalidArgumentException $e) {
            // The fixed text of the rule, so it never repeats the input (which may hold a password).
            $this->assertSame(str_replace(':attribute', 'pool URL', PoolUrl::MESSAGES[$rule]), $e->getMessage());
        }
    }

    /**
     * The messages StratumPoolUrl gives for a value, called directly.
     *
     * @return list<string>
     */
    private function ruleMessages(mixed $value): array
    {
        $messages = [];

        (new StratumPoolUrl)->validate('pool_url', $value, function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        return $messages;
    }
}
