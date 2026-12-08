<?php

namespace Tests\Feature\ProfileSmoke;

use App\Exceptions\ImageRejected;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ImageFixtures;
use Tests\TestCase;

/**
 * Task 10: the profile page and the avatar in the navigation (7.1; design "API contracts" >
 * profile.show, TD11). Visual design comes in task 16.
 */
final class ProfilePageTest extends TestCase
{
    use InteractsWithProfilePictures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('profile_pictures');
    }

    #[Group('req-7.1')]
    public function test_7_1_the_profile_page_has_the_upload_form_and_initials_without_a_picture(): void
    {
        $user = User::factory()->create(['name' => 'Ada Lovelace']);

        $response = $this->actingAs($user)->get(route('profile.show'))
            ->assertOk()
            ->assertSeeText('Your profile')
            ->assertSeeText('You have no profile picture yet.');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'), 'NFR-10');

        $page = $this->document($response);

        $form = $page->querySelector('form[data-profile-picture-form]');
        $this->assertNotNull($form);
        $this->assertSame(route('profile-pictures.store'), $form->getAttribute('action'));
        $this->assertSame('POST', $form->getAttribute('method'));
        $this->assertSame('multipart/form-data', $form->getAttribute('enctype'));
        $this->assertNotNull($form->querySelector('input[name="_token"]'));

        $input = $form->querySelector('input#picture');
        $this->assertNotNull($input);
        $this->assertSame('picture', $input->getAttribute('name'));
        $this->assertSame('file', $input->getAttribute('type'));
        $this->assertSame('image/jpeg,image/png,image/webp', $input->getAttribute('accept'));
        $this->assertNull($input->getAttribute('value'));
        $this->assertNotSame('', trim((string) $page->querySelector('label[for="picture"]')?->textContent));

        $this->assertSame(route('settings.two-factor'), $page->querySelector('main a[href="'.route('settings.two-factor').'"]')?->getAttribute('href'));

        // No picture: initials in the page and in the navigation, and no image anywhere.
        $this->assertSame('AL', trim((string) $page->querySelector('main [data-avatar="initials"]')?->textContent));
        $this->assertSame('AL', trim((string) $page->querySelector('header [data-avatar="initials"]')?->textContent));
        $this->assertSame(0, $page->querySelectorAll('img')->length);

        // The navigation links to the profile page and marks it as the current page.
        $this->assertSame('page', $page->querySelector('header nav a[href="'.route('profile.show').'"]')?->getAttribute('aria-current'));
    }

    /** 7.1: after an upload the picture is shown on the profile page and in the navigation. */
    #[Group('req-7.1')]
    public function test_7_1_the_picture_is_shown_on_the_profile_page_and_in_the_navigation(): void
    {
        $user = User::factory()->create(['name' => 'Ada Lovelace']);

        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::png(), 'me.png', 'image/png'))
            ->assertRedirect(route('profile.show'));

        $page = $this->document(
            $this->actingAs($user->fresh())->get(route('profile.show'))->assertOk()->assertSeeText('Profile picture updated.'),
        );

        $src = route('profile-pictures.show', $user);

        foreach (['main', 'header'] as $region) {
            $image = $page->querySelector($region.' img[data-avatar="picture"]');

            $this->assertNotNull($image, $region);
            $this->assertSame($src, $image->getAttribute('src'), $region);
            $this->assertNotSame('', trim((string) $image->getAttribute('alt')), $region.': the image has alt text');
            $this->assertNull($page->querySelector($region.' [data-avatar="initials"]'), $region);
        }

        $this->assertNull($page->querySelector('[data-no-profile-picture]'));

        // The same navigation avatar on every signed-in page.
        $miners = $this->document($this->actingAs($user->fresh())->get(route('miners.index'))->assertOk());
        $this->assertSame($src, $miners->querySelector('header img[data-avatar="picture"]')?->getAttribute('src'));
    }

    /** TD11, NFR-6: a refused upload comes back to the page with the field error and summary. */
    #[Group('req-7.3')]
    public function test_7_3_a_refused_upload_is_shown_on_the_field(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->from(route('profile.show'))
            ->followingRedirects()
            ->post(route('profile-pictures.store'), ['picture' => ImageFixtures::upload(ImageFixtures::phpScript(), 'shell.jpg', 'image/jpeg')])
            ->assertOk();

        $page = $this->document($response);

        $this->assertSame('true', $page->querySelector('input#picture')?->getAttribute('aria-invalid'));
        $this->assertSame('picture-error', $page->querySelector('input#picture')?->getAttribute('aria-describedby'));
        $this->assertStringContainsString(ImageRejected::NOT_AN_ALLOWED_IMAGE, (string) $page->querySelector('#picture-error')?->textContent);
        $this->assertSame('#picture', $page->querySelector('#error-summary a')?->getAttribute('href'));
        $this->assertStringStartsWith('Error: ', (string) $page->querySelector('title')?->textContent);
    }

    /**
     * A refused upload always leads back to the profile page when the browser sends no Referer,
     * whatever the session's "previous URL" is ($redirectRoute). Loading the avatar no longer sets
     * that URL (App\Http\Middleware\StartSession, task 10a; PreviousUrlTest), so another page is
     * visited last to make the previous URL something other than the profile page.
     */
    #[Group('req-7.3')]
    public function test_7_3_a_refused_upload_returns_to_the_profile_page_even_without_a_referer(): void
    {
        $user = User::factory()->create();

        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::png(), 'me.png', 'image/png'))->assertSessionHasNoErrors();
        $this->flushHeaders();
        $this->actingAs($user->fresh());

        $this->get(route('profile.show'))->assertOk();
        $this->get(route('profile-pictures.show', $user))->assertOk();
        $this->get(route('miners.index'))->assertOk();
        $this->assertSame(route('miners.index'), url()->previous(), 'Precondition: the previous URL is another page.');

        // Refused by the Form Request (layer 0/1) and by the Action (PHP code).
        $this->post(route('profile-pictures.store'), ['picture' => ImageFixtures::upload(ImageFixtures::png(), 'photo.php', 'image/png')])
            ->assertRedirect(route('profile.show'));
        $this->post(route('profile-pictures.store'), ['picture' => ImageFixtures::upload(ImageFixtures::jpegWithCommentPayload(), 'photo.jpg', 'image/jpeg')])
            ->assertRedirect(route('profile.show'));
    }

    #[Group('req-7.1')]
    public function test_7_1_a_guest_is_sent_to_the_sign_in_page(): void
    {
        $this->get(route('profile.show'))->assertRedirect(route('login'));
        $this->post(route('profile-pictures.store'), ['picture' => ImageFixtures::upload(ImageFixtures::png(), 'a.png', 'image/png')])
            ->assertRedirect(route('login'));

        $this->assertSame([], $this->storedFiles());
    }
}
