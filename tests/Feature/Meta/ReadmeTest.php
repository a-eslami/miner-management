<?php

namespace Tests\Feature\Meta;

use App\Support\PoolUrl;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Requirement 9 and NFR-8 (task 19): structural checks of README.md. The review checklist at the
 * verification gate covers what a script cannot judge (8.4).
 *
 *  - 9.1, NFR-8: "Run it" and "Run the tests" are step-by-step and run only Docker (and git) on
 *    the host; the start and test commands are the documented ones.
 *  - 9.2: the 2FA part covers setup, the sign-in challenge and recovery codes, with links to code.
 *  - 9.3: the upload part lists every layer with a link to the code that implements it.
 *  - 9.4: ownership, pool URL rules, rate limits and the audit log each link to their code.
 *  - Every relative link resolves and every line anchor points at its symbol (the 18b rule,
 *    ReadmeLinkChecker). Links into files the test image does not contain (ADR-33) are listed on
 *    stderr as "checked at the gate".
 *  - Every `req-` group the README names exists in the suite.
 */
final class ReadmeTest extends TestCase
{
    /** Files and folders the test image leaves out (.dockerignore, ADR-33): checked at the gate. */
    private const OUT_OF_IMAGE = ['.kiro/', 'docker-compose.yml', 'docker-compose.dev.yml'];

    /** The only programs the start and test steps may run on the host (NFR-8). */
    private const HOST_PROGRAMS = ['docker', 'git'];

    /** Shell built-ins allowed in those steps: they run no installed program. */
    private const SHELL_BUILTINS = ['cd'];

    /** Programs allowed after a pipe, to filter what docker prints. */
    private const PIPE_FILTERS = ['grep', 'Select-String'];

    /** Programs that must never be run on the host in those steps (NFR-8), even inline in the text. */
    private const NOT_ON_HOST = ['php', 'composer', 'npm', 'npx', 'node', 'yarn', 'pnpm', 'artisan', 'phpunit', 'pint', 'sqlite3', 'mysql', 'psql'];

    private const START_COMMAND = 'docker compose up --build --wait';

    private const TEST_COMMAND = 'docker compose run --rm --build test';

    #[Group('req-9.1')]
    #[Group('req-nfr8')]
    public function test_9_1_nfr8_requirements_ask_for_docker_only(): void
    {
        $requirements = $this->readme()->section(2, '/\ARequirements\z/')->markdown;

        $this->assertStringContainsString('Docker Desktop', $requirements);
        $this->assertMatchesRegularExpression('/Compose v2/', $requirements);
        $this->assertMatchesRegularExpression(
            '/No PHP, Composer[^.\n]*database on the host/',
            $requirements,
            'Requirements says that nothing but Docker is installed on the host.',
        );
    }

    #[Group('req-9.1')]
    #[Group('req-nfr8')]
    public function test_9_1_nfr8_run_it_is_step_by_step_and_runs_only_docker_and_git(): void
    {
        $runIt = $this->readme()->section(2, '/\ARun it\z/');
        $steps = $this->numberedSteps($runIt->intro()->markdown);

        $this->assertSame(range(1, count($steps)), array_keys($steps), 'Run it has steps numbered 1, 2, 3, ...');

        $stepOf = function (callable $match) use ($steps): ?int {
            foreach ($steps as $number => $step) {
                if ($match($step)) {
                    return $number;
                }
            }

            return null;
        };
        $clone = $stepOf(fn (MarkdownDocument $step): bool => $this->commandStartingWith($step, 'git clone ') !== null);
        $start = $stepOf(fn (MarkdownDocument $step): bool => in_array(self::START_COMMAND, $this->commands($step), true));
        $open = $stepOf(fn (MarkdownDocument $step): bool => str_contains($step->prose(), '<http://localhost:8000>'));

        $this->assertNotNull($clone, 'A step clones the repository with git.');
        $this->assertNotNull($start, 'A step runs `'.self::START_COMMAND.'` as a whole command.');
        $this->assertNotNull($open, 'A step opens http://localhost:8000.');
        $this->assertTrue($clone < $start && $start < $open, 'The steps go clone, start, open.');

        $this->assertSame([], $this->hostCommandProblems($runIt), 'Run it runs only docker and git on the host (NFR-8).');
    }

    #[Group('req-9.1')]
    #[Group('req-nfr8')]
    #[Group('req-8.5')]
    public function test_9_1_8_5_nfr8_run_the_tests_documents_the_single_docker_command(): void
    {
        $runTheTests = $this->readme()->section(2, '/\ARun the tests\z/');
        $commands = $this->commands($runTheTests);

        $this->assertNotSame([], $commands);
        $this->assertSame(self::TEST_COMMAND, $commands[0], 'The first command in Run the tests is the full suite.');
        $this->assertSame([], $this->hostCommandProblems($runTheTests), 'Run the tests runs only docker on the host (NFR-8).');

        // Control: the parser sees the commands after the `# comment` lines in the same fence.
        $this->assertContains('docker compose run --rm test php artisan test --group=req-8.3', $commands);
        $this->assertContains('docker compose run --rm test vendor/bin/pint --test', $commands);
    }

    #[Group('req-9.2')]
    public function test_9_2_two_factor_part_covers_setup_challenge_and_recovery_codes_with_code_links(): void
    {
        $part = $this->readme()->section(2, '/\AHow each protection works\z/')->section(3, '/\A\d+\. Two-factor authentication/');
        $text = $part->prose();

        // Setup: the QR code, the secret as text (the setup key) and the confirming code.
        $this->assertMatchesRegularExpression('/\bSetup\b/', $text);
        $this->assertMatchesRegularExpression('/QR code/', $text);
        $this->assertMatchesRegularExpression('/secret as text/', $text, 'The setup key is shown as text.');
        $this->assertMatchesRegularExpression('/only after the user enters a valid code/', $text);

        // The sign-in challenge.
        $this->assertMatchesRegularExpression('/Sign-in challenge/', $text);
        $this->assertStringContainsString('/two-factor-challenge', $text);
        $this->assertMatchesRegularExpression('/TOTP code or a recovery code/', $text);

        // Recovery codes: how many, single use, regeneration.
        $this->assertMatchesRegularExpression('/Recovery codes/', $text);
        $this->assertMatchesRegularExpression('/Each works once/', $text);
        $this->assertMatchesRegularExpression('/Regenerate/', $text);

        $paths = array_column($this->codeLinks($part), 'path');
        foreach ([
            'app/Http/Controllers/TwoFactorSettingsController.php',
            'config/fortify.php',
            'app/Support/TotpReplayGuardProvider.php',
            'app/Providers/AppServiceProvider.php',
            'app/Listeners/LogAuthenticationEvents.php',
        ] as $expected) {
            $this->assertContains($expected, $paths, "The 2FA part links to {$expected}.");
            $this->assertFileExists(base_path($expected));
        }
    }

    #[Group('req-9.3')]
    public function test_9_3_upload_part_lists_every_layer_with_a_link_to_its_code(): void
    {
        $part = $this->readme()->section(2, '/\AHow each protection works\z/')->section(3, '/\A\d+\. Profile picture upload/');

        // Layers 1 to 6, then the server layer; each layer links to code.
        $chunks = preg_split('/^(?=\d+\. \*\*|\*\*Server layer)/m', $part->markdown) ?: [];
        array_shift($chunks);
        $this->assertCount(7, $chunks, 'Six numbered layers and the server layer.');
        foreach ($chunks as $i => $chunk) {
            $label = $i < 6 ? 'Layer '.($i + 1) : 'The server layer';
            if ($i < 6) {
                $this->assertStringStartsWith(($i + 1).'. **', $chunk, "{$label} is numbered in order.");
            }
            $this->assertNotSame([], $this->codeLinks(new MarkdownDocument($chunk)), "{$label} links to its code.");
        }

        // The required links, in the design's order (task 18b).
        $links = $this->codeLinks($part);
        $positions = [
            'file name rule' => $this->linkPosition($links, 'app/Rules/NotPhpFileName.php'),
            'byte scan' => $this->linkPosition($links, 'app/Support/ImageSanitizer.php', 'assertNoPhpCode'),
            'Form Request' => $this->linkPosition($links, '#\Aapp/Http/Requests/\w+\.php\z#'),
            're-encode' => $this->linkPosition($links, 'app/Support/ImageSanitizer.php', 'toWebp'),
            'storage' => $this->linkPosition($links, 'app/Actions/StoreProfilePicture.php'),
            'response headers' => $this->linkPosition($links, 'app/Http/Controllers/ProfilePictureController.php'),
        ];
        $this->linkPosition($links, 'app/Policies/UserPolicy.php');
        $this->linkPosition($links, 'docker/nginx/default.conf');

        $sorted = $positions;
        asort($sorted);
        $this->assertSame(array_keys($positions), array_keys($sorted), 'The layers are linked in the design order.');

        // The linked Form Request is one, and the linked code wires the layers the README describes.
        preg_match('#\Aapp/Http/Requests/(\w+)\.php\z#', $links[$positions['Form Request']]['path'], $match);
        $this->assertTrue(is_subclass_of('App\\Http\\Requests\\'.$match[1], FormRequest::class), "{$match[1]} is a Form Request.");
        $request = (string) file_get_contents(base_path($links[$positions['Form Request']]['path']));
        $this->assertStringContainsString('NotPhpFileName', $request);
        $this->assertStringContainsString('mimes:jpg,jpeg,png,webp', $request);
        $store = (string) file_get_contents(base_path('app/Actions/StoreProfilePicture.php'));
        $this->assertStringContainsString('->assertNoPhpCode(', $store);
        $this->assertStringContainsString('->toWebp(', $store);
    }

    #[Group('req-9.4')]
    public function test_9_4_ownership_part_links_to_the_policy(): void
    {
        $part = $this->protection('/\A\d+\. Ownership/');

        $links = $this->codeLinks($part);
        $this->linkPosition($links, 'app/Policies/MinerPolicy.php', 'ownerOnly');
        $this->linkPosition($links, 'routes/web.php', 'can:update,miner');
        $this->assertMatchesRegularExpression('/\b404\b/', $part->prose());
    }

    #[Group('req-9.4')]
    public function test_9_4_pool_url_part_links_to_the_rules_and_its_examples_are_true(): void
    {
        $part = $this->protection('/\A\d+\. Pool URL rules/');
        $text = $part->prose();

        $links = $this->codeLinks($part);
        $this->linkPosition($links, 'app/Support/PoolUrl.php');
        $this->linkPosition($links, 'app/Rules/StratumPoolUrl.php');

        // Every example is checked against the code: valid ones parse (to the stated stored form),
        // invalid ones fail the rule the README names.
        $this->assertSame(1, preg_match('/^Valid:\n(.*?)^Invalid, with the rule that fails:\n(.*?)^Tests:/ms', $text, $blocks));
        $rules = [1 => PoolUrl::TOO_LONG, 2 => PoolUrl::INVALID_CHARACTERS, 3 => PoolUrl::INVALID_FORMAT, 4 => PoolUrl::INVALID_HOST, 5 => PoolUrl::INVALID_PORT];

        $valid = $this->bullets($blocks[1]);
        $this->assertGreaterThanOrEqual(3, count($valid));
        foreach ($valid as $bullet) {
            preg_match_all('/`([^`]+)`/', $bullet, $spans);
            $parsed = PoolUrl::tryParse($spans[1][0]);
            $this->assertNotNull($parsed, "README says {$spans[1][0]} is valid.");
            if (preg_match('/stored as `([^`]+)`/', $bullet, $stored) === 1) {
                $this->assertSame($stored[1], $parsed->value, "README says {$spans[1][0]} is stored as {$stored[1]}.");
            }
        }

        $invalid = $this->bullets($blocks[2]);
        $checked = 0;
        foreach ($invalid as $bullet) {
            $this->assertSame(1, preg_match('/\(rule (\d)\)/', $bullet, $rule), "Invalid example names its rule: {$bullet}");
            preg_match_all('/`([^`]+)`/', $bullet, $spans);
            foreach ($spans[1] as $span) {
                $value = preg_match('/\A"(.*)"\z/s', $span, $quoted) === 1 ? $quoted[1] : $span;
                if (preg_match('/\A[a-z][a-z0-9+.-]*:/i', ltrim($value)) !== 1) {
                    continue; // a fragment such as `:65536`, not a whole value
                }
                $this->assertSame($rules[(int) $rule[1]], PoolUrl::failure($value), "README says {$span} breaks rule {$rule[1]}.");
                $checked++;
            }
        }
        $this->assertGreaterThanOrEqual(10, $checked, 'Control: the invalid examples were read.');
    }

    #[Group('req-9.4')]
    public function test_9_4_rate_limit_part_links_to_each_limiter(): void
    {
        $part = $this->protection('/\A\d+\. Rate limits/');

        $links = $this->codeLinks($part);
        foreach (['login', 'two-factor', 'pool-change', 'profile-picture'] as $limiter) {
            $this->linkPosition($links, 'app/Providers/AppServiceProvider.php', "'{$limiter}'");
            $this->assertNotNull(RateLimiter::limiter($limiter), "The {$limiter} limiter the README names exists.");
        }
        $this->linkPosition($links, 'routes/web.php', 'throttle:pool-change');
    }

    #[Group('req-9.4')]
    public function test_9_4_audit_log_part_links_to_the_action_model_and_migration(): void
    {
        $part = $this->protection('/\A\d+\. Audit log/');

        $links = $this->codeLinks($part);
        $this->linkPosition($links, 'app/Actions/ChangeMinerPoolUrl.php', 'handle');
        $this->linkPosition($links, 'app/Models/PoolChangeLog.php');
        $this->linkPosition($links, '#\Adatabase/migrations/\d{4}_\d{2}_\d{2}_\d{6}_create_pool_change_logs_table\.php\z#');
        $this->assertMatchesRegularExpression('/one database transaction/', $part->prose());
        $this->assertMatchesRegularExpression('/Append-only/', $part->prose());
    }

    #[Group('req-9.1')]
    #[Group('req-9.2')]
    #[Group('req-9.3')]
    #[Group('req-9.4')]
    public function test_9_x_every_relative_link_and_line_anchor_resolves(): void
    {
        $readme = $this->readme();
        $result = ReadmeLinkChecker::check($readme, base_path(), self::OUT_OF_IMAGE);

        // Control: the parser found every link: one per "](" outside fenced code.
        $this->assertSame(substr_count($readme->prose(), ']('), $result['relative'] + $result['external']);
        $this->assertGreaterThan(50, $result['relative']);

        fwrite(STDERR, sprintf(
            "\nREADME.md: %d relative links (%d checked here), %d external; not in the test image, checked at the gate (%d):\n  %s\n",
            $result['relative'],
            $result['relative'] - count($result['skipped']),
            $result['external'],
            count($result['skipped']),
            implode("\n  ", $result['skipped']),
        ));

        $this->assertSame([], $result['problems'], 'README links that do not resolve.');

        // Only links into the out-of-image files are skipped, and every listed prefix is still used.
        $this->assertEqualsCanonicalizing(self::OUT_OF_IMAGE, $result['skippedPrefixes'], 'Skipped links fall under exactly the out-of-image prefixes.');
    }

    #[Group('req-9.1')]
    #[Group('req-9.2')]
    #[Group('req-9.3')]
    #[Group('req-9.4')]
    public function test_9_x_every_req_group_the_readme_names_exists(): void
    {
        preg_match_all('/req-[0-9a-z.]+[0-9a-z](?![<0-9a-z.])/', $this->readme()->markdown, $matches);
        $named = array_values(array_unique($matches[0]));
        sort($named, SORT_NATURAL);

        $this->assertContains('req-8.1', $named, 'Control: the README names the proof groups.');
        $this->assertNotContains('req-nfr', $named, 'Control: the placeholder req-nfr<n> is not read as a group.');

        $known = array_keys(SuiteGroups::testsPerGroup(base_path('tests')));
        $this->assertSame([], array_values(array_diff($named, $known)), 'Groups the README names that no test has.');
    }

    /** The link checker on crafted Markdown: each kind of broken link is reported, a good one is not. */
    #[Group('req-9.3')]
    #[Group('req-9.4')]
    public function test_9_x_self_test_link_checker_reports_each_kind_of_broken_link(): void
    {
        $base = sys_get_temp_dir().'/minertest-readme-'.bin2hex(random_bytes(6));
        mkdir("{$base}/app", 0700, true);
        file_put_contents("{$base}/app/Thing.php", "<?php\n\nclass Thing\n{\n    public function run(int \$x): void {}\n}\n");

        try {
            $markdown = implode("\n", [
                '# Doc',
                '## Good part',
                'Good: [`Thing::run()`](app/Thing.php#L5), [`Thing`](app/Thing.php#L3-L4), [file](app/Thing.php), [up](#good-part).',
                'Broken path: [`Gone`](app/Gone.php#L1).',
                'Out of range: [`run()`](app/Thing.php#L5-L9).',
                'Reversed: [`run()`](app/Thing.php#L5-L4).',
                'Symbol absent: [`Thing::stop()`](app/Thing.php#L1-L6).',
                'Bad anchor: [`run()`](app/Thing.php#run).',
                'No code span: [run](app/Thing.php#L5).',
                'Escapes: [x](../secret.txt).',
                'No heading: [x](#nowhere).',
                'Gate: [spec](.kiro/specs/x.md), [compose](docker-compose.yml#L1).',
                'External: <https://example.com> [site](https://example.com/a).',
                '```sh',
                '# a comment, not a heading; [not](a-link.md)',
                '```',
            ]);
            $document = new MarkdownDocument($markdown);
            $result = ReadmeLinkChecker::check($document, $base, self::OUT_OF_IMAGE);

            $this->assertSame(['doc', 'good-part'], $document->anchors(), 'The # line in the fence is not a heading.');
            $this->assertSame([
                'line 4: app/Gone.php#L1: file not found',
                'line 5: app/Thing.php#L5-L9: lines 5-9 outside the file (6 lines)',
                'line 6: app/Thing.php#L5-L4: lines 5-4 outside the file (6 lines)',
                'line 7: app/Thing.php#L1-L6: lines 1-6 do not contain `Thing::stop`',
                'line 8: app/Thing.php#run: not a #Lnn or #Lnn-Lmm line anchor on a file',
                'line 9: app/Thing.php#L5: line anchor on a link with no code span to check',
                'line 10: ../secret.txt: path leaves the repository',
                'line 11: #nowhere: no such heading',
            ], $result['problems']);
            $this->assertSame(['.kiro/specs/x.md', 'docker-compose.yml#L1'], $result['skipped']);
            $this->assertSame(['.kiro/', 'docker-compose.yml'], $result['skippedPrefixes']);
            $this->assertSame(14, $result['relative']);
            $this->assertSame(1, $result['external'], 'The <autolink> is not an inline link.');
        } finally {
            unlink("{$base}/app/Thing.php");
            rmdir("{$base}/app");
            rmdir($base);
        }
    }

    /** The NFR-8 host-command rule on crafted sections: what it lets through and what it reports. */
    #[Group('req-9.1')]
    #[Group('req-nfr8')]
    public function test_9_1_nfr8_self_test_host_command_rule(): void
    {
        $allowed = new MarkdownDocument(implode("\n", [
            '```sh',
            'git clone <repo-url> app',
            'cd app',
            'APP_PORT=8080 docker compose up --build --wait   # comment; with a separator',
            "docker compose logs app | grep '\"channel\":\"security\"'",
            '```',
            '```powershell',
            '$env:APP_PORT = "8080"',
            "docker compose logs app | Select-String '\"a|b\"'",
            '```',
            'Inline `docker compose run --rm app php artisan db:seed` is fine.',
        ]));
        $this->assertSame([], $this->hostCommandProblems($allowed));

        $refused = new MarkdownDocument(implode("\n", [
            '```sh',
            'composer install',
            'docker compose build && php artisan test',
            'npm ci; docker compose up',
            'docker compose logs | php -r "echo 1;"',
            'export COMPOSE_FILE=a.yml',
            '```',
            'Then run `php artisan migrate` or `npm run dev`.',
        ]));
        $this->assertSame([
            '`composer install`: runs `composer` on the host',
            '`docker compose build && php artisan test`: runs `php` on the host',
            '`npm ci; docker compose up`: runs `npm` on the host',
            '`docker compose logs | php -r "echo 1;"`: runs `php` on the host',
            '`export COMPOSE_FILE=a.yml`: runs `export` on the host',
            '`php artisan migrate`: runs `php` on the host',
            '`npm run dev`: runs `npm` on the host',
        ], $this->hostCommandProblems($refused));
    }

    private function readme(): MarkdownDocument
    {
        $path = base_path('README.md');
        $this->assertFileExists($path);

        return new MarkdownDocument((string) file_get_contents($path));
    }

    private function protection(string $titlePattern): MarkdownDocument
    {
        return $this->readme()->section(2, '/\AHow each protection works\z/')->section(3, $titlePattern);
    }

    /**
     * The numbered steps of a section, keyed by number.
     *
     * @return array<int, MarkdownDocument>
     */
    private function numberedSteps(string $markdown): array
    {
        $chunks = preg_split('/^(?=\d+\. )/m', $markdown) ?: [];
        array_shift($chunks);

        $steps = [];
        foreach ($chunks as $chunk) {
            $steps[(int) $chunk] = new MarkdownDocument($chunk);
        }

        return $steps;
    }

    /**
     * Every command line in the fenced blocks, trimmed, without comment lines.
     *
     * @return list<string>
     */
    private function commands(MarkdownDocument $document): array
    {
        $commands = [];
        foreach ($document->fences() as $fence) {
            foreach ($fence['lines'] as $line) {
                $line = trim($line);
                if ($line !== '' && ! str_starts_with($line, '#')) {
                    $commands[] = $line;
                }
            }
        }

        return $commands;
    }

    private function commandStartingWith(MarkdownDocument $document, string $prefix): ?string
    {
        foreach ($this->commands($document) as $command) {
            if (str_starts_with($command, $prefix)) {
                return $command;
            }
        }

        return null;
    }

    /**
     * NFR-8: every command in the section's fenced blocks starts a host program from HOST_PROGRAMS
     * (or a shell built-in, or a variable assignment); a pipe may only feed a PIPE_FILTERS program.
     * Inline code spans that start with a NOT_ON_HOST program are reported too. `php` as an
     * argument of `docker compose run` runs in a container and is fine.
     *
     * @return list<string>
     */
    private function hostCommandProblems(MarkdownDocument $section): array
    {
        $problems = [];
        foreach ($this->commands($section) as $command) {
            // Quoted text and comments cannot start a command.
            $code = (string) preg_replace(['/\'[^\']*\'/', '/"[^"]*"/'], ["''", '""'], $command);
            $code = trim((string) preg_replace('/(?:\A|\s)#.*\z/', '', $code));

            $parts = preg_split('/\s*(\|\||&&|;|\|)\s*/', $code, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
            $separator = null;
            foreach ($parts as $k => $part) {
                if ($k % 2 === 1) {
                    $separator = $part;

                    continue;
                }

                if ($part === '' || preg_match('/\A\$env:\w+\s*=/i', $part) === 1) {
                    continue;
                }

                $part = (string) preg_replace('/\A(?:[A-Za-z_]\w*=\S*\s+)+/', '', $part);
                $program = (string) strtok($part, " \t");
                $allowed = $separator === '|' ? self::PIPE_FILTERS : [...self::HOST_PROGRAMS, ...self::SHELL_BUILTINS];

                if (! in_array($program, $allowed, true)) {
                    $problems[] = "`{$command}`: runs `{$program}` on the host";
                }
            }
        }

        foreach ($section->codeSpans() as $span) {
            $program = (string) strtok(trim($span), " \t");
            if (in_array(strtolower($program), self::NOT_ON_HOST, true)) {
                $problems[] = "`{$span}`: runs `{$program}` on the host";
            }
        }

        return $problems;
    }

    /**
     * The section's links into the repository, with the path (no anchor) and the first code span.
     *
     * @return list<array{path: string, symbol: ?string, target: string}>
     */
    private function codeLinks(MarkdownDocument $section): array
    {
        $links = [];
        foreach ($section->links() as ['text' => $text, 'target' => $target]) {
            if (str_starts_with($target, '#') || preg_match('/\A[a-z][a-z0-9+.-]*:/i', $target) === 1) {
                continue;
            }

            $links[] = [
                'path' => explode('#', $target, 2)[0],
                'symbol' => preg_match('/`([^`]+)`/', $text, $code) === 1 ? $code[1] : null,
                'target' => $target,
            ];
        }

        return $links;
    }

    /**
     * The index of the first link to this path (an exact path, or a #regex#) whose code span
     * contains the symbol; fails when there is none or the file does not exist.
     *
     * @param  list<array{path: string, symbol: ?string, target: string}>  $links
     */
    private function linkPosition(array $links, string $path, ?string $symbol = null): int
    {
        foreach ($links as $i => $link) {
            $pathMatches = str_starts_with($path, '#') ? preg_match($path, $link['path']) === 1 : $link['path'] === $path;
            if ($pathMatches && ($symbol === null || str_contains((string) $link['symbol'], $symbol))) {
                $this->assertFileExists(base_path($link['path']));

                return $i;
            }
        }

        $this->fail(sprintf('No link to %s%s. Links: %s', $path, $symbol === null ? '' : " with `{$symbol}`", implode(', ', array_column($links, 'target'))));
    }

    /** @return list<string> the top-level "- " bullets of a block, continuation lines joined */
    private function bullets(string $block): array
    {
        $bullets = preg_split('/^- /m', $block) ?: [];
        array_shift($bullets);

        return array_map(static fn (string $bullet): string => trim((string) preg_replace('/\s*\n\s*/', ' ', $bullet)), $bullets);
    }
}
