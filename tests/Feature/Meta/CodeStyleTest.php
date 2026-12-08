<?php

namespace Tests\Feature\Meta;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * NFR-9: the code passes Laravel Pint with the default preset (task 15; design TS6 NFR-9,
 * traceability row NFR-9). The gate also runs `docker compose run --rm test vendor/bin/pint --test`.
 *
 * Pint runs as a child process through Symfony Process directly: Tests\TestCase fakes the Process
 * facade and refuses stray processes, which does not apply to a Symfony Process.
 */
final class CodeStyleTest extends TestCase
{
    #[Group('req-nfr9')]
    #[Group('quality')]
    public function test_nfr9_code_passes_pint(): void
    {
        // The default preset: no pint.json that could choose another preset or switch rules off.
        $this->assertFileDoesNotExist(base_path('pint.json'), 'Pint uses its default (laravel) preset.');
        $this->assertFileExists(base_path('vendor/bin/pint'));

        $process = new Process([PHP_BINARY, base_path('vendor/bin/pint'), '--test'], base_path(), null, null, 300);
        $process->run();

        $this->assertSame(
            0,
            $process->getExitCode(),
            "vendor/bin/pint --test found style issues:\n".$process->getOutput().$process->getErrorOutput(),
        );
    }
}
