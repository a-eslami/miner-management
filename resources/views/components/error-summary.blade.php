{{--
    Lists every validation error at the top of the form, each linked to its field (design "Views and
    components", NFR-6). It takes focus when the page loads (autofocus; no script, because the CSP
    allows none inline), and the layouts prefix the page title with "Error:". Its focus ring comes
    from the base styles (#error-summary:focus in resources/css/app.css).
--}}
@if ($errors->any())
    <div id="error-summary" role="alert" aria-labelledby="error-summary-title" tabindex="-1" autofocus
         class="mb-6 rounded-control border-2 border-danger bg-danger-subtle p-4">
        <h2 id="error-summary-title" class="text-base font-bold text-ink">There is a problem</h2>
        <ul class="mt-2 space-y-1">
            @foreach ($errors->getMessages() as $field => $messages)
                @foreach ($messages as $message)
                    <li><a href="#{{ $field }}" class="inline-block py-0.5 font-semibold text-danger [overflow-wrap:anywhere] hover:text-danger">{{ $message }}</a></li>
                @endforeach
            @endforeach
        </ul>
    </div>
@endif
