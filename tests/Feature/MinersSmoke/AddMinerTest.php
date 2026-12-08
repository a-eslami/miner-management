<?php

namespace Tests\Feature\MinersSmoke;

use App\Models\Miner;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Task 8: adding a miner (3.1-3.6, 10.10) through MinerController@store and StoreMinerRequest.
 * The traceability tests for Requirement 3 come in task 13.
 */
final class AddMinerTest extends TestCase
{
    use RefreshDatabase;

    private const VALID = [
        'name' => 'Rack A, rig 1',
        'ip_address' => '192.0.2.10',
        'pool_url' => 'stratum+tcp://pool-1.example.com:3333',
        'worker_name' => 'rack-a.rig_1',
    ];

    #[Group('req-3.1')]
    public function test_3_1_a_valid_miner_is_created_for_the_user_and_shown_in_their_list(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $form = $this->document($this->get(route('miners.create'))->assertOk()->assertSeeText('Add a miner'));
        $this->assertSame(route('miners.store'), $form->querySelector('form[data-miner-form]')?->getAttribute('action'));
        $this->assertNotNull($form->querySelector('form[data-miner-form] input[name="_token"]'));

        foreach (array_keys(self::VALID) as $field) {
            $this->assertNotNull($form->querySelector('input#'.$field.'[name="'.$field.'"]'), $field);
            $this->assertNotSame('', trim((string) $form->querySelector('label[for="'.$field.'"]')?->textContent), $field.' has a visible label');
        }

        $this->post(route('miners.store'), ['pool_url' => 'STRATUM+TCP://Pool-1.Example.COM:3333/'] + self::VALID)
            ->assertRedirect(route('miners.index'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Miner added.');

        $miner = Miner::query()->sole();
        $this->assertSame($user->id, $miner->user_id);
        $this->assertSame('Rack A, rig 1', $miner->name);
        $this->assertSame('192.0.2.10', $miner->ip_address);
        $this->assertSame('rack-a.rig_1', $miner->worker_name);
        // Stored in the canonical form (5.6, A3), whatever the letter case and trailing slash sent.
        $this->assertSame('stratum+tcp://pool-1.example.com:3333', DB::table('miners')->where('id', $miner->id)->value('pool_url'));

        $list = $this->get(route('miners.index'))->assertOk()->assertSeeText('Miner added.');
        $rows = $this->document($list)->querySelectorAll('[data-miner-row]');

        $this->assertCount(1, $rows);
        $this->assertSame((string) $miner->id, $rows->item(0)?->getAttribute('data-miner-id'));

        foreach (['Rack A, rig 1', '192.0.2.10', 'stratum+tcp://pool-1.example.com:3333', 'rack-a.rig_1'] as $text) {
            $this->assertStringContainsString($text, (string) $rows->item(0)?->textContent);
        }

        $this->assertSame(route('miners.show', $miner), $rows->item(0)?->querySelector('a')?->getAttribute('href'));
    }

    #[Group('req-3.2')]
    public function test_3_2_the_owner_is_the_signed_in_user_and_any_owner_in_the_request_is_ignored(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $this->actingAs($alice)
            ->post(route('miners.store'), self::VALID + ['user_id' => $bob->id, 'id' => 4242, 'created_at' => '2000-01-01 00:00:00'])
            ->assertRedirect(route('miners.index'))
            ->assertSessionHasNoErrors();

        $this->actingAs($alice)
            ->postJson(route('miners.store'), self::VALID + ['user_id' => $bob->id])
            ->assertRedirect(route('miners.index'));

        $rows = DB::table('miners')->get();

        $this->assertCount(2, $rows);
        $this->assertSame([$alice->id, $alice->id], $rows->pluck('user_id')->map(fn ($id) => (int) $id)->all());
        $this->assertNotContains(4242, $rows->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertNotSame('2000-01-01 00:00:00', $rows->first()->created_at);
        $this->assertSame(0, $bob->miners()->count());
    }

    /** @return array<string, array{string}> */
    public static function invalidNames(): array
    {
        return [
            'empty' => [''],
            'spaces only (trimmed to empty)' => ['    '],
            '101 characters' => [str_repeat('a', 101)],
            '101 multibyte characters' => [str_repeat('ä', 101)],
        ];
    }

    #[DataProvider('invalidNames')]
    #[Group('req-3.3')]
    public function test_3_3_an_empty_or_too_long_name_is_refused(string $name): void
    {
        $this->postInvalid('name', $name);
        $this->assertFormShowsError('name', $name);
    }

    /** Design "API contracts" > miners.store: a JSON request gets 422 with the field errors. */
    #[Group('req-3.3')]
    #[Group('req-3.6')]
    public function test_3_3_3_6_a_json_request_with_invalid_fields_gets_422(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson(route('miners.store'), ['name' => '', 'worker_name' => 'rig 1'] + self::VALID)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'worker_name'])
            ->assertJsonMissingValidationErrors(['ip_address', 'pool_url']);

        $this->assertSame(0, Miner::query()->count());
    }

    /** @return array<string, array{string}> */
    public static function invalidIpAddresses(): array
    {
        return [
            'empty' => [''],
            'not an address' => ['not-an-ip'],
            'IPv4 octet over 255' => ['192.0.2.256'],
            'IPv4 with three parts' => ['192.0.2'],
            'IPv6 with a zone ID' => ['fe80::1%eth0'],
            'IPv6 with two double colons' => ['2001:db8::1::2'],
            'host name' => ['miner.example.com'],
            'address with a port' => ['192.0.2.10:4028'],
        ];
    }

    #[DataProvider('invalidIpAddresses')]
    #[Group('req-3.4')]
    public function test_3_4_an_invalid_ip_address_is_refused(string $ip): void
    {
        $this->postInvalid('ip_address', $ip);
        $this->assertFormShowsError('ip_address', $ip);
    }

    /** @return array<string, array{string}> */
    public static function invalidPoolUrls(): array
    {
        return [
            'empty' => [''],
            'other scheme' => ['tcp://pool-9.example.org:3333'],
            'no port' => ['stratum+tcp://pool-9.example.org'],
            'user name and password' => ['stratum+tcp://user:secret@pool-9.example.org:3333'],
            'path' => ['stratum+tcp://pool-9.example.org:3333/mine'],
            'leading space (not trimmed)' => [' stratum+tcp://pool-9.example.org:3333'],
            'port 0' => ['stratum+tcp://pool-9.example.org:0'],
            'single-label host' => ['stratum+tcp://localhost:3333'],
        ];
    }

    #[DataProvider('invalidPoolUrls')]
    #[Group('req-3.5')]
    public function test_3_5_an_invalid_pool_url_is_refused(string $url): void
    {
        $this->postInvalid('pool_url', $url)->assertSessionHasInput('pool_url', $url);

        // The message never repeats the value, which may hold a password.
        $messages = implode(' ', session('errors')->getBag('default')->get('pool_url'));
        $this->assertNotSame('', $messages);
        $this->assertStringNotContainsString('secret', $messages);
        $this->assertStringNotContainsString('pool-9', $messages);

        $this->assertFormShowsError('pool_url', $url);
    }

    /** @return array<string, array{string}> */
    public static function invalidWorkerNames(): array
    {
        return [
            'empty' => [''],
            '65 characters' => [str_repeat('w', 65)],
            'space' => ['rig 1'],
            'slash' => ['rig/1'],
            'colon' => ['rig:1'],
            'trailing line break' => ["rig1\n"],
            'leading space (not trimmed)' => [' rig1'],
            'non-ASCII letter' => ['rïg1'],
        ];
    }

    #[DataProvider('invalidWorkerNames')]
    #[Group('req-3.6')]
    public function test_3_6_an_empty_too_long_or_badly_formed_worker_name_is_refused(string $worker): void
    {
        $this->postInvalid('worker_name', $worker);
        $this->assertFormShowsError('worker_name', $worker);
    }

    /** @return array<string, array{string}> */
    public static function namesWithHiddenCharacters(): array
    {
        return [
            'U+202E right-to-left override' => ["Rig \u{202E}1 gir"],
            'U+2066 left-to-right isolate' => ["Rig \u{2066}1"],
            'U+0007 bell (control)' => ["Rig\u{0007}1"],
            'line break inside' => ["Rig\n1"],
        ];
    }

    #[DataProvider('namesWithHiddenCharacters')]
    #[Group('req-10.10')]
    public function test_10_10_a_miner_name_with_control_or_text_direction_characters_is_refused(string $name): void
    {
        $this->postInvalid('name', $name)->assertSessionHasErrors([
            'name' => 'The name must not contain control characters or text direction characters.',
        ]);

        $this->assertFormShowsError('name', $name);
    }

    /** Controls for 3.3, 3.4 and 3.6: the limits themselves are accepted. */
    #[Group('req-3.3')]
    #[Group('req-3.4')]
    #[Group('req-3.6')]
    public function test_3_3_3_4_3_6_values_at_the_limits_are_accepted(): void
    {
        $user = User::factory()->create();

        $accepted = [
            ['name' => str_repeat('a', 100)],
            ['name' => str_repeat('ä', 100)],
            ['ip_address' => '2001:db8::10'],
            ['ip_address' => '::ffff:192.0.2.10'],
            ['worker_name' => str_repeat('w', 64)],
            ['worker_name' => 'A.b_C-9'],
        ];

        foreach ($accepted as $override) {
            $this->actingAs($user)
                ->post(route('miners.store'), $override + self::VALID)
                ->assertRedirect(route('miners.index'))
                ->assertSessionHasNoErrors();
        }

        $this->assertSame(count($accepted), $user->miners()->count());
    }

    /**
     * Post the valid miner with one field replaced: back to the form with an error on that field
     * only, and nothing stored.
     */
    private function postInvalid(string $field, string $value): TestResponse
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->from(route('miners.create'))
            ->post(route('miners.store'), [$field => $value] + self::VALID)
            ->assertRedirect(route('miners.create'))
            ->assertSessionHasErrors($field)
            ->assertSessionDoesntHaveErrors(array_values(array_diff(array_keys(self::VALID), [$field])));

        $this->assertSame(0, Miner::query()->count(), 'Nothing is stored.');

        return $response;
    }

    /**
     * The form the user is sent back to marks the field as invalid, describes it with its error and
     * lists the error in the summary (design TD11). It posts again and follows the redirect: the
     * session assertions of postInvalid() restart the session store, and a second restart in the
     * same process would lose the flashed errors (see Tests\TestCase::flashedErrors()).
     */
    private function assertFormShowsError(string $field, string $value): void
    {
        $response = $this->from(route('miners.create'))
            ->followingRedirects()
            ->post(route('miners.store'), [$field => $value] + self::VALID)
            ->assertOk();

        $document = $this->document($response);
        $input = $document->querySelector('input#'.$field);

        $this->assertSame('true', $input?->getAttribute('aria-invalid'), $field);
        $this->assertSame($field.'-error', $input?->getAttribute('aria-describedby'), $field);
        $this->assertNotSame('', trim((string) $document->querySelector('#'.$field.'-error')?->textContent), $field);
        $this->assertNotNull($document->querySelector('#error-summary a[href="#'.$field.'"]'), $field);
        $this->assertStringStartsWith('Error: ', (string) $document->querySelector('title')?->textContent);
    }

    private function document(TestResponse $response): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    }
}
