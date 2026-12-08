<?php

namespace Tests\Feature\ProfileSmoke;

use App\Models\User;
use App\Support\SecurityLog;
use Dom\HTMLDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Monolog\LogRecord;
use Tests\Support\LogCapture;

/**
 * Helpers for the task 10 profile picture tests: upload the way the profile page's form does, and
 * read what was stored. Call Storage::fake('profile_pictures') in setUp.
 */
trait InteractsWithProfilePictures
{
    /** The client address of every request unless a test says otherwise (RFC 5737). */
    protected const CLIENT_IP = '203.0.113.7';

    /** What StoreProfilePicture names a stored picture: 40 letters and digits plus ".webp". */
    protected const STORED_NAME = '/\A[A-Za-z0-9]{40}\.webp\z/';

    /**
     * POST profile-pictures.store as $user from the profile page, with REMOTE_ADDR CLIENT_IP.
     *
     * @param  array<string, mixed>  $extra  other fields sent along
     */
    protected function uploadPicture(User $user, UploadedFile $file, bool $json = false, array $extra = []): TestResponse
    {
        $this->actingAs($user)
            ->withServerVariables(['REMOTE_ADDR' => self::CLIENT_IP])
            ->from(route('profile.show'));

        $data = ['picture' => $file] + $extra;

        return $json
            ? $this->postJson(route('profile-pictures.store'), $data)
            : $this->post(route('profile-pictures.store'), $data);
    }

    /** @return list<string> every file on the (fake) profile_pictures disk */
    protected function storedFiles(): array
    {
        return Storage::disk('profile_pictures')->allFiles();
    }

    protected function storedBytes(string $name): string
    {
        return (string) Storage::disk('profile_pictures')->get($name);
    }

    /** The user's profile_picture_path column as stored. */
    protected function rawPicturePath(User $user): mixed
    {
        return DB::table('users')->where('id', $user->id)->value('profile_picture_path');
    }

    /** 7.3, 7.4, 8.2: no file on the disk and no path on the user. */
    protected function assertNothingStored(User $user): void
    {
        $this->assertSame([], $this->storedFiles(), 'Nothing is stored.');
        $this->assertNull($this->rawPicturePath($user), 'The user has no picture path.');
    }

    /**
     * NFR-5: the upload.rejected records, each with IDs and codes only.
     *
     * @return list<LogRecord>
     */
    protected function rejections(LogCapture $logs): array
    {
        return $logs->recordsWithMessage('security', SecurityLog::UPLOAD_REJECTED);
    }

    /** Exactly one upload.rejected record, from $user's upload, with this reason. */
    protected function assertOneRejection(LogCapture $logs, User $user, string $reason): void
    {
        $records = $this->rejections($logs);

        $this->assertCount(1, $records, 'One upload.rejected record.');
        $this->assertSame([
            'event' => SecurityLog::UPLOAD_REJECTED,
            'user_id' => $user->id,
            'ip' => self::CLIENT_IP,
            'route' => 'profile-pictures.store',
            'method' => 'POST',
            'reason' => $reason,
        ], $records[0]->context);
    }

    protected function document(TestResponse $response): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    }
}
