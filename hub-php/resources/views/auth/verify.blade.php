@extends('layouts.app', ['title' => 'Enter your code', 'robots' => 'noindex'])
@use('App\Support\Ui')

@php $verify = session('verify', []); @endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="games" :strength="0.09" />
    <div class="relative z-10 {{ Ui::PAGE_FORM }} flex flex-col gap-8 py-12">
        <x-ui.page-header title="Enter your code">
            Open your authenticator app and type the code it shows for the hub. Moderation and anything else you have been trusted with needs it. You only do this once each time you sign in.
        </x-ui.page-header>
        <form action="/account/verify" method="post" class="flex flex-col gap-5">
            @csrf
            <input type="hidden" name="next" value="{{ $next }}">
            @if (count($factors) === 1)
                <input type="hidden" name="factorId" value="{{ $factors[0]['id'] }}">
            @else
                <fieldset class="flex flex-col gap-2">
                    <legend class="mb-2 text-sm text-neutral-400">Which authenticator?</legend>
                    @foreach ($factors as $index => $factor)
                        <label class="flex items-center gap-2 text-sm">
                            <input type="radio" name="factorId" value="{{ $factor['id'] }}" @checked($index === 0)>
                            <span>Added <x-ui.date-time :value="$factor['createdAt']" /></span>
                        </label>
                    @endforeach
                </fieldset>
            @endif
            @include('auth.code-field', ['error' => $verify['error'] ?? null, 'autofocus' => true])
            <button type="submit" class="{{ Ui::button('primary', 'base', 'self-start') }}">Continue</button>
        </form>
        <p class="text-sm text-neutral-400">Lost your authenticator? Email <a href="mailto:admin@tomjn.com" class="{{ Ui::LINK }}">admin@tomjn.com</a> to have it removed.</p>
    </div>
</main>
@endsection
