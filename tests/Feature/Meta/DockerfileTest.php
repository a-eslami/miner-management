<?php

namespace Tests\Feature\Meta;

use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * NFR-12 and 10.1 (task F5, review finding M3): structural checks of the Dockerfile, read from the
 * test image. The Dockerfile is in the build context (.dockerignore does not exclude it) and the
 * vendor stage copies the whole tree, so it is at base_path('Dockerfile'); a missing file fails.
 *
 *  - every external base image is written literally as name:tag@sha256:<64 hex>, never via ARG;
 *  - the expected stages exist;
 *  - app and test run as the user "app" (test inherits app's USER and sets none of its own);
 *  - the app stage copies neither composer nor the vendor-dev output;
 *  - php-base purges the build toolchain and asserts that no compiler, make or curl is left;
 *  - composer.lock and package-lock.json are committed next to composer.json and package.json.
 */
final class DockerfileTest extends TestCase
{
    private const STAGES = ['php-base', 'build-tools', 'vendor', 'vendor-dev', 'assets', 'app', 'test', 'web'];

    private const PINNED_IMAGE = '~\A[a-z0-9][a-z0-9._/-]*:[A-Za-z0-9][A-Za-z0-9._-]*@sha256:[0-9a-f]{64}\z~';

    #[Group('req-nfr12')]
    #[Group('req-10.1')]
    public function test_nfr12_every_external_base_image_is_pinned_literally_by_digest(): void
    {
        $stages = self::stages($this->dockerfile());
        $external = array_values(array_filter($stages, static fn (array $stage): bool => $stage['external']));

        $this->assertGreaterThanOrEqual(3, count($external), 'Control: php, node and nginx bases are external.');
        $this->assertSame([], self::unpinnedBaseImages($stages), 'Base images not pinned literally by digest.');
    }

    #[Group('req-nfr12')]
    #[Group('req-10.1')]
    public function test_nfr12_stages_exist_and_app_and_test_run_as_app(): void
    {
        $stages = self::stages($this->dockerfile());
        $names = array_column($stages, 'name');

        foreach (self::STAGES as $stage) {
            $this->assertContains($stage, $names, "Stage {$stage} exists.");
        }

        $this->assertSame('app', self::effectiveUser($stages, 'app'), 'The app stage runs as the user app.');
        $this->assertSame('app', self::effectiveUser($stages, 'test'), 'The test stage runs as the user app.');
        $this->assertSame('app', self::stage($stages, 'test')['base'], 'test is built FROM app.');
    }

    #[Group('req-nfr12')]
    #[Group('req-10.1')]
    public function test_nfr12_app_stage_holds_no_composer_or_dev_dependencies(): void
    {
        $app = self::stage(self::stages($this->dockerfile()), 'app');
        $copies = array_values(array_filter($app['instructions'], static fn (string $line): bool => str_starts_with($line, 'COPY ')));

        $this->assertNotSame([], $copies, 'Control: the app stage has COPY instructions.');
        foreach ($copies as $copy) {
            $this->assertDoesNotMatchRegularExpression('/--from=(composer|build-tools|vendor-dev)\b/', $copy, "app stage: {$copy}");
            $this->assertStringNotContainsString('/usr/bin/composer', $copy, "app stage: {$copy}");
        }
        $this->assertSame('php-base', $app['base'], 'app is built FROM the runtime-only php-base.');
    }

    #[Group('req-nfr12')]
    public function test_nfr12_php_base_purges_the_build_toolchain_and_asserts_it_is_gone(): void
    {
        $phpBase = implode("\n", self::stage(self::stages($this->dockerfile()), 'php-base')['instructions']);

        $this->assertStringContainsString('apt-get purge -y --auto-remove', $phpBase);
        $this->assertMatchesRegularExpression('/for tool in gcc cc g\+\+ make curl; do/', $phpBase);
        $this->assertStringContainsString('build tool still present', $phpBase);
        $this->assertStringContainsString('exit 1', $phpBase);
    }

    #[Group('req-nfr12')]
    public function test_nfr12_lockfiles_are_committed(): void
    {
        foreach (['composer.lock' => 'composer.json', 'package-lock.json' => 'package.json'] as $lock => $manifest) {
            $this->assertFileExists(base_path($manifest));
            $this->assertFileExists(base_path($lock));
            $this->assertNotNull(json_decode((string) file_get_contents(base_path($lock)), true), "{$lock} is valid JSON.");
        }
    }

    /** The checker on a crafted Dockerfile: ARG-based, tag-only and digest-only bases are reported. */
    #[Group('req-nfr12')]
    public function test_nfr12_self_test_reports_unpinned_base_images(): void
    {
        $digest = str_repeat('a1', 32);
        $stages = self::stages(implode("\n", [
            'ARG PHP_IMAGE=php:8.4@sha256:'.$digest,
            "FROM php:8.4-fpm@sha256:{$digest} AS good",
            'FROM ${PHP_IMAGE} AS from-arg',
            'FROM node:24 AS tag-only',
            "from nginx@sha256:{$digest} as digest-only",
            "FROM --platform=linux/amd64 alpine:3.22@sha256:{$digest} AS with-flag",
            'FROM good AS child',
            'USER app',
            'FROM child AS grandchild',
            'RUN echo \\',
            '    continued',
        ]));

        $this->assertSame(['good', 'from-arg', 'tag-only', 'digest-only', 'with-flag', 'child', 'grandchild'], array_column($stages, 'name'));
        $this->assertSame(['${PHP_IMAGE}', 'node:24', "nginx@sha256:{$digest}"], self::unpinnedBaseImages($stages));
        $this->assertFalse(self::stage($stages, 'child')['external'], 'A FROM naming an earlier stage is not external.');
        $this->assertSame('app', self::effectiveUser($stages, 'grandchild'), 'USER is inherited from the parent stage.');
        $this->assertNull(self::effectiveUser($stages, 'good'));
        $this->assertSame(['RUN echo continued'], self::stage($stages, 'grandchild')['instructions']);
    }

    private function dockerfile(): string
    {
        $path = base_path('Dockerfile');
        $this->assertFileExists($path, 'The Dockerfile is in the test image (not excluded by .dockerignore).');

        return (string) file_get_contents($path);
    }

    /**
     * The stages in order: name, base (image or earlier stage), whether the base is external, and
     * the stage's instructions with line continuations joined and comments dropped.
     *
     * @return list<array{name: string, base: string, external: bool, instructions: list<string>}>
     */
    private static function stages(string $dockerfile): array
    {
        $joined = (string) preg_replace('/[ \t]*\\\\[ \t]*\R(?:[ \t]*#[^\n]*\R)*[ \t]*/', ' ', $dockerfile);

        $stages = [];
        foreach (preg_split('/\R/', $joined) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (preg_match('/\AFROM\s+(?:--\S+\s+)*(\S+)(?:\s+AS\s+(\S+))?\s*\z/i', $line, $match) === 1) {
                $base = $match[1];
                $stages[] = [
                    'name' => $match[2] ?? (string) count($stages),
                    'base' => $base,
                    'external' => ! in_array($base, array_column($stages, 'name'), true),
                    'instructions' => [],
                ];

                continue;
            }

            if ($stages !== []) {
                $stages[count($stages) - 1]['instructions'][] = $line;
            }
        }

        return $stages;
    }

    /**
     * @param  list<array{name: string, base: string, external: bool, instructions: list<string>}>  $stages
     * @return list<string> the external bases not written as name:tag@sha256:<64 hex>
     */
    private static function unpinnedBaseImages(array $stages): array
    {
        $unpinned = [];
        foreach ($stages as $stage) {
            if ($stage['external'] && preg_match(self::PINNED_IMAGE, $stage['base']) !== 1) {
                $unpinned[] = $stage['base'];
            }
        }

        return $unpinned;
    }

    /**
     * @param  list<array{name: string, base: string, external: bool, instructions: list<string>}>  $stages
     * @return array{name: string, base: string, external: bool, instructions: list<string>}
     */
    private static function stage(array $stages, string $name): array
    {
        foreach ($stages as $stage) {
            if ($stage['name'] === $name) {
                return $stage;
            }
        }

        self::fail("No stage named {$name}.");
    }

    /**
     * The user a stage runs as: its last USER instruction, else its parent stage's (null when no
     * stage in the chain sets one).
     *
     * @param  list<array{name: string, base: string, external: bool, instructions: list<string>}>  $stages
     */
    private static function effectiveUser(array $stages, string $name): ?string
    {
        $stage = self::stage($stages, $name);
        foreach (array_reverse($stage['instructions']) as $instruction) {
            if (preg_match('/\AUSER\s+(\S+)/i', $instruction, $match) === 1) {
                return $match[1];
            }
        }

        return $stage['external'] ? null : self::effectiveUser($stages, $stage['base']);
    }
}
