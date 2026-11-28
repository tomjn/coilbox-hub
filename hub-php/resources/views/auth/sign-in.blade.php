@extends('layouts.app', ['title' => 'Sign in', 'robots' => 'noindex'])

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="games" :strength="0.09" />
    <div class="relative z-10 mx-auto flex w-full max-w-md flex-col gap-6 px-6 py-12">
        <div class="flex flex-col gap-2">
            <h1 class="text-3xl font-semibold tracking-tight">Sign in</h1>
            <p class="text-neutral-400">Signing in is only needed to publish, so your name is on it and you can change or withdraw it later.</p>
        </div>
        <x-ui.sign-in-buttons :next="$next" />
        @if (\App\Auth\LocalSignIn::allowed(request()->ip()))
            <form action="/auth/local" method="post" class="flex flex-col gap-2 rounded-md border border-dashed border-neutral-600 p-4">
                @csrf
                <input type="hidden" name="next" value="{{ $next }}">
                <label for="local-name" class="text-sm font-medium">Local sign in</label>
                <p class="text-sm text-neutral-400">Only on this machine. The same name signs in to the same account.</p>
                <div class="flex gap-2">
                    <input id="local-name" name="name" required maxlength="40" pattern="[A-Za-z0-9 _\-]+" value="dev" class="flex-1 rounded-md border border-neutral-600 bg-neutral-900 px-3 py-2 text-sm">
                    <button type="submit" class="rounded-md bg-neutral-200 px-4 py-2 text-sm font-medium text-neutral-900 hover:bg-white">Sign in</button>
                </div>
            </form>
        @endif
    </div>
</main>
@endsection
