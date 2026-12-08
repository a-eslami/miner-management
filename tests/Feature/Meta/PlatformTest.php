<?php

namespace Tests\Feature\Meta;

use Exception;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ImageFixtures;
use Tests\Support\ImageInspector;
use Tests\TestCase;

/**
 * NFR-8: the PHP platform inside the Docker image has what the app needs, so the host needs
 * nothing but Docker. The test image is built FROM the app image and shares its php.ini
 * (docker/php/app.ini), so these checks describe the app runtime too.
 */
#[Group('req-nfr8')]
final class PlatformTest extends TestCase
{
    public function test_nfr8_gd_reads_and_writes_jpeg_png_and_webp(): void
    {
        $info = gd_info();

        $this->assertTrue($info['JPEG Support'], 'GD JPEG support');
        $this->assertTrue($info['PNG Support'], 'GD PNG support');
        $this->assertTrue($info['WebP Support'], 'GD WebP support');
        $this->assertSame(IMG_JPG | IMG_PNG | IMG_WEBP, imagetypes() & (IMG_JPG | IMG_PNG | IMG_WEBP));

        foreach (['jpeg' => ImageFixtures::jpeg(), 'png' => ImageFixtures::png(), 'webp' => ImageFixtures::webp()] as $format => $bytes) {
            $decoded = ImageInspector::decode($bytes);

            $this->assertSame($format, ImageInspector::format($bytes), "GD writes {$format}");
            $this->assertNotFalse($decoded['image'], "GD reads {$format}");
            $this->assertSame([], $decoded['warnings'], "GD reads {$format} without warnings");
        }
    }

    public function test_nfr8_passwords_are_hashed_with_argon2id(): void
    {
        $this->assertTrue(defined('PASSWORD_ARGON2ID'), 'PHP is built with Argon2id.');
        $this->assertSame('argon2id', config('hashing.driver'));

        $hash = Hash::make('correct horse battery staple');
        $info = password_get_info($hash);

        $this->assertSame('argon2id', $info['algoName']);
        $this->assertTrue(Hash::check('correct horse battery staple', $hash));
        $this->assertSame(
            ['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1],
            $info['options'],
            'The low-cost test parameters from phpunit.xml are in effect (ADR-34).',
        );
    }

    /** TD7, ADR-25: the PHP ceilings sit above the app's 2 MB rule, so the app's own error fires first. */
    public function test_nfr8_upload_limits_leave_room_for_the_app_size_rule(): void
    {
        $upload = ini_parse_quantity((string) ini_get('upload_max_filesize'));
        $post = ini_parse_quantity((string) ini_get('post_max_size'));

        $this->assertGreaterThanOrEqual(3 * 1024 * 1024, $upload, 'upload_max_filesize >= 3M');
        $this->assertGreaterThanOrEqual(4 * 1024 * 1024, $post, 'post_max_size >= 4M');
        $this->assertGreaterThan($upload, $post, 'post_max_size leaves room for the other form fields');
        $this->assertSame('10M', ini_get('upload_max_filesize'), 'docker/php/app.ini value');
        $this->assertSame('12M', ini_get('post_max_size'), 'docker/php/app.ini value');
    }

    /** TD6: one 4000 x 4000 truecolor decode needs about 64 MB. */
    public function test_nfr8_memory_limit_fits_a_maximum_size_decode(): void
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        $this->assertNotSame(-1, $limit, 'memory_limit must be bounded.');
        $this->assertGreaterThanOrEqual(256 * 1024 * 1024, $limit, 'memory_limit >= 256M');
    }

    /** NFR-4c (TS6): stack traces carry no argument values, such as passwords or codes. */
    #[Group('req-nfr4c')]
    public function test_nfr8_exception_traces_do_not_record_arguments(): void
    {
        $this->assertSame('1', ini_get('zend.exception_ignore_args'));

        $throw = static function (string $secret): never {
            throw new Exception('probe');
        };

        try {
            $throw('minertest-secret-argument');
        } catch (Exception $e) {
            $this->assertArrayNotHasKey('args', $e->getTrace()[0]);
            $this->assertStringNotContainsString('minertest-secret-argument', $e->getTraceAsString());
        }
    }
}
