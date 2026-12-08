<?php

namespace Tests\Feature\AuthSmoke;

use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Task 5: the Blade views registered for Fortify's GET routes render with the security headers
 * (NFR-2, NFR-10) and follow the markup conventions of design TD11. The full accessibility tests
 * come in task 17.
 */
final class AuthPagesTest extends TestCase
{
    use RefreshDatabase;

    /** The views this task added; none may use inline code or load anything from elsewhere. */
    private const VIEW_DIRECTORIES = ['auth', 'layouts', 'components'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    #[Group('req-nfr2')]
    #[Group('req-nfr10')]
    public function test_nfr10_sign_in_and_registration_pages_answer_200_with_the_security_headers(): void
    {
        foreach (['/login' => 'Sign in', '/register' => 'Create an account'] as $uri => $heading) {
            $response = $this->get($uri)->assertOk()->assertSeeText($heading);

            $this->assertHardened($response, $uri);
            $this->assertNoInlineOrExternalResources($response, $uri);
        }
    }

    #[Group('req-nfr2')]
    #[Group('req-nfr10')]
    public function test_nfr10_password_confirmation_and_2fa_challenge_pages_answer_200_with_the_security_headers(): void
    {
        $user = User::factory()->create(['name' => 'Dana Example']);

        $confirm = $this->actingAs($user)->get('/user/confirm-password')->assertOk()->assertSeeText('Confirm your password');
        $this->assertHardened($confirm, 'confirm-password');
        $this->assertNoInlineOrExternalResources($confirm, 'confirm-password');
        $this->assertContains('no-store', array_map('trim', explode(',', (string) $confirm->headers->get('Cache-Control'))));

        // The app layout: the user's name and a POST sign-out form with a CSRF token.
        $document = $this->document($confirm);
        $this->assertSame('Dana Example', $document->querySelector('[data-user-name]')?->textContent);
        $logout = $document->querySelector('form[action="'.route('logout').'"]');
        $this->assertSame('POST', strtoupper((string) $logout?->getAttribute('method')));
        $this->assertNotNull($logout?->querySelector('input[name="_token"]'));

        $this->startNewBrowserRequest();
        $this->get('/two-factor-challenge')->assertRedirect('/login');

        $challenge = $this->withSession(['login.id' => $user->id])->get('/two-factor-challenge')->assertOk();
        $this->assertHardened($challenge, 'two-factor-challenge');
        $this->assertNoInlineOrExternalResources($challenge, 'two-factor-challenge');

        $document = $this->document($challenge);
        $this->assertSame('one-time-code', $document->querySelector('#code')?->getAttribute('autocomplete'));
        $this->assertSame('numeric', $document->querySelector('#code')?->getAttribute('inputmode'));
        $this->assertNotNull($document->querySelector('#recovery_code'));
    }

    /** Design TD11: labels, ids, autocomplete and a CSRF token on every form. */
    #[Group('req-nfr6')]
    public function test_nfr6_forms_have_labelled_fields_autocomplete_and_csrf_tokens(): void
    {
        $expected = [
            '/login' => ['email' => 'email', 'password' => 'current-password'],
            '/register' => ['name' => 'name', 'email' => 'email', 'password' => 'new-password', 'password_confirmation' => 'new-password'],
        ];

        foreach ($expected as $uri => $fields) {
            $document = $this->document($this->get($uri)->assertOk());

            foreach ($fields as $field => $autocomplete) {
                $input = $document->querySelector('input#'.$field);

                $this->assertInstanceOf(Element::class, $input, "{$uri}: #{$field}");
                $this->assertSame($field, $input->getAttribute('name'), "{$uri}: #{$field} name");
                $this->assertSame($autocomplete, $input->getAttribute('autocomplete'), "{$uri}: #{$field} autocomplete");
                $this->assertNotSame('', trim((string) $document->querySelector('label[for="'.$field.'"]')?->textContent), "{$uri}: visible label for #{$field}");
                $this->assertFalse($input->hasAttribute('aria-invalid'), "{$uri}: #{$field} is not marked invalid without errors");
            }

            foreach ($document->querySelectorAll('form') as $form) {
                $this->assertSame('POST', strtoupper((string) $form->getAttribute('method')), $uri);
                $this->assertNotNull($form->querySelector('input[type="hidden"][name="_token"]'), "{$uri}: CSRF token");
            }
        }
    }

    /** Design TD11: an invalid field is marked, described by its error, and listed in the error summary. */
    #[Group('req-nfr6')]
    public function test_nfr6_errors_are_linked_to_their_fields_and_summarised(): void
    {
        $response = $this->followingRedirects()->from('/register')->post('/register', [
            'name' => '',
            'email' => 'not-an-email',
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertOk();

        $document = $this->document($response);

        $this->assertStringStartsWith('Error: ', $document->title);

        foreach (['name', 'email', 'password'] as $field) {
            $input = $document->querySelector('input#'.$field);
            $error = $document->querySelector('#'.$field.'-error');

            $this->assertSame('true', $input?->getAttribute('aria-invalid'), $field);
            $this->assertSame($field.'-error', $input?->getAttribute('aria-describedby'), $field);
            $this->assertNotNull($error, $field.': error element');
            $this->assertNotNull($document->querySelector('#error-summary a[href="#'.$field.'"]'), $field.': summary link');
        }

        $this->assertStringContainsString('at least 12 characters', (string) $document->querySelector('#password-error')?->textContent);
        $this->assertFalse($document->querySelector('input#password_confirmation')?->hasAttribute('aria-invalid'));
        $this->assertSame('', (string) $document->querySelector('input#password')?->getAttribute('value'), 'Passwords are never refilled.');
        $this->assertSame('not-an-email', $document->querySelector('input#email')?->getAttribute('value'), 'Other fields keep the input.');

        $summary = $document->querySelector('#error-summary');
        $this->assertSame('alert', $summary?->getAttribute('role'));
        $this->assertSame('-1', $summary?->getAttribute('tabindex'));
        $this->assertTrue((bool) $summary?->hasAttribute('autofocus'));
    }

    #[Group('req-nfr10')]
    public function test_nfr10_the_new_views_have_no_inline_code_and_no_external_resources(): void
    {
        $files = [resource_path('views/miners/index.blade.php')];

        foreach (self::VIEW_DIRECTORIES as $directory) {
            foreach (File::allFiles(resource_path('views/'.$directory)) as $file) {
                $files[] = $file->getPathname();
            }
        }

        $this->assertGreaterThanOrEqual(10, count($files));

        foreach ($files as $path) {
            $source = (string) file_get_contents($path);

            foreach (['<script', '<style', 'style=', '{!!', 'http://', 'https://', '//fonts.', '@import'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $source, basename($path).' contains '.$forbidden);
            }
        }
    }

    private function assertHardened(TestResponse $response, string $page): void
    {
        foreach (SecurityHeaders::HEADERS as $name => $value) {
            $this->assertSame($value, $response->headers->get($name), "{$page}: {$name}");
        }

        $this->assertSame(SecurityHeaders::CONTENT_SECURITY_POLICY, $response->headers->get('Content-Security-Policy'), "{$page}: CSP");
    }

    /** No script or style element, no style attribute, and every URL is same-origin. */
    private function assertNoInlineOrExternalResources(TestResponse $response, string $page): void
    {
        $document = $this->document($response);

        $this->assertCount(0, $document->querySelectorAll('script, style, [style]'), "{$page}: inline code");
        $this->assertSame('en', $document->documentElement->getAttribute('lang'), "{$page}: lang");

        foreach ($document->querySelectorAll('[href], [src], [action]') as $element) {
            foreach (['href', 'src', 'action'] as $attribute) {
                $url = $element->getAttribute($attribute);

                if ($url === null) {
                    continue;
                }

                $sameOrigin = str_starts_with($url, '#')
                    || (str_starts_with($url, '/') && ! str_starts_with($url, '//'))
                    || str_starts_with($url, rtrim((string) config('app.url'), '/').'/')
                    || $url === config('app.url');

                $this->assertTrue($sameOrigin, "{$page}: {$attribute}=\"{$url}\" is not same-origin");
            }
        }
    }

    private function document(TestResponse $response): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    }
}
