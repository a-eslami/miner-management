<?php

namespace Tests\Unit;

use App\Rules\StratumPoolUrl;
use App\Support\PoolUrl;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Validator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\PoolUrlCases;

/**
 * Task 7 smoke test: PoolUrl and the StratumPoolUrl rule against the examples under Requirement 5,
 * the canonical form (A3), the rule order and messages (design "PoolUrl rules"), and the shared
 * dataset in Tests\Support\PoolUrlCases. The traceability tests for Requirement 5 come in task 13.
 */
final class PoolUrlSmokeTest extends TestCase
{
    #[Group('req-5.1')]
    #[Group('req-5.2')]
    public function test_5_1_the_two_valid_requirement_examples_are_accepted_unchanged(): void
    {
        foreach (['stratum+tcp://pool.example.com:3333', 'stratum+ssl://[2001:db8::1]:443'] as $url) {
            $this->assertSame($url, PoolUrl::parse($url)->value, $url.' is already canonical.');
            $this->assertNull(PoolUrl::failure($url), $url);
            $this->assertSame([], $this->ruleMessages($url), $url);
        }

        $this->assertSame(
            ['stratum+tcp://pool.example.com:3333', 'stratum+ssl://[2001:db8::1]:443'],
            PoolUrlCases::requirementExamples()['valid'],
            'The same examples as the shared dataset.',
        );
    }

    /** All five break rule 3, the anchored pattern, which names the scheme, host, port and nothing else. */
    #[Group('req-5.1')]
    #[Group('req-5.3')]
    #[Group('req-5.4')]
    public function test_5_1_5_3_5_4_the_five_invalid_requirement_examples_are_rejected(): void
    {
        $examples = [
            'http://pool.example.com:3333' => '5.1: another scheme',
            'stratum+udp://pool.example.com:3333' => '5.1: another transport',
            'stratum+tcp://pool.example.com' => '5.3: no port',
            'stratum+tcp://user:secret@pool.example.com:3333' => '5.4: user name and password',
            'javascript:alert(1)' => '5.1: a script URL',
        ];

        foreach ($examples as $url => $why) {
            $this->assertSame(PoolUrl::INVALID_FORMAT, PoolUrl::failure($url), $why);
            $this->assertNull(PoolUrl::tryParse($url), $why);
            $this->assertSame([PoolUrl::MESSAGES[PoolUrl::INVALID_FORMAT]], $this->ruleMessages($url), $why);
        }

        $this->assertSame(array_keys($examples), PoolUrlCases::requirementExamples()['invalid'], 'The same examples as the shared dataset.');
    }

    #[Group('req-5.1')]
    public function test_5_1_the_canonical_form_lower_cases_scheme_and_host_and_drops_a_lone_trailing_slash(): void
    {
        $url = PoolUrl::parse('STRATUM+TCP://Pool.Example.COM:3333/');

        $this->assertSame('stratum+tcp://pool.example.com:3333', $url->value);
        $this->assertSame('stratum+tcp://pool.example.com:3333', (string) $url);
        $this->assertSame('stratum+tcp', $url->scheme);
        $this->assertSame('pool.example.com', $url->host);
        $this->assertSame(3333, $url->port);

        // An IPv6 host keeps its brackets and its written form; only the letters are lower-cased.
        $this->assertSame('stratum+ssl://[2001:db8::abcd]:443', PoolUrl::parse('Stratum+SSL://[2001:DB8::ABCD]:443/')->value);

        // Two spellings of one pool have one canonical form (4.7, A3).
        $this->assertSame(
            PoolUrl::parse('stratum+tcp://pool.example.com:3333')->value,
            PoolUrl::parse('STRATUM+TCP://Pool.Example.COM:3333/')->value,
        );
    }

    #[Group('req-5.2')]
    #[Group('req-5.3')]
    #[Group('req-5.5')]
    public function test_5_5_rules_run_in_order_and_each_has_its_own_message_without_the_input(): void
    {
        $cases = [
            // The first rule broken wins, even when later rules are broken too.
            PoolUrl::TOO_LONG => 'http://'.str_repeat('a b', 90),
            PoolUrl::INVALID_CHARACTERS => ' http://pool.example.com',
            PoolUrl::INVALID_FORMAT => 'stratum+tcp://user:secret@pool.example.com:0',
            PoolUrl::INVALID_HOST => 'stratum+tcp://localhost:0',
            PoolUrl::INVALID_PORT => 'stratum+tcp://pool.example.com:0',
        ];

        $this->assertSame(array_keys(PoolUrl::MESSAGES), array_keys($cases), 'One case per rule, in rule order.');
        $this->assertCount(5, array_unique(PoolUrl::MESSAGES), 'Five different messages.');

        foreach ($cases as $rule => $input) {
            $this->assertSame($rule, PoolUrl::failure($input), $rule);
            $this->assertSame([PoolUrl::MESSAGES[$rule]], $this->ruleMessages($input), $rule);

            try {
                PoolUrl::parse($input);
                $this->fail($rule.': no exception');
            } catch (InvalidArgumentException $e) {
                $this->assertSame(str_replace(':attribute', 'pool URL', PoolUrl::MESSAGES[$rule]), $e->getMessage());
                $this->assertStringNotContainsString($input, $e->getMessage());
            }
        }

        foreach (PoolUrl::MESSAGES as $message) {
            $this->assertStringNotContainsString('secret', $message);
            $this->assertStringContainsString(':attribute', $message);
        }

        // The limit is 255 bytes: exactly 255 is accepted, 256 is not.
        $this->assertNull(PoolUrl::failure(PoolUrlCases::ofLength(255)));
        $this->assertSame(PoolUrl::TOO_LONG, PoolUrl::failure(PoolUrlCases::ofLength(256)));
    }

    #[Group('req-5.5')]
    public function test_5_5_values_that_are_not_strings_or_not_utf8_fail_closed(): void
    {
        foreach ([null, 3333, 1.5, true, ['stratum+tcp://pool.example.com:3333']] as $value) {
            $this->assertSame(PoolUrl::INVALID_FORMAT, PoolUrl::failure($value), get_debug_type($value));
            $this->assertNotSame([], $this->ruleMessages($value), get_debug_type($value));
        }

        $this->assertSame(PoolUrl::INVALID_CHARACTERS, PoolUrl::failure("stratum+tcp://pool.example.com:3333\xFF"));
        $this->assertSame(PoolUrl::INVALID_CHARACTERS, PoolUrl::failure("stratum+tcp://pool.example.com:3333\u{00A0}"));
    }

    /**
     * @param  string  $input  the URL as submitted
     * @param  string  $canonical  the form that is stored (A3)
     */
    #[DataProviderExternal(PoolUrlCases::class, 'valid')]
    #[Group('req-5.1')]
    #[Group('req-5.2')]
    #[Group('req-5.3')]
    #[Group('req-5.5')]
    public function test_5_1_to_5_5_every_valid_dataset_case_is_accepted_in_its_canonical_form(string $input, string $canonical, string $source): void
    {
        $this->assertNull(PoolUrl::failure($input), $source);
        $this->assertSame($canonical, PoolUrl::parse($input)->value, $source);
        $this->assertSame([], $this->ruleMessages($input), $source);
    }

    #[DataProviderExternal(PoolUrlCases::class, 'invalid')]
    #[Group('req-5.1')]
    #[Group('req-5.2')]
    #[Group('req-5.3')]
    #[Group('req-5.4')]
    #[Group('req-5.5')]
    public function test_5_1_to_5_5_every_invalid_dataset_case_is_rejected(string $input, string $criterion, string $source): void
    {
        $this->assertNotNull(PoolUrl::failure($input), $criterion.' '.$source);
        $this->assertNull(PoolUrl::tryParse($input));
        $this->assertCount(1, $this->ruleMessages($input));
    }

    /**
     * Through Laravel's validator: the field name replaces ":attribute". Like any rule that is not
     * implicit, it is skipped for an empty or whitespace-only string, so the field needs "required"
     * as well. Using the same rule on add and on change (5.6) is for tasks 8 and 9 to show.
     */
    #[Group('req-5.5')]
    public function test_5_5_the_rule_in_a_validator_names_the_field_and_needs_required_for_empty_values(): void
    {
        $errors = $this->validate(['pool_url' => 'stratum+tcp://user:secret@pool.example.com:3333'], [new StratumPoolUrl]);
        $this->assertSame(
            ['The pool url must have the form stratum+tcp://host:port or stratum+ssl://host:port, with no user name, password, path, query or fragment.'],
            $errors,
        );

        $this->assertSame([], $this->validate(['pool_url' => 'stratum+tcp://pool.example.com:3333'], [new StratumPoolUrl]));

        foreach (['', '   ', "\t"] as $empty) {
            $this->assertSame([], $this->validate(['pool_url' => $empty], [new StratumPoolUrl]), 'Skipped: '.json_encode($empty));
            $this->assertSame(['The pool url field is required.'], $this->validate(['pool_url' => $empty], ['required', new StratumPoolUrl]));
        }
    }

    // ---------------------------------------------------------------------------------------------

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

    /**
     * Run a standalone validator (no application) on the pool_url field.
     *
     * @param  array<string, mixed>  $data
     * @param  list<mixed>  $rules
     * @return list<string>
     */
    private function validate(array $data, array $rules): array
    {
        $validator = new Validator(new Translator(new ArrayLoader, 'en'), $data, ['pool_url' => $rules], [
            'required' => 'The :attribute field is required.',
        ]);

        return $validator->errors()->get('pool_url');
    }
}
