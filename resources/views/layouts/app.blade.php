<!DOCTYPE html>
{{--
    Layout for signed-in users: navigation, the user's avatar (profile picture or initials, 7.1)
    and name, and the sign-out form (a POST with a CSRF token, 1.9). Same-origin CSS only, no
    inline scripts or styles, nothing from another origin (NFR-10).

    Keyboard order follows the visual order at every width: skip link, product name (home),
    Miners, Profile, Two-factor authentication, Sign out, then the page. At narrow widths the header
    wraps into three rows in that same order; no script is needed.

    Markup hooks: header nav a[aria-current], header [data-avatar], [data-nav-user],
    [data-user-name] (the name only, no surrounding whitespace).
--}}
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ $errors->any() ? 'Error: ' : '' }}@yield('title') - Miner Manager</title>
        @vite(['resources/css/app.css'])
    </head>
    <body class="min-h-dvh bg-canvas font-sans text-ink antialiased">
        <a href="#main" class="skip-link">Skip to main content</a>

        <header class="border-b border-line bg-surface">
            <div class="mx-auto flex max-w-page flex-wrap items-center gap-x-6 gap-y-2 px-4 py-2 sm:px-6">
                <p><a href="{{ route('home') }}" class="brand-link"><span class="brand-mark" aria-hidden="true"></span>Miner Manager</a></p>

                <nav aria-label="Main" class="w-full md:w-auto">
                    <ul class="-mx-3 flex flex-wrap gap-1 md:mx-0">
                        <li>
                            <a href="{{ route('miners.index') }}" class="nav-link" @if (request()->routeIs('miners.*')) aria-current="page" @endif>Miners</a>
                        </li>
                        <li>
                            <a href="{{ route('profile.show') }}" class="nav-link" @if (request()->routeIs('profile.show')) aria-current="page" @endif>Profile</a>
                        </li>
                        <li>
                            <a href="{{ route('settings.two-factor') }}" class="nav-link" @if (request()->routeIs('settings.two-factor')) aria-current="page" @endif>Two-factor authentication</a>
                        </li>
                    </ul>
                </nav>

                <div class="flex w-full min-w-0 items-center justify-between gap-4 border-t border-line pt-2 md:ms-auto md:w-auto md:border-t-0 md:pt-0">
                    <p class="flex min-w-0 items-center gap-2" data-nav-user>
                        @auth
                            @include('profile.partials.avatar', ['user' => auth()->user(), 'size' => 'small', 'alt' => 'Your profile picture'])
                        @endauth
                        <span class="min-w-0 text-sm">
                            <span class="text-ink-muted">Signed in as</span>
                            <span class="block font-semibold text-ink [overflow-wrap:anywhere] md:max-w-56 md:truncate" data-user-name>{{ auth()->user()?->name }}</span>
                        </span>
                    </p>

                    <form method="POST" action="{{ route('logout') }}" class="flex-none">
                        @csrf
                        <button type="submit" class="btn btn-secondary px-4">Sign out</button>
                    </form>
                </div>
            </div>
        </header>

        <main id="main" class="mx-auto max-w-page px-4 py-8 sm:px-6 sm:py-10">
            @yield('content')
        </main>
    </body>
</html>
