<!DOCTYPE html>
{{--
    Layout for visitors who are not signed in: sign-in, registration and the 2FA challenge.
    Same-origin CSS only, no inline scripts or styles, nothing from another origin (NFR-10).

    The page content sits in one centred card. Keyboard order: skip link, product name (home),
    then the page's own controls in source order.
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
            <div class="mx-auto max-w-page px-4 py-2 sm:px-6">
                <p><a href="{{ route('home') }}" class="brand-link"><span class="brand-mark" aria-hidden="true"></span>Miner Manager</a></p>
            </div>
        </header>

        <main id="main" class="mx-auto max-w-form px-4 py-8 sm:py-14">
            <div class="card p-6 sm:p-8">
                @yield('content')
            </div>
        </main>
    </body>
</html>
