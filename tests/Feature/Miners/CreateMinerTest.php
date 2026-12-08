<?php

namespace Tests\Feature\Miners;

use App\Models\Miner;
use App\Models\User;
use App\Rules\StratumPoolUrl;
use App\Support\PoolUrl;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PoolUrlCases;
use Tests\TestCase;

/**
 * Requirements 3.1-3.6, 5.1, 5.5, 5.6 (adding) and 10.10 (miner names) through POST /miners
 * (task 13a; design "Traceability table" rows 3.1-3.6, 5.1, 5.6 and 10.10, ADR-16).
 *
 * A refusal is checked three ways: the user is sent back to the form, the exact message is on the
 * exact field and on no other, and nothing is stored. Each limit has an accepted control next to
 * it. Every value is reserved test data: documentation IP ranges and example.com pool hosts.
 */
final class CreateMinerTest extends TestCase
{
    use RefreshDatabase;

    private const VALID = [
        'name' => 'Rack B, rig 7',
        'ip_address' => '198.51.100.7',
        'pool_url' => 'stratum+tcp://pool-7.example.com:3333',
        'worker_name' => 'rack-b.rig_7',
    ];

    private const NAME_REQUIRED = 'The name field is required.';

    private const NAME_TOO_LONG = 'The name field must not be greater than 100 characters.';

    private const NAME_UNSAFE = 'The name must not contain control characters or text direction characters.';

    private const IP_REQUIRED = 'The IP address field is required.';

    private const IP_INVALID = 'The IP address must be a valid IPv4 or IPv6 address.';

    private const POOL_REQUIRED = 'The pool URL field is required.';

    private const POOL_NOT_STRING = 'The pool URL field must be a string.';

    private const WORKER_REQUIRED = 'The worker name field is required.';

    private const WORKER_TOO_LONG = 'The worker name field must not be greater than 64 characters.';

    private const WORKER_CHARACTERS = 'The worker name may only contain letters, digits, dots, underscores and hyphens.';

    protected function setUp(): void
    {
        parent::setUp();

        fake()->seed(20261207);
    }

    #[Group('req-3.1')]
    public function test_3_1_creates_miner_and_lists_it(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        // The form posts the four fields to miners.store.
        $form = $this->document($this->get(route('miners.create'))->assertOk());
        $this->assertSame(route('miners.store'), $form->querySelector('form[data-miner-form]')?->getAttribute('action'));

        foreach (array_keys(self::VALID) as $field) {
            $this->assertNotNull($form->querySelector('form[data-miner-form] input[name="'.$field.'"]'), $field);
        }

        $this->postMiner()
            ->assertRedirect(route('miners.index'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Miner added.');

        $row = DB::table('miners')->sole();
        $this->assertSame($user->id, (int) $row->user_id);
        $this->assertSame(self::VALID['name'], $row->name);
        $this->assertSame(self::VALID['ip_address'], $row->ip_address);
        $this->assertSame(self::VALID['pool_url'], $row->pool_url);
        $this->assertSame(self::VALID['worker_name'], $row->worker_name);

        // Shown in the user's own list, with every field.
        $rows = $this->document($this->get(route('miners.index'))->assertOk()->assertSeeText('Miner added.'))
            ->querySelectorAll('tr[data-miner-row]');

        $this->assertCount(1, $rows);
        $this->assertSame((string) $row->id, $rows->item(0)?->getAttribute('data-miner-id'));

        foreach (self::VALID as $field => $value) {
            $this->assertStringContainsString($value, (string) $rows->item(0)?->textContent, $field);
        }
    }

    #[Group('req-3.1')]
    public function test_3_1_a_second_miner_is_added_alongside_the_first(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->postMiner()->assertRedirect(route('miners.index'));
        $this->postMiner(['name' => 'Rack B, rig 8', 'ip_address' => '2001:db8::8'])->assertRedirect(route('miners.index'));

        $this->assertSame(['Rack B, rig 7', 'Rack B, rig 8'], $user->miners()->orderBy('id')->pluck('name')->all());
        $this->assertCount(2, $this->document($this->get(route('miners.index')))->querySelectorAll('tr[data-miner-row]'));
    }

    #[Group('req-3.2')]
    public function test_3_2_owner_comes_from_session_not_request(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        // Form post, JSON post, and owner identifiers under several names: all ignored.
        $this->actingAs($alice);
        $this->postMiner(['user_id' => $bob->id, 'user' => $bob->id, 'owner_id' => $bob->id, 'id' => 4242, 'created_at' => '2000-01-01 00:00:00'])
            ->assertRedirect(route('miners.index'))
            ->assertSessionHasNoErrors();
        $this->postJson(route('miners.store'), self::VALID + ['user_id' => (string) $bob->id])
            ->assertRedirect(route('miners.index'));

        $rows = DB::table('miners')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame([$alice->id, $alice->id], $rows->pluck('user_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertNotContains(4242, $rows->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $this->assertNotSame('2000-01-01 00:00:00', (string) $rows->first()->created_at);
        $this->assertSame(0, $bob->miners()->count());

        // Neither miner shows up in Bob's list.
        $this->actingAs($bob);
        $this->assertCount(0, $this->document($this->get(route('miners.index'))->assertOk())->querySelectorAll('tr[data-miner-row]'));
    }

    /** @return array<string, array{0: string, 1: ?string}> [name as sent, error or null when accepted] */
    public static function names(): array
    {
        return [
            'empty' => ['', self::NAME_REQUIRED],
            'spaces only' => ['     ', self::NAME_REQUIRED],
            'tabs, line breaks and spaces only' => [" \t\r\n ", self::NAME_REQUIRED],
            'no-break spaces only' => ["\u{00A0}\u{00A0}", self::NAME_REQUIRED],
            '101 characters' => [str_repeat('a', 101), self::NAME_TOO_LONG],
            '101 multibyte characters' => [str_repeat('ä', 101), self::NAME_TOO_LONG],
            '101 characters with an inner space' => [str_repeat('a', 50).' '.str_repeat('b', 50), self::NAME_TOO_LONG],
            '1 character' => ['A', null],
            '100 characters' => [str_repeat('a', 100), null],
            '100 multibyte characters' => [str_repeat('ä', 100), null],
            '100 characters between spaces (trimmed)' => ['  '.str_repeat('a', 100).'  ', null],
        ];
    }

    #[DataProvider('names')]
    #[Group('req-3.3')]
    public function test_3_3_rejects_empty_or_overlong_name(string $name, ?string $error): void
    {
        $this->assertFieldVerdict('name', $name, $error);

        if ($error === null) {
            $this->assertSame(trim($name), DB::table('miners')->value('name'), 'Stored trimmed.');
        }
    }

    #[Group('req-3.3')]
    public function test_3_3_rejects_a_missing_name(): void
    {
        $this->actingAs(User::factory()->create());

        $data = self::VALID;
        unset($data['name']);

        $this->from(route('miners.create'))->post(route('miners.store'), $data)->assertRedirect(route('miners.create'));
        $this->assertSame(['name' => [self::NAME_REQUIRED]], $this->flashedErrors());
        $this->assertSame(0, Miner::query()->count());
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function ipAddresses(): array
    {
        return [
            'empty' => ['', self::IP_REQUIRED],
            'not an address' => ['not-an-ip', self::IP_INVALID],
            'host name' => ['miner.example.com', self::IP_INVALID],
            'IPv4 octet over 255' => ['192.0.2.256', self::IP_INVALID],
            'IPv4 with three octets' => ['192.0.2', self::IP_INVALID],
            'IPv4 with five octets' => ['192.0.2.10.1', self::IP_INVALID],
            'IPv4 with a negative octet' => ['192.0.2.-1', self::IP_INVALID],
            'IPv4 with a port' => ['192.0.2.10:4028', self::IP_INVALID],
            'IPv4 network in CIDR form' => ['192.0.2.0/24', self::IP_INVALID],
            'IPv4 with an inner space' => ['192.0.2. 10', self::IP_INVALID],
            'IPv6 with two double colons' => ['2001:db8::1::2', self::IP_INVALID],
            'IPv6 with a non-hex digit' => ['2001:db8::g', self::IP_INVALID],
            'IPv6 with nine groups' => ['2001:db8:0:0:0:0:0:0:1', self::IP_INVALID],
            'IPv6 with a zone ID' => ['fe80::1%eth0', self::IP_INVALID],
            'bracketed IPv6' => ['[2001:db8::1]', self::IP_INVALID],
            'URL' => ['http://192.0.2.10/', self::IP_INVALID],
            'IPv4 (RFC 5737, TEST-NET-1)' => ['192.0.2.10', null],
            'IPv4 (RFC 5737, TEST-NET-2)' => ['198.51.100.255', null],
            'IPv4 (RFC 5737, TEST-NET-3)' => ['203.0.113.0', null],
            'IPv6 (RFC 3849), compressed' => ['2001:db8::10', null],
            'IPv6 (RFC 3849), full form' => ['2001:0db8:0000:0000:0000:0000:0000:0001', null],
            'IPv6 (RFC 3849), upper case' => ['2001:DB8::A', null],
        ];
    }

    #[DataProvider('ipAddresses')]
    #[Group('req-3.4')]
    public function test_3_4_rejects_invalid_ip_address(string $ip, ?string $error): void
    {
        $this->assertFieldVerdict('ip_address', $ip, $error);

        if ($error === null) {
            $this->assertSame($ip, DB::table('miners')->value('ip_address'));
        }
    }

    /** @return array<string, array{0: mixed, 1: string|list<string>}> */
    public static function invalidPoolUrls(): array
    {
        $message = static fn (string $rule): string => str_replace(':attribute', 'pool URL', PoolUrl::MESSAGES[$rule]);

        return [
            'empty' => ['', self::POOL_REQUIRED],
            'R5 example: http scheme' => ['http://pool.example.com:3333', $message(PoolUrl::INVALID_FORMAT)],
            'R5 example: stratum+udp scheme' => ['stratum+udp://pool.example.com:3333', $message(PoolUrl::INVALID_FORMAT)],
            'R5 example: no port' => ['stratum+tcp://pool.example.com', $message(PoolUrl::INVALID_FORMAT)],
            'R5 example: user and password' => ['stratum+tcp://user:secret@pool.example.com:3333', $message(PoolUrl::INVALID_FORMAT)],
            'R5 example: javascript URL' => ['javascript:alert(1)', $message(PoolUrl::INVALID_FORMAT)],
            'too long' => [PoolUrlCases::ofLength(256), $message(PoolUrl::TOO_LONG)],
            'inner space' => ['stratum+tcp://pool.exa mple.com:3333', $message(PoolUrl::INVALID_CHARACTERS)],
            'single-label host' => ['stratum+tcp://localhost:3333', $message(PoolUrl::INVALID_HOST)],
            'port 0' => ['stratum+tcp://pool.example.com:0', $message(PoolUrl::INVALID_PORT)],
            // Not a string: refused by "string" and, since nothing bails, by the rule, which fails closed.
            'an array' => [['stratum+tcp://pool.example.com:3333'], [self::POOL_NOT_STRING, $message(PoolUrl::INVALID_FORMAT)]],
        ];
    }

    #[DataProvider('invalidPoolUrls')]
    #[Group('req-3.5')]
    public function test_3_5_rejects_invalid_pool_url(mixed $url, string|array $error): void
    {
        $this->assertFieldVerdict('pool_url', $url, $error);
    }

    #[Group('req-3.5')]
    public function test_3_5_rejects_a_missing_pool_url_and_never_repeats_a_refused_one(): void
    {
        $this->actingAs(User::factory()->create());

        $data = self::VALID;
        unset($data['pool_url']);
        $this->from(route('miners.create'))->post(route('miners.store'), $data)->assertRedirect(route('miners.create'));
        $this->assertSame(['pool_url' => [self::POOL_REQUIRED]], $this->flashedErrors());

        // The page the user is sent back to shows the error, and the error does not repeat the
        // password. A new browser, so the redirect's flashed errors reach the rendered form.
        $this->freshBrowser();
        $this->actingAs(User::query()->sole());
        $html = $this->from(route('miners.create'))
            ->followingRedirects()
            ->post(route('miners.store'), ['pool_url' => 'stratum+tcp://rig:hunter2secret@pool.example.com:3333'] + self::VALID)
            ->assertOk()
            ->getContent();
        $document = HTMLDocument::createFromString((string) $html, LIBXML_NOERROR);
        $fieldError = $document->querySelector('#pool_url-error');
        $summary = $document->querySelector('#error-summary');

        $this->assertNotNull($fieldError, 'The field error is shown.');
        $this->assertNotNull($summary, 'The error summary is shown.');
        $this->assertStringContainsString(
            str_replace(':attribute', 'pool URL', PoolUrl::MESSAGES[PoolUrl::INVALID_FORMAT]),
            (string) $fieldError->textContent,
        );
        $this->assertStringNotContainsString('hunter2secret', (string) $fieldError->textContent);
        $this->assertStringNotContainsString('hunter2secret', (string) $summary->textContent);

        $this->assertSame(0, Miner::query()->count());
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function workerNames(): array
    {
        return [
            'empty' => ['', self::WORKER_REQUIRED],
            '65 characters' => [str_repeat('w', 65), self::WORKER_TOO_LONG],
            'space' => ['rig 1', self::WORKER_CHARACTERS],
            'leading space (not trimmed)' => [' rig1', self::WORKER_CHARACTERS],
            'trailing space (not trimmed)' => ['rig1 ', self::WORKER_CHARACTERS],
            'slash' => ['rig/1', self::WORKER_CHARACTERS],
            'at sign' => ['rig@pool', self::WORKER_CHARACTERS],
            'colon' => ['rig:1', self::WORKER_CHARACTERS],
            'plus sign' => ['rig+1', self::WORKER_CHARACTERS],
            'backslash' => ['rig\\1', self::WORKER_CHARACTERS],
            'tab' => ["rig\t1", self::WORKER_CHARACTERS],
            'trailing newline' => ["rig\n", self::WORKER_CHARACTERS],
            'newline inside' => ["rig\n01", self::WORKER_CHARACTERS],
            'NUL byte' => ["rig\x001", self::WORKER_CHARACTERS],
            'non-ASCII letter' => ['rïg1', self::WORKER_CHARACTERS],
            'full-width digit' => ["rig\u{FF11}", self::WORKER_CHARACTERS],
            'emoji' => ["rig\u{1F680}", self::WORKER_CHARACTERS],
            'right-to-left override' => ["rig\u{202E}1", self::WORKER_CHARACTERS],
            '1 character' => ['w', null],
            'dot, underscore and hyphen only' => ['._-', null],
            'letters, digits, dot, underscore and hyphen' => ['Rack-A.rig_09', null],
            '64 characters' => [str_repeat('w', 64), null],
        ];
    }

    #[DataProvider('workerNames')]
    #[Group('req-3.6')]
    public function test_3_6_rejects_invalid_worker_name(string $worker, ?string $error): void
    {
        $this->assertFieldVerdict('worker_name', $worker, $error);

        if ($error === null) {
            $this->assertSame($worker, DB::table('miners')->value('worker_name'), 'Stored exactly as sent.');
        }
    }

    /** All four fields wrong at once: one message on each, nothing stored. */
    #[Group('req-3.3')]
    #[Group('req-3.4')]
    #[Group('req-3.5')]
    #[Group('req-3.6')]
    public function test_3_3_to_3_6_every_invalid_field_gets_its_own_error(): void
    {
        $this->actingAs(User::factory()->create());

        $this->postMiner(['name' => '', 'ip_address' => 'x', 'pool_url' => 'http://pool.example.com:3333', 'worker_name' => 'a b'])
            ->assertRedirect(route('miners.create'));

        $this->assertSame([
            'name' => [self::NAME_REQUIRED],
            'ip_address' => [self::IP_INVALID],
            'pool_url' => [str_replace(':attribute', 'pool URL', PoolUrl::MESSAGES[PoolUrl::INVALID_FORMAT])],
            'worker_name' => [self::WORKER_CHARACTERS],
        ], $this->flashedErrors());
        $this->assertSame(0, Miner::query()->count());

        // The same as JSON: 422 with the field errors.
        $this->postJson(route('miners.store'), ['name' => str_repeat('n', 101), 'worker_name' => str_repeat('w', 65)] + self::VALID)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'worker_name'])
            ->assertJsonMissingValidationErrors(['ip_address', 'pool_url']);
        $this->assertSame(0, Miner::query()->count());
    }

    #[Group('req-5.1')]
    public function test_5_1_stores_scheme_in_lower_case(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $sent = [
            'STRATUM+TCP://pool-1.example.com:3333' => 'stratum+tcp://pool-1.example.com:3333',
            'Stratum+Ssl://pool-2.example.com:443' => 'stratum+ssl://pool-2.example.com:443',
            'sTrAtUm+TcP://Pool-3.Example.COM:3333/' => 'stratum+tcp://pool-3.example.com:3333',
            'STRATUM+SSL://[2001:DB8::3]:443' => 'stratum+ssl://[2001:db8::3]:443',
        ];

        foreach (array_keys($sent) as $url) {
            $this->postMiner(['pool_url' => $url])->assertRedirect(route('miners.index'))->assertSessionHasNoErrors();
        }

        // The raw column, not the model, so no accessor could hide what was stored.
        $this->assertSame(array_values($sent), DB::table('miners')->orderBy('id')->pluck('pool_url')->all());

        // The list shows the stored form.
        $list = $this->get(route('miners.index'))->assertOk();

        foreach ($sent as $url => $stored) {
            $list->assertSeeText($stored);
            $list->assertDontSeeText($url);
        }
    }

    /** @return array<string, array{string}> */
    public static function untrimmedPoolUrls(): array
    {
        $url = 'stratum+tcp://pool-7.example.com:3333';

        return [
            'leading space' => [' '.$url],
            'trailing space' => [$url.' '],
            'spaces at both ends' => ['  '.$url.'  '],
            'leading tab' => ["\t".$url],
            'trailing newline' => [$url."\n"],
            'trailing CRLF' => [$url."\r\n"],
            'trailing no-break space' => [$url."\u{00A0}"],
            'leading ideographic space' => ["\u{3000}".$url],
        ];
    }

    /** ADR-16: TrimStrings skips pool_url, so the value is checked exactly as sent (TS9 item 5). */
    #[DataProvider('untrimmedPoolUrls')]
    #[Group('req-5.5')]
    #[Group('req-3.5')]
    public function test_5_5_rejects_untrimmed_pool_url_over_http(string $url): void
    {
        $this->assertFieldVerdict('pool_url', $url, str_replace(':attribute', 'pool URL', PoolUrl::MESSAGES[PoolUrl::INVALID_CHARACTERS]));

        // Control: the same URL without the padding is accepted.
        $this->freshBrowser();
        $this->actingAs(User::query()->sole());
        $this->postMiner(['pool_url' => trim($url, " \t\r\n\u{00A0}\u{3000}")])->assertRedirect(route('miners.index'));
        $this->assertSame(1, Miner::query()->count());
    }

    /** @return array<string, array{0: string, 1: ?string}> [input, canonical form or null when refused] */
    public static function everyPoolUrlCase(): array
    {
        $cases = [];

        foreach (PoolUrlCases::valid() as $label => [$input, $canonical]) {
            $cases['valid: '.$label] = [$input, $canonical];
        }

        foreach (PoolUrlCases::invalid() as $label => [$input]) {
            $cases['invalid: '.$label] = [$input, null];
        }

        return $cases;
    }

    /**
     * Every shared pool URL case gets the same verdict through POST /miners as from the rule, with
     * the rule's own message on a refusal and the canonical form stored on an acceptance (5.6;
     * the change endpoint is checked with the same cases in ChangePoolUrlTest).
     */
    #[DataProvider('everyPoolUrlCase')]
    #[Group('req-5.6')]
    public function test_5_6_create_applies_every_pool_url_case(string $input, ?string $canonical): void
    {
        $rule = PoolUrl::failure($input);
        $this->assertSame($canonical === null, $rule !== null, 'The dataset and the rule agree.');

        // The StratumPoolUrl rule object, called directly, gives the same verdict.
        $ruleMessages = [];
        (new StratumPoolUrl)->validate('pool_url', $input, function (string $message) use (&$ruleMessages): void {
            $ruleMessages[] = $message;
        });
        $this->assertSame($rule === null ? [] : [PoolUrl::MESSAGES[$rule]], $ruleMessages);

        $user = User::factory()->create();
        $response = $this->actingAs($user)->postMiner(['pool_url' => $input]);

        if ($rule === null) {
            $response->assertRedirect(route('miners.index'))->assertSessionHasNoErrors();
            $this->assertSame($canonical, DB::table('miners')->where('user_id', $user->id)->sole()->pool_url);

            return;
        }

        // An empty value is refused by "required" before the pool URL rule runs.
        $expected = $input === '' ? self::POOL_REQUIRED : str_replace(':attribute', 'pool URL', PoolUrl::MESSAGES[$rule]);

        $response->assertRedirect(route('miners.create'));
        $this->assertSame(['pool_url' => [$expected]], $this->flashedErrors());
        $this->assertSame(0, Miner::query()->count());
    }

    /** U+202E at the start, inside and at the end of a miner name: TrimStrings never removes it. */
    #[Group('req-10.10')]
    public function test_10_10_miner_name_with_right_to_left_override_rejected(): void
    {
        $user = User::factory()->create();

        foreach (["\u{202E}Rig 1", "Rig \u{202E}1 gir", "Rig 1\u{202E}"] as $name) {
            $this->freshBrowser();
            $this->actingAs($user)->postMiner(['name' => $name])->assertRedirect(route('miners.create'));

            $this->assertSame(['name' => [self::NAME_UNSAFE]], $this->flashedErrors(), sprintf('U+202E at position %d', mb_strpos($name, "\u{202E}")));
        }

        $this->assertSame(0, Miner::query()->count());
    }

    /**
     * Every bidirectional formatting character and every C0 and C1 control character, each placed
     * inside the name (TrimStrings removes some of them, such as a line feed, at either end).
     */
    #[Group('req-10.10')]
    public function test_10_10_names_with_control_or_bidi_characters_rejected(): void
    {
        $user = User::factory()->create();
        $forbidden = array_merge(
            [0x061C, 0x200E, 0x200F],      // Arabic letter mark, left-to-right and right-to-left marks
            range(0x202A, 0x202E),         // embeddings, pop, overrides
            range(0x2066, 0x2069),         // isolates, pop isolate
            range(0x00, 0x1F),             // C0 controls, including tab, line feed and carriage return
            [0x7F],                        // delete
            range(0x80, 0x9F),             // C1 controls, including next line
        );
        $this->assertCount(77, $forbidden);

        foreach ($forbidden as $codePoint) {
            $label = sprintf('U+%04X', $codePoint);

            $this->freshBrowser();
            $this->actingAs($user)->postMiner(['name' => 'Rig'.mb_chr($codePoint, 'UTF-8').'1'])->assertRedirect(route('miners.create'));

            $this->assertSame(['name' => [self::NAME_UNSAFE]], $this->flashedErrors(), $label);
        }

        $this->assertSame(0, Miner::query()->count());
    }

    /** Control for 10.10: ordinary names in any script, including a joined emoji, are accepted. */
    #[Group('req-10.10')]
    public function test_10_10_ordinary_miner_names_in_any_script_accepted(): void
    {
        $user = User::factory()->create();
        $names = ['Rack Ä, rig 1', 'Майнер 2', '李 矿机 3', 'جهاز 4', "Rig \u{1F469}\u{200D}\u{1F4BB} 5", 'Rig "6" <b>&'];

        foreach ($names as $name) {
            $this->freshBrowser();
            $this->actingAs($user)->postMiner(['name' => $name])->assertRedirect(route('miners.index'))->assertSessionHasNoErrors();
        }

        $this->assertSame($names, DB::table('miners')->orderBy('id')->pluck('name')->all());
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * Post the valid miner with some fields replaced, from the add form.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function postMiner(array $overrides = []): TestResponse
    {
        return $this->from(route('miners.create'))->post(route('miners.store'), array_replace(self::VALID, $overrides));
    }

    /**
     * Post the valid miner with one field replaced, as a new user. With $error null: the miner is
     * created for that user. Otherwise: back to the form with exactly $error (one message, or a
     * list of them in order) on $field and no other field, and nothing stored.
     *
     * @param  string|list<string>|null  $error
     */
    private function assertFieldVerdict(string $field, mixed $value, string|array|null $error): void
    {
        $user = User::factory()->create();
        $response = $this->actingAs($user)->postMiner([$field => $value]);

        if ($error === null) {
            $response->assertRedirect(route('miners.index'))->assertSessionHasNoErrors();
            $this->assertSame(1, $user->miners()->count());

            return;
        }

        $response->assertRedirect(route('miners.create'));
        $this->assertSame([$field => (array) $error], $this->flashedErrors());
        $this->assertSame(0, Miner::query()->count(), 'Nothing is stored.');
    }

    private function document(TestResponse $response): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    }
}
