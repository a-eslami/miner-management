<?php

namespace App\Http\Requests;

use App\Exceptions\ImageRejected;
use App\Rules\NotPhpFileName;
use App\Rules\ReadableImageHeader;
use App\Support\SecurityLog;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * Uploading a profile picture: the first gate (7.2-7.4, 7.11, NFR-5; design "API contracts" >
 * profile-pictures.store, "Upload: why a disguised script can never run", layers 0 and 1).
 *
 * The rules run in order and stop at the first failure (bail), so the user sees the one message
 * that explains the refusal. mimes and dimensions decide from the file's CONTENT (finfo and the
 * image header), never from the client name or content type (7.2). Between them,
 * ReadableImageHeader refuses a file that only starts like an image, with the image-type message. StoreProfilePicture then checks
 * the raw bytes for PHP code and re-encodes the image (ImageSanitizer).
 *
 * Only `picture` is read; anything else in the request is ignored.
 */
final class UpdateProfilePictureRequest extends FormRequest
{
    public const FIELD = 'picture';

    /**
     * A refused upload always goes back to the profile page. Not "back()": without a Referer that
     * is the session's previous URL, the last page GET, which need not be the profile page (the
     * avatar image itself is never recorded; App\Http\Middleware\StartSession).
     *
     * @var string
     */
    protected $redirectRoute = 'profile.show';

    /**
     * Failed rule (a key of Validator::failed()) => the reason code written to the security log.
     * Rule names are StudlyCase, a rule object is its class name, and a file PHP did not accept
     * (for example over upload_max_filesize, ADR-25) is recorded as lowercase "uploaded".
     * Anything else is left out of the log entry rather than logged as sent.
     */
    private const REASONS = [
        'uploaded' => 'uploaded',
        'Required' => 'required',
        'File' => 'file',
        NotPhpFileName::class => 'php_extension',
        'Max' => 'max',
        'Mimes' => 'mimes',
        ReadableImageHeader::class => 'undecodable',
        'Dimensions' => 'dimensions',
    ];

    /** The route is behind `auth`; a user only ever uploads their own picture. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<ValidationRule|string>>
     */
    public function rules(): array
    {
        return [
            self::FIELD => [
                'bail',
                'required',
                'file',
                new NotPhpFileName,                             // 7.11: shell.php, x.PHTML, ...
                'max:2048',                                     // 7.4: in KB; ImageSanitizer::MAX_BYTES
                'mimes:jpg,jpeg,png,webp',                      // 7.2: from the content (finfo)
                new ReadableImageHeader,                        // 7.2: a header getimagesize() reads
                'dimensions:max_width=4000,max_height=4000',    // 7.4: from the image header
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            self::FIELD.'.max' => ImageRejected::TOO_LARGE,
            self::FIELD.'.mimes' => ImageRejected::NOT_AN_ALLOWED_IMAGE,
            self::FIELD.'.dimensions' => ImageRejected::TOO_MANY_PIXELS,
        ];
    }

    /** The validated upload. */
    public function picture(): UploadedFile
    {
        return $this->file(self::FIELD);
    }

    /**
     * NFR-5: log the refusal with the failed rule as its reason code, then answer as usual (302
     * back with the `picture` error, or 422 JSON). Never the file name or contents (NFR-4).
     */
    protected function failedValidation(Validator $validator): void
    {
        $failedRules = array_keys($validator->failed()[self::FIELD] ?? []);
        $reasons = array_values(array_intersect_key(self::REASONS, array_flip($failedRules)));

        SecurityLog::record(SecurityLog::UPLOAD_REJECTED, $reasons === [] ? null : $reasons);

        parent::failedValidation($validator);
    }
}
