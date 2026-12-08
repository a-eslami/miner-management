<?php

namespace Tests\Unit\Support;

use App\Support\PoolUrl;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\PoolUrlCases;

/**
 * Self-checks for the pool URL dataset: it holds the Requirement 5 examples, every case traces to
 * a criterion, and the boundary cases are exactly at the boundary.
 */
#[Group('support')]
final class PoolUrlCasesTest extends TestCase
{
    public function test_ts0_requirement_5_examples_are_in_the_datasets(): void
    {
        $examples = PoolUrlCases::requirementExamples();
        $valid = array_column(PoolUrlCases::valid(), 0);
        $invalid = array_column(PoolUrlCases::invalid(), 0);

        $this->assertCount(2, $examples['valid']);
        $this->assertCount(5, $examples['invalid']);

        foreach ($examples['valid'] as $url) {
            $this->assertContains($url, $valid);
        }

        foreach ($examples['invalid'] as $url) {
            $this->assertContains($url, $invalid);
        }
    }

    public function test_ts0_every_rejected_case_traces_to_one_criterion_from_5_1_to_5_5(): void
    {
        $byCriterion = [];

        foreach (PoolUrlCases::invalid() as $label => [$input, $criterion, $source]) {
            $this->assertContains($criterion, ['5.1', '5.2', '5.3', '5.4', '5.5'], $label);
            $this->assertNotSame('', $source, $label);
            $byCriterion[$criterion] = ($byCriterion[$criterion] ?? 0) + 1;
        }

        foreach (['5.1', '5.2', '5.3', '5.4', '5.5'] as $criterion) {
            $this->assertGreaterThanOrEqual(3, $byCriterion[$criterion] ?? 0, "Too few cases for {$criterion}.");
            $this->assertCount($byCriterion[$criterion], PoolUrlCases::invalidFor($criterion));
        }
    }

    /**
     * Each rejected case's criterion is one the rule that refuses it belongs to (App\Support\PoolUrl,
     * design "PoolUrl rules"): rules 1 and 2 are 5.5, rule 3 (the anchored form) is 5.1, 5.3 or
     * 5.4, rule 4 is 5.2 and rule 5 is 5.3. Every valid case passes every rule.
     */
    public function test_ts0_every_case_label_agrees_with_the_rule_that_refuses_it(): void
    {
        $criteriaByRule = [
            PoolUrl::TOO_LONG => ['5.5'],
            PoolUrl::INVALID_CHARACTERS => ['5.5'],
            PoolUrl::INVALID_FORMAT => ['5.1', '5.3', '5.4'],
            PoolUrl::INVALID_HOST => ['5.2'],
            PoolUrl::INVALID_PORT => ['5.3'],
        ];
        $this->assertSame(array_keys(PoolUrl::MESSAGES), array_keys($criteriaByRule), 'One entry per rule.');

        $mismatches = [];

        foreach (PoolUrlCases::invalid() as $label => [$input, $criterion]) {
            $rule = PoolUrl::failure($input);

            if ($rule === null || ! in_array($criterion, $criteriaByRule[$rule], true)) {
                $mismatches[] = sprintf('%s: labelled %s, refused by %s', $label, $criterion, $rule ?? 'no rule');
            }
        }

        $this->assertSame([], $mismatches);

        foreach (PoolUrlCases::valid() as $label => [$input]) {
            $this->assertNull(PoolUrl::failure($input), $label);
        }
    }

    public function test_ts0_no_input_is_both_accepted_and_rejected(): void
    {
        $valid = array_column(PoolUrlCases::valid(), 0);
        $invalid = array_column(PoolUrlCases::invalid(), 0);

        $this->assertSame([], array_values(array_intersect($valid, $invalid)));
        $this->assertSame(count($valid), count(array_unique($valid)));
        $this->assertSame(count($invalid), count(array_unique($invalid)));
    }

    public function test_ts0_canonical_forms_follow_a3(): void
    {
        foreach (PoolUrlCases::valid() as $label => [$input, $canonical]) {
            $this->assertSame(strtolower($canonical), $canonical, $label.': lower case');
            $this->assertStringEndsNotWith('/', $canonical, $label.': no lone slash');
            $this->assertMatchesRegularExpression('~\Astratum\+(tcp|ssl)://[^/?#@\s]+:[1-9][0-9]{0,4}\z~', $canonical, $label);
            $this->assertSame(strtolower(rtrim($input, '/')), $canonical, $label.': only case and a lone slash change');
        }
    }

    public function test_ts0_length_boundaries_are_exact(): void
    {
        $this->assertSame(PoolUrlCases::MAX_LENGTH, strlen(PoolUrlCases::ofLength(255)));
        $this->assertSame(256, strlen(PoolUrlCases::ofLength(256)));
        $this->assertSame(63, strlen(explode('.', substr(PoolUrlCases::withLabel(63), 14))[0]));
        $this->assertSame(64, strlen(explode('.', substr(PoolUrlCases::withLabel(64), 14))[0]));

        // Only the length differs: every label of the 256-character host is 1-63 characters long.
        $host = parse_url(PoolUrlCases::ofLength(256), PHP_URL_HOST);
        $this->assertLessThanOrEqual(253, strlen($host));

        foreach (explode('.', $host) as $label) {
            $this->assertGreaterThanOrEqual(1, strlen($label));
            $this->assertLessThanOrEqual(63, strlen($label));
        }
    }

    public function test_ts0_dataset_labels_are_printable(): void
    {
        foreach (array_keys(PoolUrlCases::valid() + PoolUrlCases::invalid()) as $label) {
            $this->assertMatchesRegularExpression('/\A[\x20-\x7E]+\z/', $label);
        }
    }

    public function test_ts0_accepted_hosts_are_reserved_names_or_documentation_addresses(): void
    {
        foreach (PoolUrlCases::valid() as $label => [$input, $canonical]) {
            $host = trim((string) parse_url($canonical, PHP_URL_HOST), '[]');

            $this->assertMatchesRegularExpression(
                '/(\A|\.)example(\.com)?\z|\.xn--zckzah\z|\A192\.0\.2\.|\A203\.0\.113\.|\A2001:db8:/',
                $host,
                $label,
            );
        }
    }
}
