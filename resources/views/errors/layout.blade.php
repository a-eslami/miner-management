<!DOCTYPE html>
{{--
    Shared markup for every error page (10.2; design "Error handling"). Fixed text only: never the
    exception message, a stack trace, SQL, a file path or a configuration value, with debug on or
    off. No inline scripts or styles and nothing from another origin, so the strict CSP applies
    (NFR-10).

    Standalone on purpose: it does not extend the signed-in layout and reads no session, user or
    configuration, so it renders even when those are what failed. The stylesheet is the same-origin
    Vite build; when the build manifest is missing the page still renders, unstyled.

    Keyboard order: Skip to main content, product name (home), then Go to the home page. There
    is no navigation on error pages (confirmed exemption).
--}}
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>@yield('title') - Miner Manager</title>
        @if (is_file(public_path('build/manifest.json')) || is_file(public_path('hot')))
            @vite(['resources/css/app.css'])
        @endif
    </head>
    <body class="min-h-dvh bg-canvas font-sans text-ink antialiased">
        <a href="#main" class="skip-link">Skip to main content</a>

        <header class="border-b border-line bg-surface">
            <div class="mx-auto max-w-page px-4 py-2 sm:px-6">
                <p><a href="/" class="brand-link"><span class="brand-mark" aria-hidden="true"></span>Miner Manager</a></p>
            </div>
        </header>

        <main id="main" class="mx-auto max-w-form px-4 py-8 sm:py-14">
            <div class="card p-6 sm:p-8">
                <h1 class="text-2xl font-bold">@yield('title')</h1>
                <p class="mt-2 text-ink-muted">@yield('message')</p>
                <p class="mt-6"><a href="/" class="btn btn-primary">Go to the home page</a></p>
            </div>
        </main>
    </body>
</html>
