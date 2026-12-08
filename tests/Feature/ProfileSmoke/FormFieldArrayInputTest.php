<?php

namespace Tests\Feature\ProfileSmoke;

use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Task 10, follow-up from task 9: x-form-field must never render a non-string old() value.
 *
 * A failed validation flashes the input as sent, so `pool_url[]=x` comes back from old() as an
 * array. Rendering it with {{ }} threw a TypeError in e(), and the add-miner page answered 500.
 */
final class FormFieldArrayInputTest extends TestCase
{
    use RefreshDatabase;

    #[Group('req-3.1')]
    #[Group('req-nfr1')]
    public function test_3_1_the_add_miner_page_renders_after_an_array_valued_post(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->from(route('miners.create'))
            ->followingRedirects()
            ->post(route('miners.store'), [
                'name' => ['Rig', 'two'],
                'ip_address' => ['192.0.2.10'],
                'pool_url' => ['x'],
                'worker_name' => ['nested' => ['rig01']],
            ]);

        // The redirect back to the form is followed: the page renders, with an error per field.
        $response->assertOk()->assertSeeText('Add a miner');

        $page = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);

        foreach (['name', 'ip_address', 'pool_url', 'worker_name'] as $field) {
            $input = $page->querySelector('input#'.$field);

            $this->assertNotNull($input, $field);
            $this->assertSame('', $input->getAttribute('value'), $field.': an array is never echoed back');
            $this->assertSame('true', $input->getAttribute('aria-invalid'), $field);
        }

        $this->assertDatabaseCount('miners', 0);
    }

    #[Group('req-3.1')]
    public function test_3_1_string_old_input_is_still_refilled(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->from(route('miners.create'))
            ->followingRedirects()
            ->post(route('miners.store'), [
                'name' => 'Rig <one>',
                'ip_address' => 'not an ip',
                'pool_url' => 'stratum+tcp://pool.example.com:3333',
                'worker_name' => 'rig01',
            ])
            ->assertOk();

        $page = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);

        $this->assertSame('Rig <one>', $page->querySelector('input#name')?->getAttribute('value'));
        $this->assertSame('not an ip', $page->querySelector('input#ip_address')?->getAttribute('value'));
        $this->assertSame('true', $page->querySelector('input#ip_address')?->getAttribute('aria-invalid'));
        $this->assertNull($page->querySelector('input#name')?->getAttribute('aria-invalid'));
    }
}
