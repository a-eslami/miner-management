<?php

namespace Tests\Feature\Meta;

use Dotenv\Dotenv;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\Group;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

/**
 * NFR-3 (no secrets in the repository) and the .env.example half of 10.1 (task 15; design TS6
 * NFR-3, traceability rows NFR-3 and 10.1, ADR-22, ADR-33).
 *
 * ADR-33: these checks read only files that are in the test image (.gitignore, .gitattributes,
 * .env.example, docker/ and the code). The compose files are not in the image, so the compose half
 * of 10.1 (debug off, database cache, file sessions, no APP_KEY in docker-compose.yml) and the
 * secret scan of the whole clone run at the verification gate with `docker compose config`.
 * README.md is not read: task 18 writes it.
 */
final class RepositoryHygieneTest extends TestCase
{
    /**
     * Top-level paths the scan leaves out: dependencies, runtime state (the key file lives in
     * storage/), and ignored build output. None of them is part of the repository.
     */
    private const SCAN_EXCLUDED = [
        '.git', 'vendor', 'node_modules', 'storage', 'bootstrap/cache', 'public/build', 'public/hot',
    ];

    /** Patterns that must not appear in any scanned file. */
    private const SECRET_PATTERNS = [
        'Laravel application key' => '~base64:[A-Za-z0-9+/]{43}=~',
        'private key header' => '~-{5}BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY(?: BLOCK)?-{5}~',
        'AWS access key ID' => '~\b(?:AKIA|ASIA)[0-9A-Z]{16}\b~',
        'GitHub token' => '~\b(?:gh[pousr]_[A-Za-z0-9]{36,}|github_pat_[A-Za-z0-9_]{22,})\b~',
    ];

    /** File names that hold keys, certificates, credentials or data, never committed. */
    private const SECRET_FILE_NAMES = '~(?:\.(?:pem|key|p12|pfx|jks|keystore|sqlite\d?|sqlite-\w+|db)|^id_(?:rsa|dsa|ecdsa|ed25519)|^auth\.json)$~i';

    #[Group('req-10.1')]
    public function test_10_1_env_example_has_safe_runtime_defaults(): void
    {
        $env = $this->envExample();

        $this->assertSame('false', $env['APP_DEBUG'] ?? null, 'Debug mode off.');
        $this->assertSame('database', $env['CACHE_STORE'] ?? null, 'The database cache store.');
        $this->assertSame('file', $env['SESSION_DRIVER'] ?? null, 'The file session driver.');
        $this->assertArrayHasKey('APP_KEY', $env);
        $this->assertSame('', $env['APP_KEY'], 'APP_KEY is empty: the key is created on first start.');
    }

    #[Group('req-nfr3')]
    public function test_nfr3_env_ignored_and_example_has_placeholders_only(): void
    {
        // .gitignore: every .env file is ignored except the example; so are SQLite files and keys.
        $rules = $this->gitignoreRules();
        $lines = array_column($rules, 'line');
        $this->assertContains('.env', $lines, '.gitignore has a .env line.');
        $this->assertContains('.env.*', $lines);
        $this->assertContains('!.env.example', $lines);
        $this->assertGreaterThan(
            array_search('.env.*', $lines, true),
            array_search('!.env.example', $lines, true),
            '!.env.example comes after .env.*, so it wins.',
        );

        foreach ([
            '.env', '.env.local', '.env.production', '.env.testing', '.env.backup', 'docker/.env',
            'database/database.sqlite', 'database/database.sqlite-journal', 'storage/database/database.sqlite',
            'storage/app.key', 'storage/oauth-private.key', 'auth.json',
        ] as $path) {
            $this->assertTrue($this->isIgnored($rules, $path), "{$path} is ignored by .gitignore.");
        }

        foreach ([
            '.env.example', '.gitignore', 'composer.json', 'app/Models/User.php', 'docker/entrypoint.sh',
            'database/migrations/0001_01_01_000000_create_users_table.php', 'tests/Feature/Meta/RepositoryHygieneTest.php',
        ] as $path) {
            $this->assertFalse($this->isIgnored($rules, $path), "Control: {$path} is not ignored.");
        }

        // .env.example: no key, and every secret-like value is empty or a placeholder. Commented
        // examples (# DB_PASSWORD=) are held to the same rule.
        $env = $this->envExample();
        $this->assertSame('', $env['APP_KEY'] ?? null, '.env.example has APP_KEY= empty.');

        $raw = (string) file_get_contents(base_path('.env.example'));
        preg_match_all('/^[ \t]*#[ \t]*([A-Z][A-Z0-9_]*)=(.*)$/m', $raw, $commented, PREG_SET_ORDER);
        $values = $env;
        foreach ($commented as [, $name, $value]) {
            $values['# '.$name] = trim($value, " \t\"'");
        }

        $secretNames = array_filter(
            array_keys($values),
            static fn (string $name): bool => preg_match('/KEY|SECRET|PASSWORD|PASS\b|TOKEN|CREDENTIAL/', $name) === 1
                && ! str_ends_with($name, 'KEY_FILE'),
        );
        $this->assertContains('APP_KEY', $secretNames, 'Control: the filter finds the secrets.');
        $this->assertContains('AWS_SECRET_ACCESS_KEY', $secretNames);
        $this->assertContains('# DB_PASSWORD', $secretNames);

        foreach ($secretNames as $name) {
            $this->assertContains($values[$name], ['', 'null'], "{$name} in .env.example is empty or a placeholder.");
        }
    }

    #[Group('req-nfr3')]
    public function test_nfr3_no_app_key_or_credentials_in_repository(): void
    {
        // No environment file in the image other than the placeholder example.
        $this->assertFileDoesNotExist(base_path('.env'));
        $envFiles = array_values(array_filter(
            (array) scandir(base_path()),
            static fn (mixed $name): bool => is_string($name) && str_starts_with($name, '.env'),
        ));
        $this->assertSame(['.env.example'], $envFiles, 'The only environment file is .env.example.');

        // The patterns find what they are meant to find (built at run time, so this file stays clean).
        $samples = [
            'Laravel application key' => 'APP_KEY=base64:'.base64_encode(random_bytes(32)),
            'private key header' => str_repeat('-', 5).'BEGIN OPENSSH PRIVATE KEY'.str_repeat('-', 5),
            'AWS access key ID' => 'aws_access_key_id = AKIA'.strtoupper(bin2hex(random_bytes(8))),
            'GitHub token' => 'token: ghp_'.bin2hex(random_bytes(18)),
        ];
        foreach (self::SECRET_PATTERNS as $label => $pattern) {
            $this->assertMatchesRegularExpression($pattern, $samples[$label], "Control: the {$label} pattern matches a sample.");
        }

        // The key this process runs with, and its raw base64 part, must be in no file either.
        $appKey = (string) config('app.key');
        $this->assertNotSame('', $appKey, 'Precondition: an app key is configured.');
        $keyNeedles = array_values(array_unique(array_filter([$appKey, str_starts_with($appKey, 'base64:') ? substr($appKey, 7) : null])));

        $files = $this->scannedFiles();

        // Control: the scan covers the code, the configuration and the files ADR-33 names.
        foreach (['.env.example', '.gitignore', '.gitattributes', 'composer.json', 'config/app.php', 'docker/entrypoint.sh', 'docker/php/app.ini', 'tests/bootstrap.php', 'tests/Feature/Meta/RepositoryHygieneTest.php'] as $expected) {
            $this->assertContains($expected, $files, "The scan reads {$expected}.");
        }
        $this->assertGreaterThan(100, count($files));

        $findings = [];
        foreach ($files as $relative) {
            if (preg_match(self::SECRET_FILE_NAMES, basename($relative)) === 1) {
                $findings[] = "{$relative}: a key, credential or database file";
            }

            $content = file_get_contents(base_path($relative));
            if ($content === false) {
                continue;
            }

            foreach (self::SECRET_PATTERNS as $label => $pattern) {
                if (preg_match($pattern, $content) === 1) {
                    $findings[] = "{$relative}: {$label}";
                }
            }

            foreach ($keyNeedles as $needle) {
                if (str_contains($content, $needle)) {
                    $findings[] = "{$relative}: the running application key";
                }
            }
        }

        $this->assertSame([], $findings, 'Secrets found in the repository files.');
    }

    /** @return array<string, string|null> .env.example as Dotenv reads it */
    private function envExample(): array
    {
        $path = base_path('.env.example');
        $this->assertFileExists($path);

        return Dotenv::parse((string) file_get_contents($path));
    }

    /**
     * Every readable regular file under the base path, as a path relative to it with forward
     * slashes, outside SCAN_EXCLUDED. Dot files are included; links are not followed.
     *
     * @return list<string>
     */
    private function scannedFiles(): array
    {
        $base = rtrim(str_replace('\\', '/', base_path()), '/');

        $directories = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
            static function (SplFileInfo $file) use ($base): bool {
                if ($file->isLink()) {
                    return false;
                }

                $relative = substr(str_replace('\\', '/', $file->getPathname()), strlen($base) + 1);

                return ! in_array($relative, self::SCAN_EXCLUDED, true);
            },
        );

        $files = [];
        foreach (new RecursiveIteratorIterator($directories) as $file) {
            /** @var SplFileInfo $file */
            if ($file->isFile() && $file->isReadable()) {
                $files[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($base) + 1);
            }
        }

        sort($files);

        return $files;
    }

    /**
     * The .gitignore rules in order.
     *
     * @return list<array{line: string, negated: bool, pattern: string, anchored: bool, directory: bool}>
     */
    private function gitignoreRules(): array
    {
        $path = base_path('.gitignore');
        $this->assertFileExists($path);

        $rules = [];
        foreach (preg_split('/\R/', (string) file_get_contents($path)) ?: [] as $line) {
            $line = rtrim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $negated = str_starts_with($line, '!');
            $pattern = $negated ? substr($line, 1) : $line;
            $directory = str_ends_with($pattern, '/');
            $pattern = rtrim($pattern, '/');
            $anchored = str_contains($pattern, '/');
            $pattern = ltrim($pattern, '/');

            $rules[] = compact('line', 'negated', 'pattern', 'anchored', 'directory');
        }

        return $rules;
    }

    /**
     * Whether git would ignore the file at this repository path: the last matching rule wins. A
     * pattern with a slash matches from the root; one without matches any path segment. A
     * directory pattern matches the file's parent directories only. This covers the pattern forms
     * the project's .gitignore uses (no "**" and no escapes).
     *
     * @param  list<array{line: string, negated: bool, pattern: string, anchored: bool, directory: bool}>  $rules
     */
    private function isIgnored(array $rules, string $path): bool
    {
        $segments = explode('/', $path);
        $prefixes = [];
        for ($i = 1; $i <= count($segments); $i++) {
            $prefixes[] = ['path' => implode('/', array_slice($segments, 0, $i)), 'name' => $segments[$i - 1], 'file' => $i === count($segments)];
        }

        $ignored = false;
        foreach ($rules as $rule) {
            foreach ($prefixes as $prefix) {
                if ($rule['directory'] && $prefix['file']) {
                    continue;
                }

                $subject = $rule['anchored'] ? $prefix['path'] : $prefix['name'];
                if (fnmatch($rule['pattern'], $subject, FNM_PATHNAME)) {
                    $ignored = ! $rule['negated'];
                    break;
                }
            }
        }

        return $ignored;
    }
}
