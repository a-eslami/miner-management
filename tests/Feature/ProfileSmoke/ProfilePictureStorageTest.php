<?php

namespace Tests\Feature\ProfileSmoke;

use App\Actions\StoreProfilePicture;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ImageFixtures;
use Tests\Support\RouteInventory;
use Tests\TestCase;

/**
 * Task 10: where pictures live and how they are written (7.6, 7.7, 7.10; design "Upload: why a
 * disguised script can never run", layers 3-4; ADR-13; threats TH03, TH08, TH09).
 */
final class ProfilePictureStorageTest extends TestCase
{
    use InteractsWithProfilePictures;
    use RefreshDatabase;

    /**
     * 7.7: the disk is private and outside the web root. Read from the configuration only; the
     * real disk is never resolved here.
     */
    #[Group('req-7.7')]
    public function test_7_7_the_disk_is_under_storage_and_never_served(): void
    {
        $disk = config('filesystems.disks.profile_pictures');
        $this->assertIsArray($disk);

        $root = (string) $disk['root'];
        $this->assertSame(storage_path('app/private/profile-pictures'), $root);
        $this->assertStringStartsWith(rtrim(storage_path(), '/').'/', $root, 'Under storage/.');
        $this->assertStringStartsNotWith(rtrim(public_path(), '/').'/', $root, 'Not under public/.');
        $this->assertStringStartsNotWith(rtrim(public_path(), '/').'/', rtrim(storage_path(), '/').'/');

        $this->assertSame('local', $disk['driver']);
        $this->assertSame('private', $disk['visibility']);
        $this->assertArrayNotHasKey('url', $disk, 'No public URL can be built for a picture.');
        $this->assertFalse($disk['serve'], 'No storage/{path} file server.');
        $this->assertTrue($disk['throw']);

        // No route serves files from storage: the only way to a picture is the owner-only route.
        $this->assertFalse(file_exists(public_path('storage')), 'No public/storage link.');
        $storageRoutes = RouteInventory::routes()->filter(
            static fn (RoutingRoute $route): bool => str_starts_with($route->uri(), 'storage')
                || str_starts_with((string) $route->getName(), 'storage.'),
        );
        $this->assertSame([], $storageRoutes->map(fn (RoutingRoute $route) => RouteInventory::describe($route))->values()->all());

        $pictureRoutes = RouteInventory::get()->filter(static fn (RoutingRoute $route): bool => str_contains($route->uri(), 'picture'));
        $this->assertSame(['GET profile-pictures/{user} (profile-pictures.show)'], $pictureRoutes->map(fn (RoutingRoute $route) => RouteInventory::describe($route))->values()->all());
        $this->assertSame(['web', 'auth', 'can:viewProfilePicture,user'], RouteInventory::declaredMiddleware($pictureRoutes->first()));

        $user = User::factory()->create();
        $this->actingAs($user)->get('/storage/app/private/profile-pictures/'.str_repeat('a', 40).'.webp')->assertNotFound();
        $this->actingAs($user)->get('/storage/profile-pictures/'.str_repeat('a', 40).'.webp')->assertNotFound();
    }

    /** The upload route: auth, then the limiter (10.6). */
    #[Group('req-10.6')]
    public function test_10_6_the_upload_route_is_signed_in_and_throttled(): void
    {
        $route = RouteInventory::routes()->first(fn (RoutingRoute $route) => $route->getName() === 'profile-pictures.store');

        $this->assertNotNull($route);
        $this->assertSame('POST profile-pictures (profile-pictures.store)', RouteInventory::describe($route));
        $this->assertSame(['web', 'auth', 'throttle:profile-picture'], RouteInventory::declaredMiddleware($route));
    }

    /** Data model: users.profile_picture_path is a nullable string of up to 64 characters. */
    #[Group('req-7.6')]
    public function test_7_6_the_column_is_a_nullable_short_string_and_not_fillable(): void
    {
        $column = collect(Schema::getColumns('users'))->firstWhere('name', 'profile_picture_path');

        $this->assertNotNull($column);
        $this->assertTrue($column['nullable']);
        $this->assertSame('varchar', $column['type_name']);

        $this->assertNotContains('profile_picture_path', (new User)->getFillable(), 'Only the Action sets it (TH02).');
        $this->assertContains('profile_picture_path', (new User)->getHidden(), 'Never serialised.');

        $user = User::factory()->create();
        $this->assertNull($user->profile_picture_path);
        $this->assertArrayNotHasKey('profile_picture_path', $user->toArray());
    }

    /**
     * Design sequence "profile picture upload": when the database update fails, the new file is
     * deleted again and the current picture stays, file and path.
     */
    #[Group('req-7.10')]
    public function test_7_10_a_failed_database_update_leaves_no_new_file_and_keeps_the_current_picture(): void
    {
        Storage::fake('profile_pictures');
        $user = User::factory()->create();

        $this->uploadPicture($user, ImageFixtures::upload(ImageFixtures::png(), 'first.png', 'image/png'))->assertSessionHasNoErrors();
        $current = $this->rawPicturePath($user);
        $this->assertSame([$current], $this->storedFiles());

        // SQLite refuses any further change of the column (rolled back with the test).
        DB::unprepared("CREATE TRIGGER minertest_refuse_picture BEFORE UPDATE OF profile_picture_path ON users
            BEGIN SELECT RAISE(ABORT, 'minertest: picture update refused'); END");

        $this->uploadPicture($user->fresh(), ImageFixtures::upload(ImageFixtures::jpeg(), 'second.jpg', 'image/jpeg'))
            ->assertStatus(500);

        $this->assertSame($current, $this->rawPicturePath($user), 'The path is unchanged.');
        $this->assertSame([$current], $this->storedFiles(), 'The new file was deleted; the current one is kept.');
    }

    /** 7.6, TH03: the stored name comes only from Str::random(40), never from the upload. */
    #[Group('req-7.6')]
    public function test_7_6_stored_names_are_recognised_only_in_the_generated_form(): void
    {
        $this->assertTrue(StoreProfilePicture::isStoredName(str_repeat('aZ09', 10).'.webp'));

        foreach ([null, '', 'photo.webp', str_repeat('a', 40).'.php', str_repeat('a', 40).'.webp/', '../'.str_repeat('a', 37).'.webp', str_repeat('a', 40).".webp\n", str_repeat('a', 39).'.webp'] as $value) {
            $this->assertFalse(StoreProfilePicture::isStoredName($value), var_export($value, true));
        }
    }
}
