<?php

namespace Tests\Feature\Meta;

use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Accessibility\AccessibleMarkupTest;
use Tests\TestCase;

/**
 * Requirement 8.4 (task 19): every acceptance criterion and NFR in requirements.md has at least one
 * test, found by its `req-` group, and no `req-` group names an ID that does not exist.
 *
 * tests/criteria.txt lists the IDs in requirements.md order. requirements.md is not in the test
 * image (.kiro/ is excluded, ADR-33), so the list is pinned here from the requirement ranges and
 * compared with requirements.md at the verification gate. `NFR-n` is covered by `req-nfr<n>` or a
 * sub-lettered `req-nfr<n><letter>` (`req-nfr1a` covers NFR-1, never NFR-10).
 *
 * Set CRITERIA_REPORT=1 to print the number of tests per criterion to stderr.
 */
#[Group('req-8.4')]
final class CriteriaCoverageTest extends TestCase
{
    /** Number of criteria in each of Requirements 1 to 10, in requirements.md. */
    private const CRITERIA_PER_REQUIREMENT = [1 => 10, 2 => 13, 3 => 9, 4 => 8, 5 => 6, 6 => 6, 7 => 12, 8 => 5, 9 => 4, 10 => 11];

    private const NFR_COUNT = 12;

    public function test_8_4_criteria_list_names_every_requirement_id_in_order(): void
    {
        $expected = [];
        foreach (self::CRITERIA_PER_REQUIREMENT as $requirement => $count) {
            foreach (range(1, $count) as $criterion) {
                $expected[] = "{$requirement}.{$criterion}";
            }
        }
        foreach (range(1, self::NFR_COUNT) as $nfr) {
            $expected[] = "NFR-{$nfr}";
        }

        $criteria = SuiteGroups::criteria(base_path('tests/criteria.txt'));

        $this->assertCount(96, $expected, 'Control: 84 numbered criteria plus 12 NFRs.');
        $this->assertSame($expected, $criteria, 'tests/criteria.txt lists 1.1 to 10.11, then NFR-1 to NFR-12, one per line.');
    }

    public function test_8_4_every_criterion_has_a_test_group_and_every_req_group_names_a_criterion(): void
    {
        $criteria = SuiteGroups::criteria(base_path('tests/criteria.txt'));
        $counts = SuiteGroups::testsPerGroup(base_path('tests'));

        // Controls: the scan sees this test, a class-level group and a method-level group.
        $this->assertContains('req-8.4', SuiteGroups::groupsOfTest(self::class, __FUNCTION__));
        $this->assertContains('req-nfr8', SuiteGroups::groupsOfTest(PlatformTest::class, 'test_nfr8_passwords_are_hashed_with_argon2id'));
        $this->assertSame(['quality', 'req-nfr9'], SuiteGroups::groupsOfTest(CodeStyleTest::class, 'test_nfr9_code_passes_pint'));
        $this->assertContains('req-nfr6', SuiteGroups::groupsOfTest(AccessibleMarkupTest::class, 'test_nfr6_audit_flags_crafted_violations'));
        $this->assertGreaterThan(500, count(SuiteGroups::testMethods(base_path('tests'))), 'The scan finds the whole suite.');

        if (getenv('CRITERIA_REPORT') === '1') {
            $this->report($criteria, $counts);
        }

        $groups = array_keys($counts);
        $this->assertSame([], SuiteGroups::uncovered($criteria, $groups), 'Criteria with no test: no `req-` group names them.');
        $this->assertSame([], SuiteGroups::unknownReqGroups($criteria, $groups), '`req-` groups that name no ID in tests/criteria.txt (typo?).');

        foreach (SuiteGroups::NON_CRITERION_GROUPS as $group => $reason) {
            $this->assertArrayHasKey($group, $counts, "The non-criterion group {$group} is still in use ({$reason}); remove it from the list if not.");
        }
    }

    /** The checker itself: a crafted list and crafted groups, with the result spelled out. */
    public function test_8_4_self_test_reports_missing_ids_and_unknown_groups(): void
    {
        $criteria = ['1.1', '1.10', '2.1', '2.4', 'NFR-1', 'NFR-4', 'NFR-10', 'NFR-11'];
        $groups = [
            'req-1.1',      // covers 1.1 only, not 1.10
            'req-2.4',
            'req-nfr1a',    // covers NFR-1, not NFR-10 or NFR-11
            'req-nfr4c',
            'req-nfr10',    // covers NFR-10, not NFR-1
            'performance',  // not a req- group: ignored
            'req-oos',      // named non-criterion group
            'req-9.9',      // no such ID
            'req-2,1',      // typo
            'Req-2.1',      // wrong letter case
            'req-nfr',      // no number
            'req-nfr11ab',  // two sub-letters
        ];

        $this->assertSame(['1.10', '2.1', 'NFR-11'], SuiteGroups::uncovered($criteria, $groups));
        $this->assertSame(
            ['req-9.9', 'req-2,1', 'Req-2.1', 'req-nfr', 'req-nfr11ab'],
            SuiteGroups::unknownReqGroups($criteria, $groups),
        );

        $this->assertSame(['NFR-1'], SuiteGroups::uncovered(['NFR-1'], ['req-nfr10', 'req-nfr11', 'req-nfr12']));
        $this->assertSame(['NFR-10'], SuiteGroups::uncovered(['NFR-10'], ['req-nfr1', 'req-nfr1a']));
        $this->assertSame([], SuiteGroups::uncovered(['4.8', 'NFR-12'], ['req-4.8', 'req-nfr12']));
        $this->assertSame(['5.1'], SuiteGroups::uncovered(['5.1'], ['req-5.10', 'req-15.1']));
    }

    /**
     * @param  list<string>  $criteria
     * @param  array<string, int>  $counts
     */
    private function report(array $criteria, array $counts): void
    {
        $perCriterion = array_fill_keys($criteria, []);
        foreach ($counts as $group => $count) {
            $id = SuiteGroups::criterionOf($group);
            if ($id !== null && isset($perCriterion[$id])) {
                $perCriterion[$id][] = "{$group}={$count}";
            }
        }

        $lines = [];
        foreach ($perCriterion as $id => $entries) {
            $lines[] = sprintf('%-7s %s', $id, $entries === [] ? 'NONE' : implode(' ', $entries));
        }

        fwrite(STDERR, "\nTests per criterion (group=tests):\n".implode("\n", $lines)."\n");
    }
}
