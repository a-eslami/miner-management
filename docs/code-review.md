# Part 2: code review

The code under review:

```php
public function updatePool(Request $request, $minerId)
{
    $miner = Miner::find($minerId);
    $miner->pool_url = $request->pool_url;
    $miner->worker = $request->worker;
    $miner->save();
    return back();
}

public function avatar(Request $request)
{
    $file = $request->file('avatar');
    $file->move(public_path('uploads'), $file->getClientOriginalName());
    return back();
}
```

## Problems in `updatePool()`

1. **No ownership check (IDOR), critical.** Any signed-in user can change any miner by putting
   its ID in the URL. If the route is not behind `auth`, anyone on the internet can, too. Nothing
   ties `$minerId` to `$request->user()`.
2. **Crash on an unknown ID.** `Miner::find()` returns `null` for a missing ID, and the next line
   throws on `null`, so the user gets a 500 error. A 500 for "missing" next to a 403 for "not yours" also tells an attacker
   which IDs exist.
3. **No validation of `pool_url`.** Any string is saved: empty, `null` when the field is missing,
   `http://…`, `javascript:…`, 10 MB of text, or a URL with a password in it. The rule is
   `stratum+tcp://` or `stratum+ssl://`, a valid host and a port.
4. **`worker` is overwritten without being asked for or validated.** A pool change also changes
   the worker; if the form does not send `worker`, the worker is set to `null`. The column is
   also probably `worker_name`, so this is either a bug or a silent no-op.
5. **No audit log.** A pool change has to record the user, time, old value, new value and IP.
   Here the old value is lost the moment it is overwritten.
6. **No transaction.** The change and its audit entry must succeed or fail together.
7. **No rate limit** on an endpoint that changes where a machine sends its hash power.
8. **Untyped `$minerId`, no route model binding**, so the 404 handling and policy checks Laravel
   gives for free are not used.
9. **`return back()` relies on the `Referer` header** and gives no success message. Redirect to a
   named route with a status message instead.
10. **Route and CSRF not visible.** It must be a `PATCH` (or `PUT`) route inside the `auth` group
    with the CSRF middleware, never `GET`.

## Problems in `avatar()`

1. **Remote code execution, critical.** The file is moved into `public/uploads` under the
   client's own file name. Uploading `shell.php` and opening `/uploads/shell.php` runs it. A
   `.phtml` or `.phar` name, or a server that executes `shell.php.jpg`, has the same effect.
2. **No validation at all.** Any type, any size: HTML or SVG files run scripts on your own
   domain (stored XSS), a 2 GB upload fills the disk, and a missing file makes `$file` `null`,
   which crashes with a 500 error.
3. **The client's file name is trusted.** Two users uploading `avatar.jpg` overwrite each other.
   The name can contain characters that break URLs or the HTML that shows it, and it reveals the
   uploader's original file name.
4. **The extension and the browser's `Content-Type` are trusted.** A PHP script renamed to
   `.jpg` is stored as is.
5. **Public and permanent.** Every picture is readable by anyone who guesses the URL, with no
   access check. Old pictures are never deleted.
6. **Metadata leaks.** The original bytes are kept, including EXIF GPS location.
7. **Not saved to the user.** Nothing records which file belongs to which user.
8. **No rate limit**, and no check that the upload itself succeeded (`isValid()`).

## Fixed version

Routes: both endpoints are behind `auth`, CSRF-protected, rate-limited, and the policy runs before
the controller.

```php
// routes/web.php
Route::middleware('auth')->group(function () {
    Route::patch('/miners/{miner}/pool-url', [MinerController::class, 'updatePool'])
        ->middleware(['throttle:pool-change', 'can:update,miner'])
        ->name('miners.pool-url.update');

    Route::post('/profile/avatar', [ProfileController::class, 'avatar'])
        ->middleware('throttle:avatar')->name('profile.avatar.update');
    Route::get('/profile/avatar', [ProfileController::class, 'showAvatar'])
        ->name('profile.avatar.show');
});

// AppServiceProvider::boot()
RateLimiter::for('pool-change', fn (Request $r) => Limit::perMinute(5)->by($r->user()->id));
RateLimiter::for('avatar', fn (Request $r) => Limit::perMinute(10)->by($r->user()->id));
```

Policy: another user's miner gets the same 404 as a missing one.

```php
// app/Policies/MinerPolicy.php
public function update(User $user, Miner $miner): Response
{
    return $miner->user_id === $user->id
        ? Response::allow()
        : Response::denyAsNotFound();
}
```

Validation:

```php
// app/Http/Requests/UpdatePoolUrlRequest.php
public function rules(): array
{
    return [
        'pool_url' => [
            'required', 'string', 'max:255',
            // stratum+tcp:// or stratum+ssl://, a host, a port 1-65535, no user:password@
            'regex:#\Astratum\+(?:tcp|ssl)://[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?:(?:6553[0-5]|655[0-2]\d|65[0-4]\d{2}|6[0-4]\d{3}|[1-5]\d{4}|[1-9]\d{0,3})\z#',
        ],
    ];
}
```

The pool change, with its audit entry in the same transaction:

```php
// app/Http/Controllers/MinerController.php
public function updatePool(UpdatePoolUrlRequest $request, Miner $miner): RedirectResponse
{
    // Route model binding gives a 404 for a missing ID; `can:update,miner` gives the same
    // 404 for another user's miner, before validation and before anything changes.
    $new = $request->validated('pool_url');

    DB::transaction(function () use ($request, $miner, $new) {
        $miner = Miner::whereKey($miner->id)->lockForUpdate()->firstOrFail();
        $old = $miner->pool_url;

        if ($old === $new) {
            return;                                   // nothing changed, nothing to audit
        }

        $miner->update(['pool_url' => $new]);         // only pool_url; the worker is untouched

        PoolChangeLog::create([                        // append-only audit table
            'miner_id'   => $miner->id,
            'user_id'    => $request->user()->id,
            'old_value'  => $old,
            'new_value'  => $new,
            'ip_address' => $request->ip(),            // real client IP with trusted proxies set
            'changed_at' => now(),
        ]);
    });

    return redirect()->route('miners.show', $miner)->with('status', 'Pool URL updated.');
}
```

The upload: the content is checked, re-encoded, stored privately under a random name, and served
only to its owner.

```php
// app/Http/Controllers/ProfileController.php
public function avatar(Request $request): RedirectResponse
{
    $request->validate([
        'avatar' => [
            'bail', 'required', 'file', 'max:2048',               // KB
            'mimes:jpg,jpeg,png,webp',                            // from the content (finfo), not the name
            'dimensions:max_width=4000,max_height=4000',
            function ($attribute, $file, $fail) {                 // refuse PHP file names
                $name = rtrim(explode("\0", $file->getClientOriginalName())[0], ". ");
                if (preg_match('/\.(?:php[3-8]?|phtml|phar)\z/i', $name)) {
                    $fail('Files with a PHP extension are not accepted.');
                }
            },
        ],
    ]);

    $path  = $request->file('avatar')->getRealPath();
    $bytes = file_get_contents($path);

    // A real image can still carry PHP code (for example in a JPEG comment).
    if (stripos($bytes, '<?php') !== false || stripos($bytes, '__halt_compiler') !== false) {
        throw ValidationException::withMessages(['avatar' => 'The file contains code.']);
    }

    // Decode with the loader for the detected type, then encode a NEW image: only pixels
    // survive, so EXIF/GPS, comments and anything hidden in the file are dropped.
    $source = match (getimagesize($path)[2] ?? null) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
        IMAGETYPE_PNG  => @imagecreatefrompng($path),
        IMAGETYPE_WEBP => @imagecreatefromwebp($path),
        default        => false,
    };
    if (! $source instanceof GdImage) {
        throw ValidationException::withMessages(['avatar' => 'The file is not a valid image.']);
    }
    $image = imagescale($source, min(512, imagesx($source)));
    ob_start();
    imagewebp($image, null, 85);
    $webp = ob_get_clean();

    // Random name, private disk (storage/app/private): no URL, never executed.
    $name = Str::random(40).'.webp';
    Storage::disk('local')->put("avatars/{$name}", $webp);

    $user = $request->user();
    $old  = $user->avatar_path;
    $user->update(['avatar_path' => $name]);
    if ($old) {
        Storage::disk('local')->delete("avatars/{$old}");
    }

    return redirect()->route('profile.show')->with('status', 'Picture updated.');
}

public function showAvatar(Request $request): Response
{
    $name = $request->user()->avatar_path;
    abort_unless($name && Storage::disk('local')->exists("avatars/{$name}"), 404);

    return response(Storage::disk('local')->get("avatars/{$name}"), 200, [
        'Content-Type'            => 'image/webp',
        'X-Content-Type-Options'  => 'nosniff',
        'Content-Security-Policy' => "default-src 'none'; sandbox",
        'Cache-Control'           => 'private, no-store',
    ]);
}
```

On the server side, nginx sends only `public/index.php` to PHP-FPM, and returns 404 for any other
`.php` path. So even a file that got past every check above could not be executed.

The same design, with tests, is what this repository implements. See
[README, section 7](../README.md#7-profile-picture-upload-a-php-file-renamed-to-jpg-never-runs).
