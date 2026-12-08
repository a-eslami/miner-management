<?php

namespace Tests\Feature\Profile;

use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use FilesystemIterator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Feature\ProfileSmoke\InteractsWithProfilePictures;
use Tests\Support\ImageFixtures;
use Tests\Support\ImageInspector;
use Tests\Support\RouteInventory;
use Tests\TestCase;

/**
 * Task 14b: where profile pictures are stored and how they are read back, one test per criterion
 * (7.7, 7.8, 7.9, 10.7; design "Testing strategy" TS2.4 "7.7, real disk", "API contracts" >
 * profile-pictures.show, ADR-13; threats TH05, TH09).
 *
 * 7.8, 7.9 and 10.7 use the fake profile_pictures disk. 7.7 is about the REAL disk, so that test
 * never fakes it: it makes one real upload and tearDown() deletes every file and directory the test
 * created under the disk root (snapshot before, plain filesystem calls after).
 *
 * Expected header values are written out as the requirements state them, never read from
 * ProfilePictureController::HEADERS, so a changed header fails here. app.debug is off, so the
 * SecurityHeaders middleware would add its own page CSP if the controller had not set one: that is
 * what makes "not overwritten" a real check.
 */
final class ProfilePictureAccessTest extends TestCase
{
    use InteractsWithProfilePictures;
    use RefreshDatabase;

    /** A client file name that must never appear in a response (10.7: server-generated name). */
    private const CLIENT_NAME = 'Seaside-Holiday-Ruth.png';

    /** The 7.7 real-disk root as configured, while the real-disk test runs; null otherwise. */
    private ?string $realRoot = null;

    /** @var list<string> paths under the real root (relative) that existed before the 7.7 test */
    private array $realRootBefore = [];

    private bool $realRootExisted = false;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    protected function tearDown(): void
    {
        try {
            $this->removeWhatTheRealDiskTestCreated();
        } finally {
            parent::tearDown();
        }
    }

    // ---------------------------------------------------------------------------------------------
    // 7.7 Stored outside the web server's public directory (real disk)
    // ---------------------------------------------------------------------------------------------

    /**
     * 7.7 (TS2.4 "7.7, real disk"): the disk's real root is under storage/ and not under public/;
     * the disk has no URL, is not served and is private; public/storage does not lead to it; one
     * real upload lands under the private root and nothing appears under public/; and no route but
     * the authenticated picture route can return a stored file. The gate's curl of /storage/<name>
     * against the running container covers the web server itself (partial here).
     */
    #[Group('req-7.7')]
    public function test_7_7_pictures_stored_outside_public_directory(): void
    {
        // The configuration.
        $config = config('filesystems.disks.profile_pictures');
        $this->assertIsArray($config);
        $this->assertSame('local', $config['driver']);
        $this->assertArrayNotHasKey('url', $config, 'No public URL can be built for a picture.');
        $this->assertFalse((bool) ($config['serve'] ?? false), 'No storage/{path} file server for the disk.');
        $this->assertSame('private', $config['visibility'] ?? null, 'Private visibility.');

        foreach ((array) config('filesystems.disks') as $name => $disk) {
            if (is_array($disk) && ($disk['driver'] ?? null) === 'local') {
                $this->assertFalse((bool) ($disk['serve'] ?? false), "The local disk [{$name}] is not served.");
            }
        }

        // Snapshot before the real upload, so tearDown() removes only what this test creates.
        $root = rtrim((string) $config['root'], '/');
        $this->realRoot = $root;
        $this->realRootExisted = is_dir($root);
        $this->realRootBefore = $this->realRootExisted ? $this->relativeFiles($root) : [];
        $publicBefore = $this->filesUnder(public_path());

        // The disk the app resolves is the real one, at the configured root.
        $disk = Storage::disk('profile_pictures');
        $this->assertSame($root.'/', rtrim($disk->path(''), '/').'/', 'The real disk, not a fake.');

        // One real upload.
        $user = User::factory()->create();
        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::png(32, 32), self::CLIENT_NAME, 'image/png'))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasNoErrors();

        $name = $this->rawPicturePath($user);
        $this->assertIsString($name);
        $this->assertMatchesRegularExpression(self::STORED_NAME, $name);

        // The real root: under storage/, not under public/.
        $realRoot = realpath($root);
        $realStorage = realpath(storage_path());
        $realPublic = realpath(public_path());
        $this->assertIsString($realRoot);
        $this->assertIsString($realStorage);
        $this->assertIsString($realPublic);
        $this->assertStringStartsWith($realStorage.'/', $realRoot.'/', 'The disk root is under storage/.');
        $this->assertStringStartsNotWith($realPublic.'/', $realRoot.'/', 'The disk root is not under public/.');
        $this->assertStringStartsNotWith($realPublic.'/', $realStorage.'/', 'storage/ is not under public/.');

        // The upload is a file under the private root, private to the app user, and the only new file.
        $file = $realRoot.'/'.$name;
        $this->assertFileExists($file);
        $this->assertSame($realRoot.'/'.$name, realpath($file));
        $this->assertSame(0600, fileperms($file) & 0777, 'Private visibility: readable by the app user only.');
        $this->assertSame([$name], array_values(array_diff($this->relativeFiles($realRoot), $this->realRootBefore)));
        $stored = (string) file_get_contents($file);
        $this->assertSame('webp', ImageInspector::format($stored));

        // Nothing appears under public/, under that name or any other.
        $publicAfter = $this->filesUnder(public_path());
        $this->assertSame($publicBefore, $publicAfter, 'Nothing new under public/.');
        $this->assertSame([], array_values(array_filter(
            $publicAfter,
            static fn (string $path): bool => str_contains($path, $name),
        )), 'No file named like the picture under public/.');

        // public/storage is absent, or does not lead to the disk root or anything above it.
        $link = public_path('storage');
        if (file_exists($link) || is_link($link)) {
            $target = realpath($link);
            if ($target !== false) {
                $this->assertStringStartsNotWith($target.'/', $realRoot.'/', 'public/storage does not lead to the pictures.');
            }
        } else {
            $this->assertFileDoesNotExist($link);
        }

        // Routes: no storage/{path} file server, no catch-all, and only the owner-only route reads
        // a picture.
        $routes = RouteInventory::routes();
        $this->assertSame([], $routes->filter(
            static fn (RoutingRoute $route): bool => str_starts_with($route->uri(), 'storage')
                || str_starts_with((string) $route->getName(), 'storage.'),
        )->map(static fn (RoutingRoute $route): string => RouteInventory::describe($route))->values()->all(), 'No storage/{path} route.');
        $this->assertSame([], $routes->filter(
            static fn (RoutingRoute $route): bool => $route->isFallback
                || array_intersect(array_values($route->wheres), ['.*', '.+', '(.*)', '(.+)']) !== [],
        )->map(static fn (RoutingRoute $route): string => RouteInventory::describe($route))->values()->all(), 'No catch-all route.');

        $pictureReaders = RouteInventory::get()->filter(
            static fn (RoutingRoute $route): bool => str_contains($route->uri(), 'picture')
                || str_contains($route->getActionName(), 'ProfilePictureController'),
        );
        $this->assertSame(
            ['GET profile-pictures/{user} (profile-pictures.show)'],
            $pictureReaders->map(static fn (RoutingRoute $route): string => RouteInventory::describe($route))->values()->all(),
        );
        $this->assertContains('auth', RouteInventory::declaredMiddleware($pictureReaders->first()));
        $this->assertContains('can:viewProfilePicture,user', RouteInventory::declaredMiddleware($pictureReaders->first()));

        // The stored file cannot be fetched by any storage-like path, even by its owner.
        foreach ([
            '/storage/'.$name,
            '/storage/profile-pictures/'.$name,
            '/storage/app/private/profile-pictures/'.$name,
            '/app/private/profile-pictures/'.$name,
            '/private/profile-pictures/'.$name,
            '/profile-pictures/'.$name,
            '/'.$name,
        ] as $path) {
            $response = $this->actingAs($user)->get($path);
            $response->assertNotFound();
            $this->assertStringNotContainsString($stored, (string) $response->getContent(), $path);
        }

        // Control: the authenticated route does return it.
        $this->assertSame($stored, $this->actingAs($user)->get(route('profile-pictures.show', $user))->assertOk()->getContent());
    }

    // ---------------------------------------------------------------------------------------------
    // 7.8 The owner gets their picture as an image, with nosniff
    // ---------------------------------------------------------------------------------------------

    /** 7.8: 200, Content-Type image/webp, X-Content-Type-Options nosniff, body = the stored bytes. */
    #[Group('req-7.8')]
    public function test_7_8_own_picture_served_with_image_type_and_nosniff(): void
    {
        Storage::fake('profile_pictures');
        $user = $this->userWithPicture();
        $stored = $this->storedBytes((string) $this->rawPicturePath($user));
        $this->assertSame('webp', ImageInspector::format($stored), 'Control: the stored file is a WebP.');

        $response = $this->actingAs($user)->get(route('profile-pictures.show', $user));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'image/webp');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame(['image/webp'], $response->headers->all('content-type'), 'One Content-Type, no charset.');
        $this->assertSame(['nosniff'], $response->headers->all('x-content-type-options'), 'One nosniff header.');
        $this->assertSame($stored, $response->getContent(), 'The stored bytes, unchanged.');
    }

    // ---------------------------------------------------------------------------------------------
    // 7.9 Another user's picture is a 404
    // ---------------------------------------------------------------------------------------------

    /**
     * 7.9 (TH09): another user's picture is a 404 with exactly the body and type of the 404 for a
     * user ID that does not exist and for a user without a picture, in HTML and in JSON; the owner
     * gets 200 (control); a guest is sent to sign in.
     */
    #[Group('req-7.9')]
    public function test_7_9_other_users_picture_returns_404(): void
    {
        Storage::fake('profile_pictures');
        $owner = $this->userWithPicture();
        $viewer = User::factory()->create();
        $withoutPicture = User::factory()->create();
        $stored = $this->storedBytes((string) $this->rawPicturePath($owner));
        $missingId = $withoutPicture->id + 1000;

        // Control: the owner gets the picture.
        $this->assertSame($stored, $this->actingAs($owner)->get(route('profile-pictures.show', $owner))->assertOk()->getContent());

        foreach (['html' => false, 'json' => true] as $format => $json) {
            $request = fn (string $uri): TestResponse => $json
                ? $this->actingAs($viewer)->getJson($uri)
                : $this->actingAs($viewer)->get($uri);

            $othersPicture = $request(route('profile-pictures.show', $owner));
            $noSuchUser = $request('/profile-pictures/'.$missingId);
            $noPicture = $request(route('profile-pictures.show', $withoutPicture));

            foreach (['another user' => $othersPicture, 'no such user' => $noSuchUser, 'no picture' => $noPicture] as $case => $response) {
                $response->assertNotFound();
                $this->assertStringNotContainsString($stored, (string) $response->getContent(), "{$format}, {$case}: no picture bytes.");
                $this->assertStringNotContainsString('RIFF', (string) $response->getContent(), "{$format}, {$case}");
                $this->assertNotSame('image/webp', $response->headers->get('Content-Type'), "{$format}, {$case}");
            }

            foreach (['no such user' => $noSuchUser, 'no picture' => $noPicture] as $case => $response) {
                $this->assertSame($response->getContent(), $othersPicture->getContent(), "{$format}: the same body as for {$case}.");
                $this->assertSame($response->headers->get('Content-Type'), $othersPicture->headers->get('Content-Type'), "{$format}: the same type as for {$case}.");
            }

            if ($json) {
                $othersPicture->assertExactJson(['message' => 'Not found.']);
            } else {
                $this->assertStringStartsWith('text/html', (string) $othersPicture->headers->get('Content-Type'));
            }
        }

        // The owner's picture is untouched by the attempts.
        $this->assertSame([(string) $this->rawPicturePath($owner)], $this->storedFiles());

        // A guest is sent to sign in.
        $this->startNewBrowserRequest();
        $this->get(route('profile-pictures.show', $owner))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    // ---------------------------------------------------------------------------------------------
    // 10.7 Hardening headers on the picture response
    // ---------------------------------------------------------------------------------------------

    /**
     * 10.7 (TH05): the picture is sent with CSP "default-src 'none'; sandbox", Content-Disposition
     * inline with a server-generated file name (never the client's), Cache-Control private and
     * no-store, and CORP same-origin; the SecurityHeaders middleware ran (X-Frame-Options) but did
     * not replace any of them.
     */
    #[Group('req-10.7')]
    public function test_10_7_picture_response_sends_csp_sandbox_disposition_cache_and_corp(): void
    {
        Storage::fake('profile_pictures');
        $user = $this->userWithPicture();
        $storedName = (string) $this->rawPicturePath($user);

        $response = $this->actingAs($user)->get(route('profile-pictures.show', $user))->assertOk();

        // Content-Security-Policy: exactly the sandbox policy, once, not the page policy.
        $this->assertSame(["default-src 'none'; sandbox"], $response->headers->all('content-security-policy'));
        $this->assertNotSame(SecurityHeaders::CONTENT_SECURITY_POLICY, $response->headers->get('Content-Security-Policy'));

        // Content-Disposition: inline, with the server's file name only.
        $this->assertSame(['inline; filename="profile-picture.webp"'], $response->headers->all('content-disposition'));
        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringStartsWith('inline;', $disposition);
        $this->assertStringNotContainsString('attachment', $disposition);

        // The client's file name appears in no header and not in the body.
        foreach ([self::CLIENT_NAME, 'Seaside', 'Holiday', 'Ruth'] as $clientPart) {
            $this->assertStringNotContainsString($clientPart, (string) $response->headers, "No header holds [{$clientPart}].");
            $this->assertStringNotContainsString($clientPart, (string) $response->getContent(), "The body does not hold [{$clientPart}].");
        }

        // Cache-Control: private and no-store (Symfony sorts directives, so check directives).
        $this->assertCount(1, $response->headers->all('cache-control'), 'One Cache-Control header.');
        $this->assertTrue($response->headers->hasCacheControlDirective('private'), 'Cache-Control: private');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'), 'Cache-Control: no-store');
        $this->assertFalse($response->headers->hasCacheControlDirective('public'), 'Never public.');
        $this->assertNull($response->headers->getCacheControlDirective('max-age'), 'No max-age.');
        $this->assertNull($response->headers->getCacheControlDirective('s-maxage'), 'No s-maxage.');

        // Cross-Origin-Resource-Policy: same-origin.
        $this->assertSame(['same-origin'], $response->headers->all('cross-origin-resource-policy'));

        // The middleware ran (its own headers are there) and replaced none of the above.
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertSame(['nosniff'], $response->headers->all('x-content-type-options'));
        $this->assertSame(['image/webp'], $response->headers->all('content-type'));

        // Control: a page in the same session gets the middleware's page CSP, so its absence above
        // is the controller's doing.
        $this->actingAs($user)->get(route('profile.show'))
            ->assertOk()
            ->assertHeader('Content-Security-Policy', SecurityHeaders::CONTENT_SECURITY_POLICY);
        $this->assertStringNotContainsString($storedName, $disposition, 'Not even the stored name.');
    }

    // ---------------------------------------------------------------------------------------------

    /** A user whose picture was uploaded as CLIENT_NAME (fake disk). */
    private function userWithPicture(): User
    {
        $user = User::factory()->create();

        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::png(48, 24), self::CLIENT_NAME, 'image/png'))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasNoErrors();

        $this->assertMatchesRegularExpression(self::STORED_NAME, (string) $this->rawPicturePath($user));
        $this->assertSame([$this->rawPicturePath($user)], $this->storedFiles());

        return $user->fresh();
    }

    /**
     * Every file and directory under $root, relative to it, sorted.
     *
     * @return list<string>
     */
    private function relativeFiles(string $root): array
    {
        if (! is_dir($root)) {
            return [];
        }

        $paths = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            $paths[] = substr($file->getPathname(), strlen(rtrim($root, '/')) + 1);
        }

        sort($paths);

        return $paths;
    }

    /**
     * Every file under $root with its size, sorted (TS2.4 "listings identical before and after").
     *
     * @return list<string>
     */
    private function filesUnder(string $root): array
    {
        $files = [];

        if (is_dir($root)) {
            /** @var SplFileInfo $file */
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
                $files[] = $file->getPathname().' '.$file->getSize();
            }
        }

        sort($files);

        return $files;
    }

    /** Delete what the 7.7 test created on the real disk: new files, then new directories. */
    private function removeWhatTheRealDiskTestCreated(): void
    {
        if ($this->realRoot === null || ! is_dir($this->realRoot)) {
            return;
        }

        $created = array_diff($this->relativeFiles($this->realRoot), $this->realRootBefore);
        rsort($created); // Deepest paths first, so directories are empty when removed.

        foreach ($created as $relative) {
            $path = $this->realRoot.'/'.$relative;

            if (is_file($path) || is_link($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                rmdir($path);
            }
        }

        if (! $this->realRootExisted && $this->relativeFiles($this->realRoot) === []) {
            rmdir($this->realRoot);
        }

        $this->realRoot = null;
    }
}
