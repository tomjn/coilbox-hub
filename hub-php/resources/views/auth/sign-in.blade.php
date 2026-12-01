@extends('layouts.app', ['title' => 'Sign in', 'robots' => 'noindex'])
@use('App\Support\Ui')

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="games" :strength="0.09" />
    <div class="relative z-10 {{ Ui::PAGE_FORM }} flex flex-col gap-8 py-12">
        <x-ui.page-header title="Sign in">
            You can browse and download without an account. Sign in to publish, to report something, or to look after a game or map you own. Your name goes on what you publish, so you can change or withdraw it later.
        </x-ui.page-header>
        <div class="flex flex-col gap-4">
            <x-ui.sign-in-buttons :next="$next" />
            <p class="text-sm text-neutral-400">The hub never sees your password. It keeps your email address and your name from the service you choose. <a href="/privacy" class="{{ Ui::LINK }}">What the hub keeps about you</a>.</p>
        </div>
        @if (\App\Auth\LocalSignIn::allowed(request()->ip()))
            <form action="/auth/local" method="post" class="flex flex-col gap-2 rounded-md border border-dashed border-neutral-600 p-4">
                @csrf
                <input type="hidden" name="next" value="{{ $next }}">
                <label for="local-name" class="text-sm font-medium">Local sign in</label>
                <p class="text-sm text-neutral-400">Only on this machine. The same name signs in to the same account.</p>
                <div class="flex gap-2">
                    <input id="local-name" name="name" required maxlength="40" pattern="[A-Za-z0-9 _\-]+" value="dev" class="{{ Ui::FIELD }} flex-1">
                    <button type="submit" class="{{ Ui::button('primary') }}">Sign in</button>
                </div>
            </form>
        @endif
    </div>
</main>
@endsection
