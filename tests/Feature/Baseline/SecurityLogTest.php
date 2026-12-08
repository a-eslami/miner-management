<?php

namespace Tests\Feature\Baseline;

use App\Models\User;
use App\Support\SecurityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger as Monolog;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\LogCapture;
use Tests\TestCase;

/**
 * Task 4: the `security` log channel and the SecurityLog API (NFR-5, NFR-4, NFR-11). The callers
 * (MinerPolicy, the pool-change limiter, the upload request) come in tasks 8-10.
 */
final class SecurityLogTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_IP = '203.0.113.9';

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->group(function () {
            Route::middleware('auth')->get('/__baseline/miners/{miner}', function (int $miner) {
                SecurityLog::record(SecurityLog::MINER_ACCESS_DENIED, 'not_owner', minerId: $miner);

                return 'logged';
            })->name('baseline.miners.show');

            Route::post('/__baseline/upload', function () {
                SecurityLog::record(SecurityLog::UPLOAD_REJECTED, ['max', 'mimes', 'max']);

                return 'logged';
            });

            Route::post('/__baseline/login', function () {
                SecurityLog::record(SecurityLog::LOGIN_FAILED, 'invalid_credentials', userId: 42);

                return 'logged';
            })->name('baseline.login');
        });
    }

    #[Group('req-nfr5')]
    public function test_nfr5_records_event_user_ip_route_method_and_reason_on_the_security_channel(): void
    {
        $user = User::factory()->create();
        $logs = LogCapture::start();

        $this->assertSame(['default', 'security'], $logs->capturedChannels(), 'The security channel is configured.');

        $this->actingAs($user)
            ->withServerVariables(['REMOTE_ADDR' => self::CLIENT_IP])
            ->get('/__baseline/miners/7', ['X-Forwarded-For' => '198.51.100.1'])
            ->assertOk();

        $records = $logs->recordsWithMessage('security', SecurityLog::MINER_ACCESS_DENIED);

        $this->assertCount(1, $records);
        $this->assertSame([
            'event' => 'miner.access_denied',
            'user_id' => $user->id,
            'ip' => self::CLIENT_IP,
            'route' => 'baseline.miners.show',
            'method' => 'GET',
            'reason' => 'not_owner',
            'miner_id' => 7,
        ], $records[0]->context);
        $this->assertSame(Level::Warning, $records[0]->level);
        $this->assertSame('security', $records[0]->channel);
        $this->assertSame('+00:00', $records[0]->datetime->format('P'), 'UTC time (NFR-11).');
        $this->assertSame([], $logs->records('default'), 'Nothing on the default channel.');
    }

    #[Group('req-nfr5')]
    #[Group('req-nfr11')]
    public function test_nfr5_context_holds_only_the_allowed_keys_and_codes(): void
    {
        $logs = LogCapture::start(['security']);

        $this->post('/__baseline/upload', ['picture' => 'raw-upload-bytes', 'password' => 'hunter2-secret'])->assertOk();
        $this->post('/__baseline/login', ['email' => 'unknown@example.com', 'password' => 'hunter2-secret'])->assertOk();

        $upload = $logs->recordsWithMessage('security', SecurityLog::UPLOAD_REJECTED);
        $login = $logs->recordsWithMessage('security', SecurityLog::LOGIN_FAILED);

        $this->assertCount(1, $upload);
        $this->assertCount(1, $login);
        $this->assertSame('max,mimes', $upload[0]->context['reason'], 'Several codes, each once.');
        $this->assertNull($upload[0]->context['user_id'], 'Nobody is signed in.');
        $this->assertSame('__baseline/upload', $upload[0]->context['route'], 'An unnamed route logs its URI pattern.');
        $this->assertSame(42, $login[0]->context['user_id'], 'The caller names the account when it exists.');
        $this->assertSame('POST', $login[0]->context['method']);

        foreach ($logs->records('security') as $record) {
            $this->assertSame([], array_diff(array_keys($record->context), SecurityLog::CONTEXT_KEYS));
            $this->assertSame([], $record->extra);
        }

        $logs->assertNothingContains('hunter2-secret', 'raw-upload-bytes', 'unknown@example.com');
    }

    #[Group('req-nfr4')]
    public function test_nfr4_unknown_events_and_reasons_are_refused_without_repeating_them(): void
    {
        $logs = LogCapture::start(['security']);

        foreach ([
            fn () => SecurityLog::record('hunter2-secret'),
            fn () => SecurityLog::record(SecurityLog::LOGIN_FAILED, 'hunter2-secret'),
            fn () => SecurityLog::record(SecurityLog::UPLOAD_REJECTED, ['max', 'hunter2-secret']),
        ] as $call) {
            try {
                $call();
                $this->fail('A value that is not a fixed code was accepted.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringNotContainsString('hunter2-secret', $e->getMessage());
            }
        }

        $this->assertSame([], $logs->records('security'), 'Nothing was written.');
    }

    /**
     * ADR-26: JSON lines, level warning. The tests send the stream to php://memory through
     * LOG_SECURITY_STREAM (phpunit.xml, TS8 F6); without that variable it is stderr.
     */
    #[Group('req-nfr5')]
    #[Group('req-nfr11')]
    public function test_nfr5_channel_writes_json_lines_to_stderr_outside_tests(): void
    {
        $logger = Log::channel('security')->getLogger();
        $this->assertInstanceOf(Monolog::class, $logger);

        $handler = $logger->getHandlers()[0];
        $this->assertInstanceOf(StreamHandler::class, $handler);
        $this->assertInstanceOf(JsonFormatter::class, $handler->getFormatter());
        $this->assertSame(Level::Warning, $handler->getLevel());
        $this->assertSame('php://memory', $handler->getUrl(), 'Silenced in tests.');

        $this->assertSame('php://stderr', $this->securityStreamWithoutTheTestVariable());

        $logs = LogCapture::start(['security']);
        $this->post('/__baseline/upload')->assertOk();
        $line = $handler->getFormatter()->format($logs->records('security')[0]);

        $this->assertStringEndsWith("\n", $line);
        $this->assertSame(1, substr_count($line, "\n"), 'One line per entry.');
        $decoded = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('upload.rejected', $decoded['message']);
        $this->assertSame('security', $decoded['channel']);
        $this->assertSame('WARNING', $decoded['level_name']);
        $this->assertSame('max,mimes', $decoded['context']['reason']);
    }

    /** config/logging.php's stream, read as if LOG_SECURITY_STREAM were not set. */
    private function securityStreamWithoutTheTestVariable(): string
    {
        $name = 'LOG_SECURITY_STREAM';
        $saved = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];

        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);

        try {
            return (require config_path('logging.php'))['channels']['security']['handler_with']['stream'];
        } finally {
            if ($saved[0] !== false) {
                putenv($name.'='.$saved[0]);
            }

            if ($saved[1] !== null) {
                $_ENV[$name] = $saved[1];
            }

            if ($saved[2] !== null) {
                $_SERVER[$name] = $saved[2];
            }
        }
    }
}
