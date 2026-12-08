<?php

namespace Tests\Feature\Support;

use Dom\HTMLDocument;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ImageFixtures;
use Tests\TestCase;

/**
 * Executable answers to the TS8 "confirm on scaffold" questions that later tests depend on.
 */
#[Group('support')]
final class HarnessCapabilitiesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * TS8 / ADR-31: UploadedFile::fake() reports the MIME type of the file NAME, so a PHP script
     * named .jpg passes the image rules; a real UploadedFile is sniffed and fails them.
     */
    public function test_ts8_fake_uploads_take_their_mime_type_from_the_name(): void
    {
        $fake = UploadedFile::fake()->createWithContent('shell.jpg', ImageFixtures::PAYLOAD);
        $real = ImageFixtures::upload(ImageFixtures::PAYLOAD, 'shell.jpg', 'image/jpeg');
        $rules = ['picture' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp']];

        $this->assertSame('image/jpeg', $fake->getMimeType());
        $this->assertSame('text/x-php', $real->getMimeType());

        $this->assertTrue(Validator::make(['picture' => $fake], $rules)->passes(), 'fake() passes: it would hide the content check.');
        $this->assertTrue(Validator::make(['picture' => $real], $rules)->fails(), 'A real upload of the same bytes fails.');
        $this->assertTrue(
            Validator::make(['picture' => ImageFixtures::upload(ImageFixtures::png(), 'photo.jpg', 'image/gif')], $rules)->passes(),
            'Control: a real PNG under another image name and client type passes, judged by content.',
        );
    }

    /**
     * TS8 (affects TS2 B5 and TS9 item 13): Laravel's extensions, mimes and mimetypes rules, and
     * the image rule built on mimes, refuse any client name with a PHP extension, even when the
     * bytes are a real image (ValidatesAttributes::shouldBlockPhpUpload).
     */
    public function test_ts8_laravel_file_type_rules_refuse_php_client_extensions_even_for_real_images(): void
    {
        $realPngNamedPhp = ImageFixtures::upload(ImageFixtures::png(), 'photo.php', 'image/png');

        $this->assertSame('image/png', $realPngNamedPhp->getMimeType(), 'Precondition: the content is a PNG.');

        foreach (['image', 'mimes:png', 'mimetypes:image/png', 'extensions:png'] as $rule) {
            $this->assertTrue(Validator::make(['picture' => $realPngNamedPhp], ['picture' => $rule])->fails(), $rule);
        }

        $this->assertTrue(Validator::make(['picture' => $realPngNamedPhp], ['picture' => ['file', 'max:2048']])->passes(), 'Rules that ignore the type accept it.');
    }

    /** TS8: the PHP 8.4 HTML5 parser is available for markup checks (TS1, TS6 NFR-6). */
    public function test_ts8_dom_html_document_parses_html5_and_supports_selectors(): void
    {
        $document = HTMLDocument::createFromString(
            '<!doctype html><html lang="en"><head><title>Miners</title></head><body>'
            .'<label for="pool_url">Pool URL</label><input id="pool_url" aria-describedby="pool_url-error">'
            .'<p id="pool_url-error">Use stratum+tcp.</p></body></html>',
            LIBXML_NOERROR,
        );

        $this->assertSame('en', $document->documentElement->getAttribute('lang'));
        $this->assertSame('Miners', $document->title);
        $this->assertSame('Pool URL', $document->querySelector('label[for="pool_url"]')?->textContent);
        $this->assertSame('Use stratum+tcp.', $document->querySelector('#pool_url-error')?->textContent);
    }

    /** TS8: Schema::getIndexes() reports SQLite indexes with their columns in order (TS6 NFR-7). */
    public function test_ts8_schema_get_indexes_lists_sqlite_index_columns(): void
    {
        Schema::create('minertest_audit', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('miner_id');
            $table->timestamp('created_at');
            $table->index(['miner_id', 'created_at'], 'minertest_audit_miner_created');
        });

        $index = collect(Schema::getIndexes('minertest_audit'))->firstWhere('name', 'minertest_audit_miner_created');

        $this->assertSame(['miner_id', 'created_at'], $index['columns']);
        $this->assertFalse($index['unique']);
    }

    /**
     * TS8: rate-limiter windows expire by Carbon time, in the array store the tests use and in the
     * database store the app uses (ADR-15), so freezeTime() and travel() control them.
     */
    public function test_ts8_rate_limiter_windows_follow_carbon_time(): void
    {
        foreach (['array', 'database'] as $store) {
            $this->freezeTime();
            $this->travelTo('2026-12-07 10:00:00 UTC');
            $limiter = new RateLimiter(Cache::store($store));
            $key = 'minertest-limit-'.$store;

            for ($i = 0; $i < 5; $i++) {
                $limiter->hit($key, 60);
            }

            $this->assertTrue($limiter->tooManyAttempts($key, 5), $store.': limited after 5 hits');

            $this->travel(59)->seconds();
            $this->assertTrue($limiter->tooManyAttempts($key, 5), $store.': still limited at +59 s');

            $this->travel(2)->seconds();
            $this->assertFalse($limiter->tooManyAttempts($key, 5), $store.': free again at +61 s');
        }
    }
}
