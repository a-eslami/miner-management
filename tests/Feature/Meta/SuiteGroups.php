<?php

namespace Tests\Feature\Meta;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase as PhpUnitTestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use SplFileInfo;

/**
 * Helper for CriteriaCoverageTest and ReadmeTest (task 19; requirement 8.4): the #[Group]
 * attributes of every test in the suite, read by reflection, and the mapping from `req-` groups to
 * the criterion IDs in tests/criteria.txt.
 *
 * Reflection reads the same attributes PHPUnit reads, in every form (one attribute per line, several
 * in one #[...], on the class or on the method), and never matches text in comments or strings. Data
 * providers do not matter: a group belongs to the test method, whatever data it runs with.
 */
final class SuiteGroups
{
    /**
     * `req-` groups that name no criterion, each with the reason. Any other group starting with
     * "req" must name an ID in tests/criteria.txt.
     */
    public const NON_CRITERION_GROUPS = [
        'req-oos' => 'checks that out-of-scope features stay out (NoOutboundCallsTest)',
    ];

    /** The criterion ID a group names: `req-2.4` names 2.4, `req-nfr1` and `req-nfr1a` name NFR-1. */
    public static function criterionOf(string $group): ?string
    {
        if (preg_match('/\Areq-(\d+\.\d+)\z/', $group, $match) === 1) {
            return $match[1];
        }

        if (preg_match('/\Areq-nfr(\d+)[a-z]?\z/', $group, $match) === 1) {
            return 'NFR-'.$match[1];
        }

        return null;
    }

    /**
     * The criteria no group covers, in the order of the list.
     *
     * @param  list<string>  $criteria
     * @param  list<string>  $groups
     * @return list<string>
     */
    public static function uncovered(array $criteria, array $groups): array
    {
        $covered = [];
        foreach ($groups as $group) {
            $id = self::criterionOf($group);
            if ($id !== null) {
                $covered[$id] = true;
            }
        }

        return array_values(array_filter($criteria, static fn (string $id): bool => ! isset($covered[$id])));
    }

    /**
     * Groups that start with "req" (any letter case) but name no ID in the list and are not in
     * NON_CRITERION_GROUPS: typos such as `req-2,4`, `Req-2.4`, `req-nfr` or an ID that does not exist.
     *
     * @param  list<string>  $criteria
     * @param  list<string>  $groups
     * @return list<string>
     */
    public static function unknownReqGroups(array $criteria, array $groups): array
    {
        return array_values(array_filter(
            $groups,
            static fn (string $group): bool => preg_match('/\Areq/i', $group) === 1
                && ! array_key_exists($group, self::NON_CRITERION_GROUPS)
                && ! in_array(self::criterionOf($group), $criteria, true),
        ));
    }

    /**
     * tests/criteria.txt: one ID per line, no blank lines, a final newline allowed.
     *
     * @return list<string>
     */
    public static function criteria(string $path): array
    {
        $content = file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException("Cannot read {$path}.");
        }

        $lines = preg_split('/\R/', $content) ?: [];
        if (end($lines) === '') {
            array_pop($lines);
        }

        return $lines;
    }

    /**
     * Number of test methods per group across the suite. A class-level group counts once for each
     * test method of the class.
     *
     * @return array<string, int>
     */
    public static function testsPerGroup(string $testsDirectory): array
    {
        $counts = [];
        foreach (self::testMethods($testsDirectory) as [$class, $method]) {
            foreach (self::groupsOfTest($class, $method) as $group) {
                $counts[$group] = ($counts[$group] ?? 0) + 1;
            }
        }

        ksort($counts, SORT_NATURAL);

        return $counts;
    }

    /**
     * The groups of one test method: its own #[Group] attributes plus those of its class.
     *
     * @param  class-string  $class
     * @return list<string>
     */
    public static function groupsOfTest(string $class, string $method): array
    {
        $groups = [];
        foreach ([new ReflectionClass($class), new ReflectionMethod($class, $method)] as $reflector) {
            foreach ($reflector->getAttributes(Group::class) as $attribute) {
                $groups[] = $attribute->newInstance()->name();
            }
        }

        $groups = array_values(array_unique($groups));
        sort($groups);

        return $groups;
    }

    /**
     * Every test method of every concrete test class in the files PHPUnit runs (*Test.php under the
     * tests directory). A file whose class cannot be loaded under its PSR-4 name is an error, not a
     * file to leave out.
     *
     * @return list<array{0: class-string, 1: string}>
     */
    public static function testMethods(string $testsDirectory): array
    {
        $base = rtrim(str_replace('\\', '/', $testsDirectory), '/');
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));

        $tests = [];
        foreach ($files as $file) {
            /** @var SplFileInfo $file */
            $path = str_replace('\\', '/', $file->getPathname());
            if (! str_ends_with($path, 'Test.php')) {
                continue;
            }

            $class = 'Tests\\'.str_replace('/', '\\', substr($path, strlen($base) + 1, -strlen('.php')));
            if (! class_exists($class)) {
                throw new RuntimeException("{$path} does not declare {$class}.");
            }

            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract() || ! $reflection->isSubclassOf(PhpUnitTestCase::class)) {
                continue;
            }

            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if (! $method->isStatic() && (str_starts_with($method->getName(), 'test') || $method->getAttributes(Test::class) !== [])) {
                    $tests[] = [$class, $method->getName()];
                }
            }
        }

        usort($tests, static fn (array $a, array $b): int => strcmp(implode('::', $a), implode('::', $b)));

        return $tests;
    }
}
