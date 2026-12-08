<?php

namespace App\Http\Controllers;

use App\Actions\StoreProfilePicture;
use App\Http\Requests\UpdateProfilePictureRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;

/**
 * Upload and read back a profile picture (7.1, 7.3-7.10, 10.6, 10.7; design "API contracts",
 * "Upload: why a disguised script can never run", layers 1-5).
 *
 * store: POST /profile-pictures. The route middleware has signed the user in (auth) and counted
 *        the upload (throttle:profile-picture, 10.6) before UpdateProfilePictureRequest validates
 *        it; StoreProfilePicture checks, re-encodes and stores it.
 * show:  GET /profile-pictures/{user}. can:viewProfilePicture,user has already refused anyone but
 *        the owner with a 404 (7.9). The stored bytes go out with fixed headers that make a browser
 *        treat them as a WebP image and nothing else (layer 5): never a sniffed type, never a page
 *        that could run a script.
 */
final class ProfilePictureController extends Controller
{
    public const UPDATED = 'Profile picture updated.';

    /**
     * 7.8, 10.7. Set here, on the response; the SecurityHeaders middleware never replaces a header
     * that is already set, so the stricter CSP below is the one sent.
     */
    public const HEADERS = [
        'Content-Type' => 'image/webp',                         // fixed: every stored file is a WebP
        'X-Content-Type-Options' => 'nosniff',                  // the browser must not guess another type
        'Content-Security-Policy' => "default-src 'none'; sandbox",   // opened directly: no scripts, no origin
        'Content-Disposition' => 'inline; filename="profile-picture.webp"',   // server-chosen name
        'Cache-Control' => 'private, no-store',                 // never kept by the browser or a cache
        'Cross-Origin-Resource-Policy' => 'same-origin',        // other sites cannot embed it
    ];

    public function store(UpdateProfilePictureRequest $request, StoreProfilePicture $storeProfilePicture): RedirectResponse
    {
        $storeProfilePicture->handle($request->user(), $request->picture());

        return redirect()->route('profile.show')->with('status', self::UPDATED);
    }

    public function show(User $user): Response
    {
        $name = $user->profile_picture_path;

        // No picture, a value this app could not have written, or a missing file: the same 404 as
        // another user's picture.
        if (! StoreProfilePicture::isStoredName($name)) {
            abort(404);
        }

        try {
            $bytes = Storage::disk(StoreProfilePicture::DISK)->get($name);
        } catch (FilesystemException) {
            abort(404);
        }

        if (! is_string($bytes)) {
            abort(404);
        }

        return response($bytes, 200, self::HEADERS);
    }
}
