<?php

namespace App\Actions;

use App\Exceptions\ImageRejected;
use App\Models\User;
use App\Support\ImageSanitizer;
use App\Support\SecurityLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use League\Flysystem\FilesystemException;
use Throwable;

/**
 * Store a validated upload as the user's profile picture (7.1, 7.3-7.6, 7.10, 7.12, NFR-5; design
 * sequence "profile picture upload", "Upload: why a disguised script can never run", layers 0-4).
 *
 * UpdateProfilePictureRequest has already checked the name, size, type and dimensions. Then:
 *   1. read the uploaded bytes, at most 2 MB;
 *   2. refuse them if they contain PHP code (layer 0, 7.12), before anything decodes them;
 *   3. decode them and re-encode a new WebP (layers 1-2, ImageSanitizer::toWebp());
 *   4. write ONLY that WebP, under a random name chosen here: 40 letters and digits plus ".webp",
 *      on the private profile_pictures disk (layers 3-4, 7.6, 7.7);
 *   5. point users.profile_picture_path at it, in a transaction; if that fails, delete the new
 *      file again, so nothing is left behind;
 *   6. after the commit, delete the previous picture's file (7.10).
 * A refusal in 1-3 is logged (upload.rejected with the reason code) and becomes a `picture` field
 * error: nothing is stored and the current picture stays.
 *
 * The uploaded file is only ever read. store(), storeAs(), hashName(), guessExtension() and
 * getClientOriginal*() are never called on it: neither the client name nor a guessed extension
 * can reach the file system (threat TH03).
 */
final class StoreProfilePicture
{
    public const DISK = 'profile_pictures';

    /** The only form a stored name can take: what this Action generates. */
    public const STORED_NAME_PATTERN = '/\A[A-Za-z0-9]{40}\.webp\z/';

    public function __construct(private readonly ImageSanitizer $sanitizer) {}

    /**
     * @throws ValidationException when the image is refused (field `picture`)
     */
    public function handle(User $user, UploadedFile $upload): void
    {
        try {
            $bytes = $this->readAtMostMaxBytes($upload);
            $this->sanitizer->assertNoPhpCode($bytes);
            $webp = $this->sanitizer->toWebp((string) $upload->getRealPath());
        } catch (ImageRejected $rejected) {
            SecurityLog::record(SecurityLog::UPLOAD_REJECTED, $rejected->reason, userId: $user->id);

            // Back to the profile page, like UpdateProfilePictureRequest (never to the avatar URL).
            throw ValidationException::withMessages(['picture' => $rejected->getMessage()])
                ->redirectTo(route('profile.show'));
        }

        $disk = Storage::disk(self::DISK);
        $name = Str::random(40).'.webp';
        $disk->put($name, $webp);

        try {
            $previous = DB::transaction(function () use ($user, $name): ?string {
                // Read inside the transaction (BEGIN IMMEDIATE holds the write lock), so two
                // uploads at once cannot both see the same "previous" picture and orphan a file.
                $previous = User::query()->whereKey($user->getKey())->value('profile_picture_path');

                $user->forceFill(['profile_picture_path' => $name])->save();

                return is_string($previous) ? $previous : null;
            });
        } catch (Throwable $e) {
            $this->deleteFile($name);

            throw $e;
        }

        if ($previous !== null && $previous !== $name && self::isStoredName($previous)) {
            $this->deleteFile($previous);
        }
    }

    /** True for a name this Action could have generated; anything else is never used as a path. */
    public static function isStoredName(mixed $name): bool
    {
        return is_string($name) && preg_match(self::STORED_NAME_PATTERN, $name) === 1;
    }

    /**
     * The uploaded bytes, reading one byte past the limit to detect a larger file without loading
     * it (the Form Request's max:2048 has already refused those; this is the Action's own bound).
     *
     * @throws ImageRejected max or undecodable
     */
    private function readAtMostMaxBytes(UploadedFile $upload): string
    {
        $path = $upload->getRealPath();
        $bytes = is_string($path) ? file_get_contents($path, false, null, 0, ImageSanitizer::MAX_BYTES + 1) : false;

        if ($bytes === false) {
            throw ImageRejected::undecodable();
        }

        if (strlen($bytes) > ImageSanitizer::MAX_BYTES) {
            throw ImageRejected::tooLarge();
        }

        return $bytes;
    }

    /**
     * Delete a picture file: the previous one after the new one is saved (7.10), or the new one when
     * saving it failed. A failure to delete is reported, never shown: it must neither turn a saved
     * upload into an error page nor hide the error that made the save fail.
     */
    private function deleteFile(string $name): void
    {
        try {
            Storage::disk(self::DISK)->delete($name);
        } catch (FilesystemException $e) {
            report($e);
        }
    }
}
