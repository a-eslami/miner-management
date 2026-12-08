<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Log;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Logger as Monolog;
use Monolog\LogRecord;
use PHPUnit\Framework\Assert;
use Throwable;

/**
 * Captures everything that reaches Monolog on the given channels, including exception reports
 * (design.md TS6, NFR-4c and NFR-5). Use it inside a test, after the application has booted:
 *
 *     $logs = LogCapture::start();            // the default channel and "security"
 *     ...
 *     $logs->assertNothingContains($password, $secret);
 *
 * A channel that is not configured is skipped and listed by missingChannels(); it is never
 * resolved, because resolving an unknown channel makes Laravel fall back to its emergency logger,
 * which writes to storage/logs/laravel.log (Illuminate\Log\LogManager::get).
 */
final class LogCapture
{
    public const DEFAULT_CHANNELS = ['default', 'security'];

    /**
     * @param  array<string, TestHandler>  $handlers  keyed by the requested channel name
     * @param  list<string>  $missing
     */
    private function __construct(private readonly array $handlers, private readonly array $missing) {}

    /**
     * Push a TestHandler onto each channel. "default" means the configured default channel.
     *
     * @param  list<string>  $channels
     */
    public static function start(array $channels = self::DEFAULT_CHANNELS): self
    {
        $handlers = [];
        $missing = [];

        foreach ($channels as $channel) {
            if ($channel === 'default') {
                // LOG_CHANNEL=null arrives as PHP null; LogManager::parseDriver() then uses the
                // "null" channel while running unit tests. driver() applies the same rule.
                $logger = Log::driver()->getLogger();
            } elseif (is_array(config('logging.channels.'.$channel))) {
                $logger = Log::channel($channel)->getLogger();
            } else {
                $missing[] = $channel;

                continue;
            }

            if (! $logger instanceof Monolog) {
                $missing[] = $channel;

                continue;
            }

            $handler = new TestHandler;
            $logger->pushHandler($handler);
            $handlers[$channel] = $handler;
        }

        return new self($handlers, $missing);
    }

    /** @return list<string> the channels being captured */
    public function capturedChannels(): array
    {
        return array_keys($this->handlers);
    }

    /** @return list<string> requested channels that are not configured */
    public function missingChannels(): array
    {
        return $this->missing;
    }

    /** @return list<LogRecord> */
    public function records(?string $channel = null): array
    {
        $records = [];

        foreach ($this->handlers as $name => $handler) {
            if ($channel === null || $channel === $name) {
                array_push($records, ...$handler->getRecords());
            }
        }

        return $records;
    }

    /**
     * The captured records as a JSON log would hold them (Monolog JsonFormatter with stack traces),
     * followed by every raw string in their messages, contexts, extras and exception messages, so
     * that JSON escaping cannot hide a value from a "contains nothing" check.
     */
    public function serialized(?string $channel = null): string
    {
        $records = $this->records($channel);

        if ($records === []) {
            return '';
        }

        $json = (new JsonFormatter(JsonFormatter::BATCH_MODE_NEWLINES, true, false, true))->formatBatch($records);

        $strings = [];

        foreach ($records as $record) {
            self::collectStrings([$record->message, $record->context, $record->extra], $strings);
        }

        return $json."\n".implode("\n", $strings);
    }

    /** Fails if any captured record contains any of the needles (case-sensitive). */
    public function assertNothingContains(string ...$needles): void
    {
        $haystack = $this->serialized();

        foreach ($needles as $needle) {
            Assert::assertNotSame('', $needle, 'An empty needle would match everything.');
            Assert::assertStringNotContainsString($needle, $haystack, 'A log record contains a value that must never be logged.');
        }
    }

    /**
     * The records on a channel with exactly this message, optionally filtered by their context.
     *
     * @param  (callable(array<array-key, mixed>): bool)|null  $context
     * @return list<LogRecord>
     */
    public function recordsWithMessage(string $channel, string $message, ?callable $context = null): array
    {
        return array_values(array_filter(
            $this->records($channel),
            static fn (LogRecord $record): bool => $record->message === $message
                && ($context === null || $context($record->context)),
        ));
    }

    /**
     * @param  list<string>  $strings
     */
    private static function collectStrings(mixed $value, array &$strings, int $depth = 0): void
    {
        if ($depth > 10) {
            return;
        }

        if (is_string($value)) {
            $strings[] = $value;
        } elseif (is_array($value)) {
            foreach ($value as $key => $item) {
                self::collectStrings($key, $strings, $depth + 1);
                self::collectStrings($item, $strings, $depth + 1);
            }
        } elseif ($value instanceof Throwable) {
            $strings[] = $value::class.': '.$value->getMessage();
            self::collectStrings($value->getPrevious(), $strings, $depth + 1);
        } elseif ($value instanceof \Stringable) {
            $strings[] = (string) $value;
        } elseif ($value instanceof \JsonSerializable) {
            self::collectStrings($value->jsonSerialize(), $strings, $depth + 1);
        }
    }
}
