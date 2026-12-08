@extends('errors.layout')

@php
    // Only the numeric Retry-After header that the rate limiter set is read; nothing else from
    // the exception is shown.
    $retryAfter = isset($exception) && $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
        ? ($exception->getHeaders()['Retry-After'] ?? null)
        : null;
    $seconds = is_numeric($retryAfter) && (int) $retryAfter > 0 ? (int) $retryAfter : null;
    $unit = $seconds === 1 ? 'second' : 'seconds';

    // The pool change limit (4.8) has its own wording (design "Error handling"); every other 429,
    // such as sign-in and the 2FA challenge, keeps the generic one. The route name is code-defined.
    $poolChange = request()->routeIs('miners.pool-url.update');
@endphp

@section('title', $poolChange ? 'Too many pool changes' : 'Too many attempts')

@section('message')
    @if ($poolChange)
        @if ($seconds !== null)
            Too many pool changes. Wait {{ $seconds }} {{ $unit }} and try again.
        @else
            Too many pool changes. Wait a minute and try again.
        @endif
    @elseif ($seconds !== null)
        Too many attempts. Try again in {{ $seconds }} {{ $unit }}.
    @else
        Too many attempts. Try again later.
    @endif
@endsection
