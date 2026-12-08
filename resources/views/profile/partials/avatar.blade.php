{{--
    The user's profile picture, or their initials when they have none (7.1; design "Views and
    components"). The picture is only ever read through profile-pictures.show, which serves the
    owner's own picture with fixed headers; there is no other URL for it.

    Parameters:
      $user  the signed-in user
      $size  'small' (navigation) or 'large' (profile page)
      $alt   the image's alt text
    Sizes come from the width and height attributes and CSS classes: the CSP allows no style=""
    attributes. The initials are decorative (aria-hidden); the page says in words that there is no
    picture, and the navigation shows the user's name next to them. Initials are primary on
    primary-subtle (6.6:1).
--}}
@php
    $large = ($size ?? 'small') === 'large';
    $pixels = $large ? 128 : 32;
    $words = preg_split('/\s+/u', (string) $user->name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $initials = mb_strtoupper(implode('', array_map(
        static fn (string $word): string => mb_substr($word, 0, 1),
        array_slice($words, 0, 2),
    )));
@endphp

@if ($user->profile_picture_path !== null)
    <img src="{{ route('profile-pictures.show', $user) }}" alt="{{ $alt }}" width="{{ $pixels }}" height="{{ $pixels }}"
         class="{{ $large ? 'h-32 w-32' : 'h-8 w-8' }} flex-none rounded-full border border-line bg-canvas object-cover" data-avatar="picture">
@else
    <span aria-hidden="true" data-avatar="initials"
          class="{{ $large ? 'h-32 w-32 text-4xl' : 'h-8 w-8 text-sm' }} inline-flex flex-none items-center justify-center rounded-full bg-primary-subtle font-bold text-primary">{{ $initials }}</span>
@endif
