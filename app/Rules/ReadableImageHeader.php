<?php

namespace App\Rules;

use App\Exceptions\ImageRejected;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * 7.2, 7.4 (gate 2 L3): the image header must be readable before its size is checked.
 *
 * `mimes` decides from the file's first bytes (finfo), so a file that starts like a JPEG or PNG
 * but whose header getimagesize() cannot read passes it. Laravel's `dimensions` rule then fails
 * with the pixel-size message, which is wrong for such a file. This rule runs between the two
 * (with `bail`) and refuses it as what it is: not a usable JPEG, PNG or WebP image. The security
 * log reason is `undecodable` (UpdateProfilePictureRequest::REASONS).
 *
 * It reads the header exactly as the `dimensions` rule does (@getimagesize on the uploaded file),
 * so whatever it accepts, `dimensions` can measure.
 */
final class ReadableImageHeader implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Not a usable file: the `file` rule reports that.
        if (! $value instanceof UploadedFile || ! $value->isValid()) {
            return;
        }

        $path = $value->getRealPath();
        $size = $path === false ? false : @getimagesize($path);

        if ($size === false || ($size[0] ?? 0) < 1 || ($size[1] ?? 0) < 1) {
            $fail(ImageRejected::NOT_AN_ALLOWED_IMAGE);
        }
    }
}
