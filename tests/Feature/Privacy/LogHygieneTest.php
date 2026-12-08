<?php

namespace Tests\Feature\Privacy;

use App\Support\SecurityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Support\ImageFixtures;
use Tests\Support\LogCapture;
use Tests\TestCase;
use Throwable;

/**
 * NFR-4c: logs never contain passwords, TOTP codes or secrets, recovery codes, session IDs or
 * uploaded file contents (task 15; design TS6 NFR-4c, traceability row NFR-4c logs).
 *
 * LogCapture sits on the default channel and the security channel, so it sees every record that
 * reaches Monolog, exception reports included. The whole PrivacyJourney runs under it; then the
 * serialised records are searched for every value the journey produced. Controls: the refused
 * upload's security record and the forced 500's exception report were both captured, so the
 * search ran over real records.
 *
 * zend.exception_ignore_args=On, which keeps argument values out of stack traces, is checked
 * separately by Tests\Feature\Meta\PlatformTest.
 */
final class LogHygieneTest extends TestCase
{
    use PrivacyJourney;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPrivacyJourney();
    }

    #[Group('req-nfr4')]
    #[Group('req-nfr4c')]
    public function test_nfr4_logs_hold_no_secrets_codes_session_ids_or_upload_bytes(): void
    {
        $logs = LogCapture::start();
        $this->assertSame(LogCapture::DEFAULT_CHANNELS, $logs->capturedChannels(), 'Both channels are captured.');

        $journey = $this->runPrivacyJourney();
        $user = $journey['user'];

        // Control: the refused upload wrote its security record, with IDs and a reason code only.
        $refused = $logs->recordsWithMessage(SecurityLog::CHANNEL, SecurityLog::UPLOAD_REJECTED);
        $this->assertCount(1, $refused, 'The refused upload was logged.');
        $this->assertSame($user->id, $refused[0]->context['user_id']);
        $this->assertSame('php_code', $refused[0]->context['reason']);

        // Control: the forced 500 was reported on the default channel, with its exception.
        $reports = array_values(array_filter(
            $logs->records('default'),
            static fn (LogRecord $record): bool => ($record->context['exception'] ?? null) instanceof RuntimeException
                && $record->context['exception']->getMessage() === self::JOURNEY_FAILURE,
        ));
        $this->assertCount(1, $reports, 'The forced 500 was reported.');
        $this->assertStringContainsString(self::JOURNEY_FAILURE, $logs->serialized('default'), 'The report, with its stack trace, is in the searched text.');

        // Control: the authentication events of the journey were logged too, so their records were
        // searched (a failed sign-in, the bad code, recovery code use, 2FA started and confirmed).
        foreach ([
            SecurityLog::LOGIN_FAILED,
            SecurityLog::TWO_FACTOR_FAILED,
            SecurityLog::RECOVERY_CODE_USED,
            SecurityLog::TWO_FACTOR_ENABLED,
            SecurityLog::TWO_FACTOR_CONFIRMED,
        ] as $event) {
            $this->assertNotEmpty($logs->recordsWithMessage(SecurityLog::CHANNEL, $event), "{$event} was logged.");
        }

        // The values the journey produced are real and complete.
        $this->assertGreaterThanOrEqual(9, count($journey['recovery_codes']), '8 codes, plus the one that replaced R.');
        $this->assertContains($journey['recovery_code'], $journey['recovery_codes']);
        $this->assertGreaterThanOrEqual(5, count($journey['session_ids']), 'Session IDs were collected.');
        $this->assertGreaterThanOrEqual(2, count($journey['remember_tokens']), 'The set remember token and the cycled ones.');
        $this->assertMatchesRegularExpression('/\A[A-Z2-7]{16,}\z/', $journey['secret']);

        // Uploaded bytes: each whole file, its base64 form, and every aligned 16-byte chunk, so any
        // copy of 31 or more consecutive bytes is found too. The stored, re-encoded picture as well.
        $bytes = [];
        foreach ([...$journey['uploads'], $journey['stored_picture']] as $file) {
            $this->assertGreaterThan(64, strlen($file));
            array_push($bytes, $file, base64_encode($file), ...str_split(substr($file, 0, intdiv(strlen($file), 16) * 16), 16));
        }
        $bytes = array_values(array_unique($bytes));

        $needles = [
            $journey['password'],
            $journey['wrong_password'],
            $journey['secret'],
            ...$journey['recovery_codes'],
            ...$journey['session_ids'],
            ...$journey['remember_tokens'],
            ImageFixtures::MARKER,
            '<?php',
            ...$bytes,
        ];
        $this->assertNotContains('', $needles);
        $logs->assertNothingContains(...$needles);

        // A text formatter (such as the stderr channel's) writes an exception's trace with
        // getTraceAsString(), which shows argument values unless PHP leaves them out. The frame
        // that received P, C2 and R must hold none of them (PHP cuts strings to 15 characters).
        $traces = '';
        foreach ($logs->records() as $record) {
            for ($exception = $record->context['exception'] ?? null; $exception instanceof Throwable; $exception = $exception->getPrevious()) {
                $traces .= $exception->getTraceAsString()."\n";
            }
        }
        $this->assertStringContainsString('failWithSubmittedValues(', $traces, 'Control: the trace has the frame that received the values.');
        foreach ([...$needles, substr($journey['password'], 0, 15), substr($journey['recovery_code'], 0, 15)] as $needle) {
            $this->assertStringNotContainsString($needle, $traces, 'An exception trace holds a value that must never be logged.');
        }

        // TOTP codes, valid and invalid. The search leaves out each record's time: its
        // microseconds are 6 wall-clock digits and could equal a code by chance.
        $untimed = (string) preg_replace('/"datetime":"[^"]*"/', '"datetime":""', $logs->serialized())."\n".$traces;
        $this->assertStringContainsString(self::JOURNEY_FAILURE, $untimed);

        foreach (['setup_code' => 'C1', 'challenge_code' => 'C2', 'bad_code' => 'X'] as $key => $label) {
            $this->assertMatchesRegularExpression('/\A[0-9]{6}\z/', $journey[$key], $label);
            $this->assertStringNotContainsString($journey[$key], $untimed, "A log record contains the TOTP code {$label}.");
        }
    }
}
