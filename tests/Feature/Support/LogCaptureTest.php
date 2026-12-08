<?php

namespace Tests\Feature\Support;

use Illuminate\Support\Facades\Log;
use Monolog\Handler\NullHandler;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Support\ImageFixtures;
use Tests\Support\LogCapture;
use Tests\TestCase;

/**
 * Self-checks for LogCapture (design.md TS6, NFR-4c and NFR-5).
 */
#[Group('support')]
final class LogCaptureTest extends TestCase
{
    public function test_ts6_captures_default_channel_records_with_context(): void
    {
        $logs = LogCapture::start(['default']);

        Log::warning('probe.message', ['user_id' => 7, 'reason' => 'probe']);

        $this->assertSame(['default'], $logs->capturedChannels());
        $this->assertCount(1, $logs->recordsWithMessage('default', 'probe.message', fn (array $context) => $context['user_id'] === 7));
        $this->assertStringContainsString('"reason":"probe"', $logs->serialized('default'));
    }

    public function test_ts6_captures_exception_reports(): void
    {
        $logs = LogCapture::start(['default']);

        report(new RuntimeException('report-probe '.ImageFixtures::MARKER));

        $this->assertCount(1, $logs->records('default'));
        $this->assertStringContainsString(ImageFixtures::MARKER, $logs->serialized());
        $this->assertStringContainsString(RuntimeException::class, $logs->serialized());
    }

    /** The security channel does not exist until task 4; a missing channel is skipped, never resolved. */
    public function test_ts6_tolerates_channels_that_are_not_configured(): void
    {
        $emergencyLog = storage_path('logs/laravel.log');
        $before = is_file($emergencyLog) ? filesize($emergencyLog) : null;

        $logs = LogCapture::start(['default', 'minertest-no-such-channel']);
        Log::info('still captured');

        $this->assertSame(['default'], $logs->capturedChannels());
        $this->assertSame(['minertest-no-such-channel'], $logs->missingChannels());
        $this->assertSame([], $logs->records('minertest-no-such-channel'));
        $this->assertCount(1, $logs->records());

        clearstatcache();
        $this->assertSame($before, is_file($emergencyLog) ? filesize($emergencyLog) : null, 'The emergency logger was not used.');

        $defaults = LogCapture::start();
        $this->assertContains('default', $defaults->capturedChannels());
        $this->assertSame(
            config('logging.channels.security') === null ? ['security'] : [],
            $defaults->missingChannels(),
        );
    }

    public function test_ts6_captures_a_configured_security_channel(): void
    {
        config(['logging.channels.minertest-security' => ['driver' => 'monolog', 'handler' => NullHandler::class]]);

        $logs = LogCapture::start(['default', 'minertest-security']);
        Log::channel('minertest-security')->warning('miner.access_denied', ['user_id' => 1, 'reason' => 'not_owner']);

        $this->assertSame(['default', 'minertest-security'], $logs->capturedChannels());
        $this->assertCount(1, $logs->recordsWithMessage('minertest-security', 'miner.access_denied'));
        $this->assertSame([], $logs->records('default'));
    }

    public function test_ts6_nothing_contains_fails_when_a_value_was_logged_even_if_json_escapes_it(): void
    {
        $logs = LogCapture::start(['default']);
        $secret = 'p"ass\\word/'.ImageFixtures::MARKER;

        Log::info('login.failed', ['attempt' => ['password' => $secret]]);

        $logs->assertNothingContains('never-logged-value');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('A log record contains a value that must never be logged.');

        $logs->assertNothingContains($secret);
    }
}
