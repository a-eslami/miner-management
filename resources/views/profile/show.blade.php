@extends('layouts.app')

{{--
    The profile page (7.1; design "API contracts" > profile.show). ProfileController passes $user.

    The upload form posts multipart/form-data to profile-pictures.store with the CSRF token. The
    accept attribute only helps the browser's file picker: the server decides by the file's content
    (7.2). The field follows design TD11 through x-form-field: id and name "picture", a visible
    label, and on error #picture-error with aria-invalid and aria-describedby; the error summary
    links to it.

    Keyboard order after the header: the error summary links if any, Choose file (picture),
    Upload picture, Two-factor authentication settings.
--}}

@section('title', 'Your profile')

@section('content')
    <div class="mx-auto max-w-3xl">
        <h1 class="mb-6 text-2xl font-bold sm:text-3xl">Your profile</h1>

        <x-status />

        <x-error-summary />

        <section aria-labelledby="picture-title" class="card mb-6 p-6 sm:p-8" data-profile-picture-section>
            <h2 id="picture-title" class="mb-5 text-xl font-bold">Profile picture</h2>

            <div class="flex flex-col gap-6 sm:flex-row sm:items-start">
                <div class="flex-none">
                    @include('profile.partials.avatar', ['user' => $user, 'size' => 'large', 'alt' => 'Your current profile picture'])
                </div>

                <div class="min-w-0 flex-1">
                    @if ($user->profile_picture_path === null)
                        <p class="mb-4 font-semibold" data-no-profile-picture>You have no profile picture yet.</p>
                    @endif

                    <form method="POST" novalidate action="{{ route('profile-pictures.store') }}" enctype="multipart/form-data" data-profile-picture-form>
                        @csrf

                        <x-form-field
                            name="picture"
                            type="file"
                            label="Choose a JPEG, PNG or WebP image of at most 2 MB and 4000 × 4000 pixels"
                            accept="image/jpeg,image/png,image/webp"
                            required
                        />

                        <p class="lede mb-5 text-sm">The picture is stored as a new copy, at most 512 × 512 pixels, without any information from the original file such as its location.</p>

                        <button type="submit" class="btn btn-primary">Upload picture</button>
                    </form>
                </div>
            </div>
        </section>

        <section aria-labelledby="security-title" class="card p-6 sm:p-8">
            <h2 id="security-title" class="mb-2 text-xl font-bold">Security</h2>

            <p class="lede mb-5">Protect your account with a code from an authenticator app when you sign in.</p>

            <p><a href="{{ route('settings.two-factor') }}" class="btn btn-secondary">Two-factor authentication settings</a></p>
        </section>
    </div>
@endsection
