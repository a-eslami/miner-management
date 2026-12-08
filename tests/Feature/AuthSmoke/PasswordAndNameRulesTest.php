<?php

namespace Tests\Feature\AuthSmoke;

use App\Rules\NotCommonPassword;
use App\Rules\PlainText;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

/**
 * Task 5: the NotCommonPassword and PlainText rules on their own, and the bundled list with its
 * licence notice (10.9, 10.10, ADR-35). Task 6a replaced the list with the SecLists top-1,000,000
 * list filtered to entries of 12 or more characters.
 */
final class PasswordAndNameRulesTest extends TestCase
{
    private const SECLISTS_COMMIT = '3c739ce9a4d12916fad711ff0ec2dedbce0d12a1';

    private const SECLISTS_FILE = 'Passwords/Common-Credentials/xato-net-10-million-passwords-1000000.txt';

    /** The entry count recorded in the licence notice (task 6a). */
    private const ENTRIES = 46_146;

    #[Group('req-10.9')]
    public function test_10_9_bundled_list_is_the_seclists_top_million_filtered_to_12_or_more_characters(): void
    {
        $path = resource_path(NotCommonPassword::LIST);
        $contents = (string) file_get_contents($path);
        $lines = explode("\n", rtrim($contents, "\n"));
        $lengths = array_map(static fn (string $line): int => mb_strlen($line, 'UTF-8'), $lines);

        $this->assertStringNotContainsString("\r", $contents, 'LF line endings only.');
        $this->assertStringEndsWith("\n", $contents);
        $this->assertNotContains('', $lines, 'No blank lines.');
        $this->assertCount(self::ENTRIES, $lines);
        $this->assertGreaterThan(1_000, count($lines));
        $this->assertSame(12, min($lengths), 'Every entry is at least 12 characters, the minimum password length.');
        $this->assertSame(39, max($lengths));
        $this->assertSame(['123qweasdzxc', '1qaz2wsx3edc', 'q1w2e3r4t5y6'], array_slice($lines, 0, 3), 'Most common first.');

        // Deduplicated case-insensitively, as the rule compares; one set entry per line.
        $lowered = array_map(static fn (string $line): string => mb_strtolower($line, 'UTF-8'), $lines);
        $this->assertCount(count($lines), array_unique($lowered));

        $passwords = NotCommonPassword::passwords();
        $this->assertCount(self::ENTRIES, $passwords);
        $this->assertArrayHasKey('unbelievable', $passwords);
        $this->assertArrayNotHasKey('password', $passwords, 'Shorter entries were filtered out; the length rule refuses them.');
    }

    #[Group('req-10.9')]
    public function test_10_9_licence_notice_names_the_source_url_commit_filter_and_mit_licence(): void
    {
        $notice = (string) file_get_contents(resource_path('security/COMMON-PASSWORDS-LICENSE.md'));

        $this->assertStringContainsString('https://github.com/danielmiessler/SecLists', $notice);
        $this->assertStringContainsString(
            'https://raw.githubusercontent.com/danielmiessler/SecLists/'.self::SECLISTS_COMMIT.'/'.self::SECLISTS_FILE,
            $notice,
        );
        $this->assertStringContainsString("mb_strlen(\$line, 'UTF-8') >= 12", $notice, 'The filter is recorded.');
        $this->assertStringContainsString(number_format(self::ENTRIES).' entries', $notice);
        $this->assertStringContainsString('MIT License', $notice);
        $this->assertStringContainsString('Copyright (c) 2018 Daniel Miessler', $notice);
        $this->assertStringContainsString('Permission is hereby granted, free of charge', $notice);
        $this->assertStringContainsString(hash_file('sha256', resource_path(NotCommonPassword::LIST)), $notice, 'The checksum matches the bundled file.');
    }

    #[Group('req-10.9')]
    public function test_10_9_rule_matches_case_insensitively_and_passes_other_passwords(): void
    {
        foreach (['unbelievable', 'Unbelievable', 'QWERTYQWERTY', 'LeaveMeAlone', 'Password1234'] as $common) {
            $this->assertTrue($this->fails(new NotCommonPassword, $common), $common);
        }

        foreach (['violet-anchor-47-maple', 'password1234567', ' unbelievable', 'unbelievable '] as $uncommon) {
            $this->assertFalse($this->fails(new NotCommonPassword, $uncommon), $uncommon);
        }

        $this->assertFalse($this->fails(new NotCommonPassword, ['unbelievable']), 'Other types are left to the "string" rule.');
    }

    #[Group('req-10.9')]
    public function test_10_9_a_missing_or_empty_list_is_an_error_not_a_pass(): void
    {
        $directory = sys_get_temp_dir().'/minertest-common-'.bin2hex(random_bytes(6));
        mkdir($directory, 0700, true);
        $this->beforeApplicationDestroyed(function () use ($directory): void {
            array_map('unlink', glob($directory.'/*') ?: []);
            rmdir($directory);
        });

        file_put_contents($directory.'/crlf.txt', "Alpha\r\n\r\nbeta\r\n\n");
        $this->assertSame(['alpha' => true, 'beta' => true], NotCommonPassword::load($directory.'/crlf.txt'));

        // "Å" is C3 85 in UTF-8: byte 0x85 must not end a line.
        file_put_contents($directory.'/utf8.txt', "Åsa-lösenord\nzoë\n");
        $this->assertSame(['åsa-lösenord' => true, 'zoë' => true], NotCommonPassword::load($directory.'/utf8.txt'));

        file_put_contents($directory.'/empty.txt', "\n\n");

        foreach (['/missing.txt', '/empty.txt'] as $file) {
            try {
                NotCommonPassword::load($directory.$file);
                $this->fail($file.': no exception');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('common-password list', $e->getMessage());
            }
        }
    }

    #[Group('req-10.10')]
    public function test_10_10_plain_text_refuses_every_control_and_bidirectional_character(): void
    {
        $refused = array_merge(range(0x00, 0x1F), range(0x7F, 0x9F), [0x061C, 0x200E, 0x200F], range(0x202A, 0x202E), range(0x2066, 0x2069));

        foreach ($refused as $codePoint) {
            $this->assertTrue($this->fails(new PlainText, 'ab'.mb_chr($codePoint, 'UTF-8').'cd'), sprintf('U+%04X', $codePoint));
        }

        $this->assertTrue($this->fails(new PlainText, "ab\xC3cd"), 'Invalid UTF-8 cannot be checked, so it is refused.');
    }

    #[Group('req-10.10')]
    public function test_10_10_plain_text_accepts_ordinary_text_in_any_script(): void
    {
        // U+200D (zero-width joiner, inside the emoji) and U+00A0 (no-break space) are not on the list.
        foreach (['Alice', 'José Müller-Øster', "Zoë O'Brien", '李小龍', 'محمد علي', "rig\u{00A0}7", "dev \u{1F469}\u{200D}\u{1F4BB}"] as $text) {
            $this->assertFalse($this->fails(new PlainText, $text), $text);
        }

        $this->assertFalse($this->fails(new PlainText, 42), 'Other types are left to the "string" rule.');
    }

    private function fails(object $rule, mixed $value): bool
    {
        return Validator::make(['field' => $value], ['field' => [$rule]])->fails();
    }
}
