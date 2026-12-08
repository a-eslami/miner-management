<?php

namespace Tests\Feature\Accessibility;

use App\Models\Miner;
use App\Models\PoolChangeLog;
use App\Models\User;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Feature\Auth\ProtectedPages;
use Tests\Support\ImageFixtures;
use Tests\Support\RouteInventory;
use Tests\Support\Totp;
use Tests\Support\TwoFactorHelpers;
use Tests\TestCase;

/**
 * NFR-6, accessibility: the automated part (task 17; design TS6 "NFR-6, accessibility", TD11,
 * traceability row NFR-6).
 *
 * Every HTML page is rendered through the kernel and parsed with Dom\HTMLDocument (MarkupAudit):
 * the pages from RouteInventory::htmlPages(), pinned against ProtectedPages, as the visitor who can
 * open them; the miner list empty, full and on page 2; a miner with a two-page history; the
 * profile with and without a picture; the 2FA settings page off, pending and on; the 2FA
 * challenge; password confirmation; and the error pages 404, 419, 429 and 500. "home" only
 * redirects, so it has no markup of its own. Each failed form (register, sign in, add miner, change
 * pool URL, upload, 2FA confirm, 2FA challenge with a code and with a recovery code, password
 * confirmation) is re-rendered and checked for linked, announced errors.
 *
 * What stays manual (task 22/26 verification gate, in a real browser against the running stack):
 *   [ ] Keyboard only, every flow: register, sign in, 2FA setup and challenge (code and recovery
 *       code), add a miner, change the pool URL, upload a picture, regenerate and disable 2FA, sign
 *       out. Tab order follows the visual order; nothing needs a mouse; no keyboard trap; the
 *       skip link appears on first Tab and moves focus to the main content; the error summary
 *       takes focus after a failed submit and its links move focus to the field.
 *   [ ] Focus is visible on every link, button, field, summary, table region and the error summary
 *       (3px ring), on every background, and is never hidden under another element.
 *   [ ] Contrast: text 4.5:1 (3:1 large), field borders, focus ring and icons 3:1, in every state
 *       (hover, invalid, disabled text, muted text).
 *   [ ] 200% browser zoom: no lost content or function, no overlap.
 *   [ ] Reflow at 320 px and 375 px wide: no horizontal page scroll; only the table regions scroll.
 *   [ ] Targets at least 24 x 24 px; text spacing override (WCAG 1.4.12) loses no text.
 *   [ ] Screen reader spot check: the error summary is announced, the status message after a save
 *       is announced, the QR code's alt and the setup key are read.
 *   [ ] Optional: Lighthouse accessibility audit through the verification agent's tooling (TS6 i).
 */
final class AccessibleMarkupTest extends TestCase
{
    use RefreshDatabase;
    use TwoFactorHelpers;

    /** A password that is never the factory's, for the failed sign-in and password confirmation. */
    private const WRONG_PASSWORD = 'not-the-password-77-cedar';

    private int $users = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        Storage::fake('profile_pictures');
    }

    /** The checks themselves: each flags the violation it is for, and passes good markup. */
    #[Group('req-nfr6')]
    public function test_nfr6_audit_flags_crafted_violations(): void
    {
        $bad = MarkupAudit::parse('<!DOCTYPE html><html lang="de"><head><title> </title></head><body>'
            .'<a href="/x">Home</a><a href="/y"><span aria-hidden="true">x</span></a><button></button>'
            .'<img src="/a.png"><img src="/b.png" alt=""><div tabindex="2">x</div>'
            .'<label for="email" class="sr-only">Email</label><input id="email" name="email">'
            .'<input name="nameless"><input id="other"><label for="ghost">Ghost</label>'
            .'<p id="dup">a</p><p id="dup">b</p><a href="#nowhere">jump</a>'
            .'<div class="table-scroll"><table><caption>T</caption></table></div>'
            .'<main>a</main><main>b</main></body></html>');

        // lang, title, two mains, no header, no nav, no h1.
        $this->assertCount(6, MarkupAudit::structureProblems($bad, requireNav: true), json_encode(MarkupAudit::structureProblems($bad, requireNav: true)));
        $this->assertCount(1, MarkupAudit::skipLinkProblems($bad));
        $this->assertCount(1, MarkupAudit::tabindexProblems($bad));
        $this->assertCount(2, MarkupAudit::imageProblems($bad));
        $this->assertCount(2, MarkupAudit::controlNameProblems($bad));
        $this->assertCount(3, MarkupAudit::idProblems($bad), json_encode(MarkupAudit::idProblems($bad)));
        $this->assertCount(3, MarkupAudit::labelProblems($bad), json_encode(MarkupAudit::labelProblems($bad)));
        $this->assertCount(3, MarkupAudit::scrollRegionProblems($bad), json_encode(MarkupAudit::scrollRegionProblems($bad)));
        $this->assertSame(['#error-summary: missing', '<title>: "" does not start with "Error: "'], array_reverse(MarkupAudit::errorLinkageProblems($bad)));

        // An invalid field the summary does not link to, a link whose field is not marked, and a
        // description that does not hold the message.
        $unlinked = MarkupAudit::parse('<!DOCTYPE html><html lang="en"><head><title>Error: X - Miner Manager</title></head><body>'
            .'<div id="error-summary" role="alert" tabindex="-1" autofocus aria-labelledby="t"><h2 id="t">There is a problem</h2>'
            .'<a href="#name">Name is required.</a><a href="#ip">IP is wrong.</a></div>'
            .'<label for="name">Name</label><input id="name" aria-invalid="true" aria-describedby="name-error"><p id="name-error">Something else</p>'
            .'<label for="ip">IP</label><input id="ip">'
            .'<label for="pool">Pool</label><input id="pool" aria-invalid="true" aria-describedby="pool-error"><p id="pool-error">Bad</p>'
            .'</body></html>');
        $this->assertCount(4, MarkupAudit::errorLinkageProblems($unlinked), json_encode(MarkupAudit::errorLinkageProblems($unlinked)));

        $good = MarkupAudit::parse('<!DOCTYPE html><html lang="en"><head><title>Error: Add a miner - Miner Manager</title></head><body>'
            .'<a href="#main" class="skip-link">Skip to main content</a><header><a href="/"><span aria-hidden="true"></span>Miner Manager</a>'
            .'<nav aria-label="Main"><a href="/miners" aria-current="page">Miners</a></nav></header>'
            .'<main id="main"><h1>Add a miner</h1><img src="/p" alt="Your profile picture"><img src="/d" alt="" aria-hidden="true">'
            .'<div id="error-summary" role="alert" tabindex="-1" autofocus aria-labelledby="t"><h2 id="t">There is a problem</h2>'
            .'<a href="#name">The name field is required.</a></div>'
            .'<label for="name">Name</label><p id="name-error"><span class="sr-only">Error:</span> The name field is required.</p>'
            .'<input id="name" name="name" aria-invalid="true" aria-describedby="name-error"><input type="hidden" name="_token">'
            .'<div class="table-scroll" role="region" tabindex="0" aria-labelledby="c"><table><caption id="c" class="sr-only">Miners</caption></table></div>'
            .'<button type="submit">Add miner</button></main></body></html>');
        $this->assertSame([], MarkupAudit::structureProblems($good, requireNav: true, showsErrors: true));
        $this->assertSame([], array_merge(
            MarkupAudit::skipLinkProblems($good),
            MarkupAudit::tabindexProblems($good),
            MarkupAudit::imageProblems($good),
            MarkupAudit::controlNameProblems($good),
            MarkupAudit::idProblems($good),
            MarkupAudit::labelProblems($good),
            MarkupAudit::scrollRegionProblems($good),
            MarkupAudit::errorLinkageProblems($good),
        ));
        $this->assertSame(['name'], MarkupAudit::summaryTargets($good));
        $this->assertCount(3, MarkupAudit::cleanFormProblems($good), 'The summary, the message and the invalid field.');
    }

    /**
     * Every page: lang="en", a title naming the page, one main, a banner header, a navigation
     * landmark when signed in, one h1, a skip link to the main content first in the tab order, no
     * positive tabindex, alt text on every image, and no error markup when nothing failed.
     */
    #[Group('req-nfr6')]
    public function test_nfr6_pages_have_lang_title_and_alt_text(): void
    {
        $pages = $this->pageDocuments();
        $problems = [];
        $images = 0;

        foreach ($pages as $label => [$document, $signedIn]) {
            $images += $document->querySelectorAll('img')->length;

            foreach ([
                ...MarkupAudit::structureProblems($document, requireNav: $signedIn),
                ...MarkupAudit::skipLinkProblems($document),
                ...MarkupAudit::tabindexProblems($document),
                ...MarkupAudit::imageProblems($document),
                ...MarkupAudit::cleanFormProblems($document),
            ] as $problem) {
                $problems[] = "{$label}: {$problem}";
            }
        }

        $this->assertSame([], $problems);

        // Not vacuous: the pages with the avatar picture and the QR code were among them.
        $this->assertCount(15, $pages, '3 guest pages and 12 signed-in page states.');
        $this->assertGreaterThanOrEqual(8, $images, 'Avatar pictures on the signed-in pages and the QR code.');
        $this->assertNotNull($pages['signed in profile.show'][0]->querySelector('main img[data-avatar="picture"]'));
        $this->assertNotNull($pages['signed in settings.two-factor (pending)'][0]->querySelector('img[data-two-factor-qr-code]'));
    }

    /** Every link, button and summary has an accessible name; IDs are unique and every reference resolves. */
    #[Group('req-nfr6')]
    public function test_nfr6_controls_have_accessible_names_and_ids_are_unique(): void
    {
        $problems = [];
        $controls = 0;

        foreach ($this->pageDocuments() as $label => [$document]) {
            $controls += $document->querySelectorAll('a[href], button, summary')->length;

            foreach ([...MarkupAudit::controlNameProblems($document), ...MarkupAudit::idProblems($document)] as $problem) {
                $problems[] = "{$label}: {$problem}";
            }
        }

        $this->assertSame([], $problems);
        $this->assertGreaterThan(100, $controls, 'Control: the pages hold many links and buttons.');
    }

    /** Every field a user fills in has a visible <label for>, on every page and in every 2FA state. */
    #[Group('req-nfr6')]
    public function test_nfr6_every_input_has_visible_label(): void
    {
        $problems = [];
        $fields = [];

        foreach ($this->pageDocuments() as $label => [$document]) {
            foreach (MarkupAudit::fields($document) as $field) {
                $fields[] = "{$label} #".$field->getAttribute('id');
            }

            foreach (MarkupAudit::labelProblems($document) as $problem) {
                $problems[] = "{$label}: {$problem}";
            }
        }

        $this->assertSame([], $problems);

        // Not vacuous: every form field of the app was seen. No exception was needed: the hidden
        // _token and _method inputs are the only unlabelled inputs, and they are not shown.
        foreach ([
            'guest login #email', 'guest login #password',
            'guest register #name', 'guest register #email', 'guest register #password', 'guest register #password_confirmation',
            'guest two-factor.login #code', 'guest two-factor.login #recovery_code',
            'signed in miners.create #name', 'signed in miners.create #ip_address', 'signed in miners.create #pool_url', 'signed in miners.create #worker_name',
            'signed in miners.show #pool_url', 'signed in password.confirm #password', 'signed in profile.show #picture',
            'signed in settings.two-factor (pending) #code',
        ] as $expected) {
            $this->assertContains($expected, $fields);
        }
    }

    /**
     * After each failed POST the page is shown again with "Error: " in the title, an error summary
     * (role="alert", focused on load) linking to each invalid field, and each invalid field marked
     * aria-invalid="true" and described by the element holding its message.
     */
    #[Group('req-nfr6')]
    public function test_nfr6_errors_announced_and_linked_to_field(): void
    {
        $user = $this->user();
        $miner = Miner::factory()->for($user)->create();
        $pending = $this->enableTwoFactorFor($this->user(), confirmed: false);
        $enabled = $this->enableTwoFactorFor($this->user());

        $scenarios = [
            'register' => [
                fn (): TestResponse => $this->from(route('register'))->post(route('register.store'), [
                    'name' => '', 'email' => 'not-an-email', 'password' => 'short', 'password_confirmation' => 'other',
                ]),
                route('register'),
                ['name', 'email', 'password'],
                false,
            ],
            'sign in' => [
                fn (): TestResponse => $this->from(route('login'))->post(route('login.store'), ['email' => $user->email, 'password' => self::WRONG_PASSWORD]),
                route('login'),
                ['email'],
                false,
            ],
            'add miner' => [
                fn (): TestResponse => $this->actingAs($user)->from(route('miners.create'))->post(route('miners.store'), [
                    'name' => '', 'ip_address' => '999.1.1.1', 'pool_url' => 'http://pool.example.com', 'worker_name' => 'bad name!',
                ]),
                route('miners.create'),
                ['name', 'ip_address', 'pool_url', 'worker_name'],
                true,
            ],
            'change pool URL' => [
                fn (): TestResponse => $this->actingAs($user)->from(route('miners.show', $miner))
                    ->patch(route('miners.pool-url.update', $miner), ['pool_url' => 'http://pool.example.com:3333']),
                route('miners.show', $miner),
                ['pool_url'],
                true,
            ],
            'upload' => [
                fn (): TestResponse => $this->actingAs($user)->from(route('profile.show'))->post(route('profile-pictures.store'), [
                    'picture' => ImageFixtures::upload(ImageFixtures::phpScript(), 'photo.jpg', 'image/jpeg'),
                ]),
                route('profile.show'),
                ['picture'],
                true,
            ],
            '2FA confirm' => [
                fn (): TestResponse => $this->actingWithRecentPassword($pending)->from(route('settings.two-factor'))
                    ->post(route('two-factor.confirm'), ['code' => 'abcdef']),
                route('settings.two-factor'),
                ['code'],
                true,
            ],
            '2FA challenge code' => [
                fn (): TestResponse => $this->withPendingTwoFactorLogin($enabled)->post(route('two-factor.login.store'), ['code' => 'abcdef']),
                route('two-factor.login'),
                ['code'],
                false,
            ],
            '2FA challenge recovery code' => [
                fn (): TestResponse => $this->withPendingTwoFactorLogin($enabled)->post(route('two-factor.login.store'), ['recovery_code' => 'not-a-recovery-code']),
                route('two-factor.login'),
                ['recovery_code'],
                false,
            ],
            'password confirm' => [
                fn (): TestResponse => $this->actingAs($user)->from(route('password.confirm'))
                    ->post(route('password.confirm.store'), ['password' => self::WRONG_PASSWORD]),
                route('password.confirm'),
                ['password'],
                true,
            ],
        ];

        $problems = [];
        $documents = [];

        foreach ($scenarios as $label => [$submit, $page, $fields, $signedIn]) {
            $this->freshBrowser();
            $response = $submit();
            $this->assertSame(302, $response->getStatusCode(), "{$label}: the failed POST redirects back");
            $this->assertSame($page, $response->headers->get('Location'), "{$label}: back to the form");

            $document = MarkupAudit::parse((string) $this->get($page)->assertOk()->getContent());
            $documents[$label] = $document;

            $targets = MarkupAudit::summaryTargets($document);
            if (array_values(array_unique($targets)) !== $fields) {
                $problems[] = "{$label}: the error summary links to ".json_encode($targets).', expected '.json_encode($fields);
            }

            foreach ([
                ...MarkupAudit::errorLinkageProblems($document),
                ...MarkupAudit::structureProblems($document, requireNav: $signedIn, showsErrors: true),
                ...MarkupAudit::labelProblems($document),
                ...MarkupAudit::idProblems($document),
            ] as $problem) {
                $problems[] = "{$label}: {$problem}";
            }
        }

        $this->assertSame([], $problems);

        // The messages are the real ones, next to their fields.
        $this->assertStringContainsString('at least 12 characters', (string) $documents['register']->getElementById('password-error')?->textContent);
        $this->assertStringContainsString('two factor authentication code was invalid', (string) $documents['2FA confirm']->getElementById('code-error')?->textContent);
        $this->assertStringContainsString('two factor recovery code was invalid', (string) $documents['2FA challenge recovery code']->getElementById('recovery_code-error')?->textContent);

        // The 2FA setup stays usable after the error: QR code and setup key are still shown.
        $this->assertNotNull($documents['2FA confirm']->querySelector('img[data-two-factor-qr-code]'));
        $this->assertSame(
            Totp::secret($pending),
            str_replace(' ', '', MarkupAudit::normalise($documents['2FA confirm']->querySelector('[data-two-factor-secret]')?->textContent)),
        );

        // A refused recovery code opens the disclosure, so the summary link reaches its field.
        $this->assertTrue((bool) $documents['2FA challenge recovery code']->getElementById('recovery_code')?->closest('details')?->hasAttribute('open'));
    }

    /** NFR-6's explicit clause: the QR code has alt text, and the secret key is shown as text. */
    #[Group('req-nfr6')]
    public function test_nfr6_2fa_qr_code_has_alt_text_and_secret_key_as_text(): void
    {
        $user = $this->enableTwoFactorFor($this->user(), confirmed: false);

        $document = MarkupAudit::parse((string) $this->actingWithRecentPassword($user)->get(route('settings.two-factor'))->assertOk()->getContent());
        $pending = $document->querySelector('[data-two-factor-state="pending"]');
        $this->assertInstanceOf(Element::class, $pending);

        $images = $pending->querySelectorAll('img');
        $this->assertSame(1, $images->length, 'One image: the QR code.');
        $qr = $images->item(0);
        $this->assertTrue($qr->hasAttribute('data-two-factor-qr-code'));
        $this->assertStringStartsWith('data:image/svg+xml;base64,', (string) $qr->getAttribute('src'));
        $alt = MarkupAudit::normalise($qr->getAttribute('alt'));
        $this->assertStringContainsString('QR code', $alt);
        $this->assertStringContainsString('setup key', $alt, 'The alt text points to the key in text.');
        $this->assertNull($qr->getAttribute('aria-hidden'));

        // The key: plain text, visible, equal to the decrypted secret (grouped by spaces for reading).
        $secret = $pending->querySelector('[data-two-factor-secret]');
        $this->assertInstanceOf(Element::class, $secret);
        $this->assertNull(MarkupAudit::hiddenBy($secret), 'The setup key is visible.');
        $this->assertSame(0, $secret->querySelectorAll('img, svg, canvas, input')->length, 'The setup key is text, not an image or a field.');
        $this->assertSame(Totp::secret($user), str_replace(' ', '', MarkupAudit::visibleText($secret)));
        $this->assertMatchesRegularExpression('/\A[A-Z2-7]{16,}\z/', Totp::secret($user));

        // Off and on show neither the QR code nor a secret.
        foreach (['off' => $this->user(), 'on' => $this->enableTwoFactorFor($this->user())] as $state => $owner) {
            $this->freshBrowser();
            $other = MarkupAudit::parse((string) $this->actingWithRecentPassword($owner)->get(route('settings.two-factor'))->assertOk()->getContent());
            $this->assertNotNull($other->querySelector('[data-two-factor-state="'.$state.'"]'));
            $this->assertNull($other->querySelector('img[data-two-factor-qr-code], [data-two-factor-secret]'), $state);
        }
    }

    /** Tables that may scroll sideways sit in a focusable region labelled by the table's caption. */
    #[Group('req-nfr6')]
    public function test_nfr6_scroll_regions_are_focusable_and_labelled_by_caption(): void
    {
        $problems = [];
        $regions = [];

        foreach ($this->pageDocuments() as $label => [$document]) {
            foreach ($document->querySelectorAll('table') as $table) {
                if ($table->closest('.table-scroll, [role="region"]') === null) {
                    $problems[] = "{$label}: ".MarkupAudit::describe($table).': not inside a scroll region';
                }
            }

            foreach ($document->querySelectorAll('.table-scroll, [role="region"]') as $region) {
                $regions[] = $label;
            }

            foreach (MarkupAudit::scrollRegionProblems($document) as $problem) {
                $problems[] = "{$label}: {$problem}";
            }
        }

        $this->assertSame([], $problems);
        $this->assertSame(
            ['signed in miners.index', 'signed in miners.index (page 2)', 'signed in miners.show', 'signed in miners.show (history page 2)'],
            $regions,
            'The miner list and the pool change history, on both pages.',
        );
    }

    /**
     * The main navigation marks the current section with aria-current="page" (none on password
     * confirmation, which is no section), and the pagination marks the current page.
     */
    #[Group('req-nfr6')]
    public function test_nfr6_navigation_and_pagination_mark_current_page(): void
    {
        $expected = [
            'signed in miners.index' => 'Miners',
            'signed in miners.index (empty)' => 'Miners',
            'signed in miners.index (page 2)' => 'Miners',
            'signed in miners.create' => 'Miners',
            'signed in miners.show' => 'Miners',
            'signed in miners.show (history page 2)' => 'Miners',
            'signed in profile.show' => 'Profile',
            'signed in profile.show (no picture)' => 'Profile',
            'signed in settings.two-factor (off)' => 'Two-factor authentication',
            'signed in settings.two-factor (pending)' => 'Two-factor authentication',
            'signed in settings.two-factor (on)' => 'Two-factor authentication',
            'signed in password.confirm' => null,
        ];
        $pages = $this->pageDocuments();
        $this->assertSame(array_keys($expected), array_values(array_filter(array_keys($pages), static fn (string $label): bool => str_starts_with($label, 'signed in '))));

        foreach ($expected as $label => $current) {
            $nav = $pages[$label][0]->querySelector('header nav[aria-label="Main"]');
            $this->assertInstanceOf(Element::class, $nav, $label);

            $marked = array_map(
                static fn (Element $link): string => MarkupAudit::accessibleName($link),
                iterator_to_array($nav->querySelectorAll('[aria-current]')),
            );
            $this->assertSame($current === null ? [] : [$current], array_values($marked), $label);
            $this->assertSame(0, $nav->querySelectorAll('[aria-current]:not([aria-current="page"])')->length, $label);
        }

        // Pagination: the current page is marked, on the first and the last page of both lists.
        $pagination = [
            'signed in miners.index' => 'Page 1 of 2',
            'signed in miners.index (page 2)' => 'Page 2 of 2',
            'signed in miners.show' => 'Page 1 of 2',
            'signed in miners.show (history page 2)' => 'Page 2 of 2',
        ];

        foreach ($pagination as $label => $text) {
            $navs = $pages[$label][0]->querySelectorAll('nav[data-pagination]');
            $this->assertSame(1, $navs->length, $label);
            $nav = $navs->item(0);
            $this->assertNotSame('', MarkupAudit::accessibleName($nav), "{$label}: the pagination is named");

            $current = $nav->querySelectorAll('[aria-current="page"]');
            $this->assertSame(1, $current->length, $label);
            $this->assertSame($text, MarkupAudit::normalise($current->item(0)?->textContent), $label);

            // The unavailable direction is text marked aria-disabled, the other a real link.
            $this->assertSame(1, $nav->querySelectorAll('[aria-disabled="true"]')->length, $label);
            $this->assertSame(1, $nav->querySelectorAll('a[href][rel="prev"], a[href][rel="next"]')->length, $label);
        }

        $this->assertNull($pages['signed in miners.index (empty)'][0]->querySelector('nav[data-pagination]'), 'One page: no pagination.');
    }

    /** The error pages: lang, title, landmarks, one h1, named controls, unique IDs, no positive tabindex. */
    #[Group('req-nfr6')]
    public function test_nfr6_error_pages_have_lang_title_landmarks_and_named_links(): void
    {
        $problems = [];
        $pages = $this->errorPageDocuments();

        foreach ($pages as $label => $document) {
            foreach ([
                ...MarkupAudit::structureProblems($document, requireNav: false),
                ...MarkupAudit::tabindexProblems($document),
                ...MarkupAudit::imageProblems($document),
                ...MarkupAudit::controlNameProblems($document),
                ...MarkupAudit::idProblems($document),
                ...MarkupAudit::labelProblems($document),
            ] as $problem) {
                $problems[] = "{$label}: {$problem}";
            }
        }

        $this->assertSame([], $problems);
        $this->assertSame(['404 signed in', '404 guest', '429 signed in', '500 signed in', '500 guest', '419 signed in', '419 guest'], array_keys($pages));
    }

    /**
     * The skip link the app and guest layouts start with (to #main), on the error pages too: every
     * page starts its tab order with a way past the header (WCAG 2.4.1, design "Views and
     * components"). The error layout is standalone, so this checks its own markup.
     */
    #[Group('req-nfr6')]
    public function test_nfr6_error_pages_have_skip_link_to_main_content(): void
    {
        $problems = [];

        foreach ($this->errorPageDocuments() as $label => $document) {
            foreach (MarkupAudit::skipLinkProblems($document) as $problem) {
                $problems[] = "{$label}: {$problem}";
            }
        }

        $this->assertSame([], $problems);
    }

    /** The stylesheet keeps a visible focus style and turns motion off for users who ask for it. */
    #[Group('req-nfr6')]
    public function test_nfr6_styles_keep_focus_visible_and_respect_reduced_motion(): void
    {
        $css = (string) file_get_contents(resource_path('css/app.css'));
        $this->assertNotSame('', $css);
        $withoutComments = (string) preg_replace('~/\*.*?\*/~s', '', $css);

        // A :focus-visible rule that draws an outline of some width.
        $this->assertMatchesRegularExpression('/:focus-visible[^{]*\{[^}]*outline:\s*(?!none|0\b)\d/', $withoutComments);
        // Nothing removes the outline without replacing it.
        $this->assertDoesNotMatchRegularExpression('/outline(-style)?:\s*(none|0)\s*[;}!]/', $withoutComments);
        // A reduced-motion block that shortens transitions and animations.
        $this->assertMatchesRegularExpression('/@media\s*\(\s*prefers-reduced-motion:\s*reduce\s*\)\s*\{[^@]*transition-duration[^@]*animation-duration/s', $withoutComments);
        // The skip link is moved off screen until focused, not hidden with display:none.
        $this->assertMatchesRegularExpression('/\.skip-link:focus\s*\{/', $withoutComments);
        $this->assertDoesNotMatchRegularExpression('/\.skip-link\s*\{[^}]*display:\s*none/', $withoutComments);
    }

    /**
     * Every HTML page as the visitor who can open it, in the states that change its markup.
     *
     * @return array<string, array{0: HTMLDocument, 1: bool}> label => [document, signed in]
     */
    private function pageDocuments(): array
    {
        $routes = RouteInventory::htmlPages()->sortBy(static fn (RoutingRoute $route): string => (string) $route->getName())->values();
        $this->assertSame(
            collect(ProtectedPages::GUEST_PAGES)->merge(ProtectedPages::PAGES)->sort()->values()->all(),
            ProtectedPages::names($routes),
            'Every HTML page is either a pinned guest page or a pinned signed-in page.',
        );

        // 26 miners and 26 history entries: two pages each. A profile picture, so the avatar <img> renders.
        $user = $this->user();
        $miner = Miner::factory()->for($user)->create(['name' => 'Rig A11y-01']);
        Miner::factory()->for($user)->count(25)->create();
        PoolChangeLog::factory()->forMiner($miner)->count(26)->create();
        $user->forceFill(['profile_picture_path' => str_repeat('a', 40).'.webp'])->save();
        $user = $user->fresh();
        $newcomer = $this->user();
        $pending = $this->enableTwoFactorFor($this->user(), confirmed: false);
        $enabled = $this->enableTwoFactorFor($this->user());
        $ids = ['miner' => $miner->id, 'user' => $user->id];

        $guest = [];
        $signedIn = [];

        foreach ($routes as $route) {
            $name = (string) $route->getName();
            $url = ProtectedPages::url($route, $ids);
            $this->freshBrowser();

            if ($name === 'home') {
                // Redirect only: no markup of its own.
                $this->get($url)->assertRedirect(route('login'));

                continue;
            }

            if (in_array($name, ProtectedPages::GUEST_PAGES, true)) {
                if ($name === 'two-factor.login') {
                    $this->withPendingTwoFactorLogin($enabled);
                }

                $guest["guest {$name}"] = $this->documentAt($url);

                continue;
            }

            $this->actingWithRecentPassword($user);
            $label = $name === 'settings.two-factor' ? 'signed in settings.two-factor (off)' : "signed in {$name}";
            $signedIn[$label] = $this->documentAt($url);
        }

        $variants = [
            'signed in miners.index (empty)' => [$newcomer, route('miners.index')],
            'signed in miners.index (page 2)' => [$user, route('miners.index', ['page' => 2])],
            'signed in miners.show (history page 2)' => [$user, route('miners.show', ['miner' => $miner, 'history_page' => 2])],
            'signed in profile.show (no picture)' => [$newcomer, route('profile.show')],
            'signed in settings.two-factor (pending)' => [$pending, route('settings.two-factor')],
            'signed in settings.two-factor (on)' => [$enabled, route('settings.two-factor')],
        ];

        foreach ($variants as $label => [$owner, $url]) {
            $this->freshBrowser();
            $this->actingWithRecentPassword($owner);
            $signedIn[$label] = $this->documentAt($url);
        }

        // The states are the ones named.
        $this->assertNotNull($signedIn['signed in miners.index (empty)']->querySelector('[data-empty-state]'));
        $this->assertCount(1, $signedIn['signed in miners.index (page 2)']->querySelectorAll('[data-miner-row]'));
        $this->assertCount(25, $signedIn['signed in miners.index']->querySelectorAll('[data-miner-row]'));
        $this->assertCount(1, $signedIn['signed in miners.show (history page 2)']->querySelectorAll('[data-history-row]'));
        $this->assertNotNull($signedIn['signed in profile.show (no picture)']->querySelector('[data-no-profile-picture]'));
        foreach (['off', 'pending', 'on'] as $state) {
            $this->assertNotNull($signedIn["signed in settings.two-factor ({$state})"]->querySelector('[data-two-factor-state="'.$state.'"]'), $state);
        }

        $order = [
            'signed in miners.index', 'signed in miners.index (empty)', 'signed in miners.index (page 2)', 'signed in miners.create',
            'signed in miners.show', 'signed in miners.show (history page 2)', 'signed in profile.show', 'signed in profile.show (no picture)',
            'signed in settings.two-factor (off)', 'signed in settings.two-factor (pending)', 'signed in settings.two-factor (on)',
            'signed in password.confirm',
        ];
        $this->assertEqualsCanonicalizing($order, array_keys($signedIn));

        $pages = [];
        foreach ($guest as $label => $document) {
            $pages[$label] = [$document, false];
        }
        foreach ($order as $label) {
            $pages[$label] = [$signedIn[$label], true];
        }

        return $pages;
    }

    /**
     * The error pages the app renders: 404 (another user's miner, an unknown URL), 429 (the pool
     * change limit), 500 (a route registered only here that throws) and 419 (real CSRF checking,
     * last, because it leaves the "testing" environment for the rest of the test).
     *
     * @return array<string, HTMLDocument>
     */
    private function errorPageDocuments(): array
    {
        Route::middleware('web')->get('/__a11y/explode', static fn () => throw new RuntimeException('minertest-a11y-500'))->name('a11y.explode');

        $user = $this->user();
        $foreign = Miner::factory()->for($this->user())->create();
        $own = Miner::factory()->for($user)->create(['pool_url' => 'stratum+tcp://pool-1.example.com:3333']);
        $pages = [];

        $this->freshBrowser();
        $pages['404 signed in'] = $this->actingAs($user)->get(route('miners.show', $foreign))->assertNotFound();

        $this->freshBrowser();
        $pages['404 guest'] = $this->get('/__a11y/no-such-page')->assertNotFound();

        $this->freezeTime();
        for ($i = 2; $i <= 6; $i++) {
            $this->freshBrowser();
            $this->actingAs($user)->patch(route('miners.pool-url.update', $own), ['pool_url' => "stratum+tcp://pool-{$i}.example.com:3333"])->assertRedirect();
        }
        $this->freshBrowser();
        $pages['429 signed in'] = $this->actingAs($user)
            ->patch(route('miners.pool-url.update', $own), ['pool_url' => 'stratum+tcp://pool-7.example.com:3333'])->assertStatus(429);

        $this->freshBrowser();
        $pages['500 signed in'] = $this->actingAs($user)->get('/__a11y/explode')->assertStatus(500);

        $this->freshBrowser();
        $pages['500 guest'] = $this->get('/__a11y/explode')->assertStatus(500);

        $this->withRealCsrfProtection();
        $this->freshBrowser();
        $pages['419 signed in'] = $this->actingAs($user)->post(route('miners.store'), ['name' => 'Rig 1'])->assertStatus(419);
        $this->freshBrowser();
        $pages['419 guest'] = $this->post(route('login.store'), ['email' => $user->email, 'password' => self::WRONG_PASSWORD])->assertStatus(419);

        return array_map(function (TestResponse $response): HTMLDocument {
            $this->assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'));

            return MarkupAudit::parse((string) $response->getContent());
        }, $pages);
    }

    private function documentAt(string $url): HTMLDocument
    {
        return MarkupAudit::parse((string) $this->get($url)->assertOk()->getContent());
    }

    private function user(): User
    {
        $this->users++;

        // Loaded back with every column: strict mode refuses to read a column the model never had.
        return User::factory()->create(['name' => "Ada Example {$this->users}", 'email' => "a11y-{$this->users}@example.com"])->fresh();
    }
}
