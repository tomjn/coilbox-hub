@extends('layouts.app', ['title' => $heading, 'robots' => 'noindex', 'plain' => $plain ?? false])

{{-- Every error page. Each status's view extends this with a heading, what
     happened in plain words, and where to go next. --}}
@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="hub" :strength="0.08" />
    <div class="{{ App\Support\Ui::PAGE_READING }} relative z-10 flex flex-col items-start gap-4 py-16 sm:py-24">
        <p class="{{ App\Support\Ui::SECTION_LABEL }}">Error {{ $status }}</p>
        <h1 class="{{ App\Support\Ui::H1 }}">{{ $heading }}</h1>
        @php
            // A page that calls abort() with words for the visitor, such as the account page's 500s, shows them.
            // Laravel wraps any other error in an HttpException with the error as its previous one. That message is never shown.
            $said = ($detail ?? false) && ($exception ?? null) instanceof Symfony\Component\HttpKernel\Exception\HttpExceptionInterface && $exception->getPrevious() === null ? $exception->getMessage() : '';
        @endphp
        <p class="max-w-prose text-neutral-400">{{ $said !== '' ? $said : $message }}</p>
        <div class="flex flex-wrap gap-3 pt-2">
            @if ($retry ?? false)
                {{-- A form that failed is sent again from the page it was on. --}}
                <a href="{{ request()->isMethod('GET') ? request()->fullUrl() : url()->previous('/') }}" class="{{ App\Support\Ui::button('primary', 'lg') }}">{{ is_string($retry) ? $retry : 'Try again' }}</a>
                <a href="/" class="{{ App\Support\Ui::button('ghost', 'lg') }}">Go to the home page</a>
            @else
                <a href="/" class="{{ App\Support\Ui::button('primary', 'lg') }}">Go to the home page</a>
                <a href="/gallery" class="{{ App\Support\Ui::button('ghost', 'lg') }}">Browse the gallery</a>
            @endif
        </div>
    </div>
</main>
@endsection
