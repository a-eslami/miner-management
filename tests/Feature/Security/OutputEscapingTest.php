<?php

namespace Tests\Feature\Security;

use App\Models\Miner;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Feature\Auth\ProtectedPages;
use Tests\TestCase;

/**
 * NFR-1d: user-supplied text is always escaped when shown (task 11c; design TS6 NFR-1d,
 * traceability row NFR-1d).
 *
 * The payload is stored through the real forms (registration, add miner), and the test checks it
 * is in the database exactly as sent, so what is proved is output escaping, not input filtering.
 * Each page is checked three ways: the raw payload is absent from the markup, its escaped form is
 * present, and the parsed document shows it as text (textContent equals the payload) with no
 * <script> element anywhere.
 */
final class OutputEscapingTest extends TestCase
{
    use RefreshDatabase;

    private const PAYLOAD = '<script>alert("x")</script>"\'&';

    /** An invalid pool URL carrying the payload: refused (path), then re-rendered as old input. */
    private const POOL_URL_PAYLOAD = 'stratum+tcp://pool.example.com:3333/<script>alert("x")</script>"\'&';

    private const PASSWORD = 'violet-anchor-47-maple';

    /** Views allowed to use unescaped output, with the reason. Empty: none needs it. */
    private const RAW_OUTPUT_ALLOW_LIST = [];

    #[Group('req-nfr1')]
    #[Group('req-nfr1d')]
    public function test_nfr1_user_text_is_escaped_everywhere(): void
    {
        $user = $this->registerWithPayloadName();
        $miner = $this->addMinerWithPayloadName($user);

        $pages = [];

        foreach (ProtectedPages::pages() as $route) {
            $url = ProtectedPages::url($route, ['miner' => $miner->id, 'user' => $user->id]);
            $this->freshBrowser();
            $pages[(string) $route->getName()] = $this->actingAs($user)
                ->withSession(['auth.password_confirmed_at' => now()->unix()])
                ->get($url)->assertOk();
        }
        $this->assertSame(ProtectedPages::PAGES, array_keys($this->sortedByKey($pages)), 'Every signed-in page is checked.');

        foreach ($pages as $name => $page) {
            $document = $this->assertEscaped($page, $name);

            // The navigation shows the user's name on every signed-in page.
            $this->assertSame(self::PAYLOAD, $document->querySelector('[data-user-name]')?->textContent, "{$name}: navigation");
        }

        $list = $this->document($pages['miners.index']);
        $this->assertSame(self::PAYLOAD, $list->querySelector('[data-miner-row] th a')?->textContent, 'Miner list: the name link.');

        $show = $this->document($pages['miners.show']);
        $this->assertSame(self::PAYLOAD, $show->querySelector('h1')?->textContent, 'Miner page: heading.');
        $this->assertSame(self::PAYLOAD, $show->querySelector('[data-miner-name]')?->textContent, 'Miner page: details.');
        $this->assertStringStartsWith(self::PAYLOAD, (string) $show->querySelector('title')?->textContent, 'Miner page: <title>.');
    }

    #[Group('req-nfr1')]
    #[Group('req-nfr1d')]
    public function test_nfr1_invalid_forms_re_render_old_input_escaped(): void
    {
        // Registration: the name comes back after a refused password confirmation.
        $register = route('register');
        $this->from($register)->post(route('register.store'), [
            'name' => self::PAYLOAD,
            'email' => 'payload@example.com',
            'password' => self::PASSWORD,
            'password_confirmation' => 'something-else-entirely',
        ])->assertRedirect($register);
        $this->assertGuest();
        $this->assertSame(0, User::query()->count());
        $this->assertOldInputEscaped($this->get($register)->assertOk(), ['name' => self::PAYLOAD], 'register');

        // Add miner: the name and the invalid pool URL come back after a refused worker name.
        $user = User::factory()->create(['name' => 'Plain Name', 'password' => self::PASSWORD]);
        $create = route('miners.create');
        $this->freshBrowser();
        $this->actingAs($user)->from($create)->post(route('miners.store'), [
            'name' => self::PAYLOAD,
            'ip_address' => '192.0.2.10',
            'pool_url' => self::POOL_URL_PAYLOAD,
            'worker_name' => 'bad worker!',
        ])->assertRedirect($create);
        $this->assertSame(0, Miner::query()->count());
        $this->assertOldInputEscaped(
            $this->actingAs($user)->get($create)->assertOk(),
            ['name' => self::PAYLOAD, 'pool_url' => self::POOL_URL_PAYLOAD],
            'miners.create',
        );

        // Change the pool URL: the refused URL comes back on the miner page.
        $miner = Miner::factory()->for($user)->create(['pool_url' => 'stratum+tcp://pool-1.example.com:3333']);
        $show = route('miners.show', $miner);
        $this->freshBrowser();
        $this->actingAs($user)->from($show)->patch(route('miners.pool-url.update', $miner), ['pool_url' => self::POOL_URL_PAYLOAD])
            ->assertRedirect($show);
        $this->assertSame('stratum+tcp://pool-1.example.com:3333', DB::table('miners')->where('id', $miner->id)->value('pool_url'));
        $this->assertOldInputEscaped($this->actingAs($user)->get($show)->assertOk(), ['pool_url' => self::POOL_URL_PAYLOAD], 'miners.show');
    }

    /**
     * Blade's {{ }} escapes; {!! !!} and raw PHP echo do not. No view uses them, so the allow-list
     * is empty (the 2FA QR code is an <img> with a data: URI, not inline SVG markup).
     */
    #[Group('req-nfr1')]
    #[Group('req-nfr1d')]
    public function test_nfr1_views_contain_no_unescaped_echo_of_user_data(): void
    {
        $views = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('views'), RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            /** @var SplFileInfo $file */
            if (str_ends_with($file->getFilename(), '.blade.php')) {
                $views[] = $file->getPathname();
            }
        }

        $this->assertGreaterThanOrEqual(20, count($views), 'Control: the scan found the views.');
        $this->assertContains(resource_path('views/miners/show.blade.php'), $views, 'Control: nested views are scanned.');

        $found = [];

        foreach ($views as $path) {
            // Blade comments are never output; drop them so prose about {!! !!} is not flagged.
            $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($path));
            $relative = str_replace(resource_path().'/', '', $path);

            foreach (['/\{!!/', '/<\?=/', '/<\?php/', '/\becho\s/', '/@php\s*\(\s*echo/'] as $pattern) {
                if (preg_match($pattern, $source) === 1 && ! array_key_exists($relative, self::RAW_OUTPUT_ALLOW_LIST)) {
                    $found[] = "{$relative}: {$pattern}";
                }
            }
        }

        $this->assertSame([], $found);

        // The scanner itself: a raw echo is flagged, the same text inside a Blade comment is not.
        $this->assertSame(1, preg_match('/\{!!/', (string) preg_replace('/\{\{--.*?--\}\}/s', '', '<p>{!! $name !!}</p>')));
        $this->assertSame(0, preg_match('/\{!!/', (string) preg_replace('/\{\{--.*?--\}\}/s', '', "{{-- never {!! \$name !!}\n --}}<p>{{ \$name }}</p>")));
    }

    /** Registers through POST /register with the payload as the name; stored exactly as sent. */
    private function registerWithPayloadName(): User
    {
        $this->post(route('register.store'), [
            'name' => self::PAYLOAD,
            'email' => 'payload@example.com',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertRedirect(route('miners.index'));

        $user = User::query()->sole();
        $this->assertSame(self::PAYLOAD, DB::table('users')->where('id', $user->id)->value('name'), 'Stored as sent: no input filtering.');

        return $user;
    }

    /** Adds a miner through POST /miners with the payload as its name; stored exactly as sent. */
    private function addMinerWithPayloadName(User $user): Miner
    {
        $this->freshBrowser();
        $this->actingAs($user)->post(route('miners.store'), [
            'name' => self::PAYLOAD,
            'ip_address' => '192.0.2.10',
            'pool_url' => 'stratum+tcp://pool.example.com:3333',
            'worker_name' => 'rig-01',
        ])->assertRedirect(route('miners.index'));

        $miner = Miner::query()->sole();
        $this->assertSame(self::PAYLOAD, DB::table('miners')->where('id', $miner->id)->value('name'), 'Stored as sent: no input filtering.');

        return $miner;
    }

    /** The raw payload never appears, its escaped form does, and no <script> element exists. */
    private function assertEscaped(TestResponse $page, string $label): HTMLDocument
    {
        $html = (string) $page->getContent();

        $this->assertStringNotContainsString('<script>alert("x")</script>', $html, "{$label}: the raw payload is not in the markup.");
        $this->assertStringNotContainsString(self::PAYLOAD, $html, $label);
        $this->assertStringContainsString(e(self::PAYLOAD), $html, "{$label}: the escaped payload is shown.");

        $document = $this->document($page);
        $this->assertCount(0, $document->querySelectorAll('script'), "{$label}: no <script> element.");

        return $document;
    }

    /**
     * Each field's input carries the refused value back, escaped in the markup and intact as the
     * parsed value attribute.
     *
     * @param  array<string, string>  $fields  input id => the value sent
     */
    private function assertOldInputEscaped(TestResponse $page, array $fields, string $label): void
    {
        $html = (string) $page->getContent();
        $document = $this->document($page);

        $this->assertStringNotContainsString('<script>alert("x")</script>', $html, $label);
        $this->assertCount(0, $document->querySelectorAll('script'), "{$label}: no <script> element.");

        foreach ($fields as $id => $value) {
            $this->assertStringContainsString('value="'.e($value).'"', $html, "{$label}: #{$id} is refilled escaped.");
            $this->assertSame($value, $document->getElementById($id)?->getAttribute('value'), "{$label}: #{$id} holds the value as sent.");
        }
    }

    private function document(TestResponse $page): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR);
    }

    /**
     * @param  array<string, TestResponse>  $values
     * @return array<string, TestResponse>
     */
    private function sortedByKey(array $values): array
    {
        ksort($values);

        return $values;
    }
}
