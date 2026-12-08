{{--
    One labelled input with its error message (design TD11, NFR-6).
      - The input's id and name are the field name; the visible <label for> points at it.
      - When the field has an error, the message is in #<field>-error and the input gets
        aria-invalid="true" and aria-describedby="<field>-error".
      - Other attributes (autocomplete, required, inputmode, ...) pass through to the input.
      - Password inputs are never refilled: pass :value only for other types.
      - Only a string value is refilled. old() returns input as it was sent, so a request with
        `field[]=x` flashes an array; echoing it would throw in e() and the page would answer 500.
        Any non-string value renders as value="".
      - Look: border, radius, 44px height and the red invalid border come from the base input styles
        in resources/css/app.css; an invalid field also gets a red bar at its start edge.
--}}
@props([
    'name',
    'label',
    'type' => 'text',
    'value' => null,
])

@php
    $messages = $errors->get($name);
    $errorId = $name.'-error';
@endphp

<div @class([
    'mb-5',
    'border-s-4 border-danger ps-4' => $messages !== [],
])>
    <label for="{{ $name }}" class="mb-1.5 block font-semibold text-ink">{{ $label }}</label>

    @if ($messages !== [])
        <p id="{{ $errorId }}" class="mb-1.5 font-semibold text-danger [overflow-wrap:anywhere]">
            @foreach ($messages as $message)
                <span class="block"><span class="sr-only">Error:</span> {{ $message }}</span>
            @endforeach
        </p>
    @endif

    <input
        id="{{ $name }}"
        name="{{ $name }}"
        type="{{ $type }}"
        @if ($type !== 'password' && $value !== null) value="{{ is_string($value) ? $value : '' }}" @endif
        @if ($messages !== []) aria-invalid="true" aria-describedby="{{ $errorId }}" @endif
        {{ $attributes->merge(['class' => $type === 'file' ? 'block w-full max-w-md' : 'block w-full max-w-md px-3 py-2']) }}
    >
</div>
