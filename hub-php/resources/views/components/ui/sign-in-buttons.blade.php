@props(['next' => '/publish'])
{{-- components/SignInButtons.tsx. One form post per provider, so it works
     with scripting off. `next` is where to come back to. --}}
@php
    $button = 'flex w-full items-center gap-2.5 rounded-md px-5 py-2.5 text-sm font-medium transition-colors';
    // Google's branding rules ask for its mark on white with dark text.
    $colours = [
        'discord' => 'text-white bg-[#5865F2] hover:bg-[#4752c4] active:bg-[#3b45a3]',
        'github' => 'text-white border border-neutral-600 bg-[#24292f] hover:bg-[#32383f] active:bg-[#1b1f24]',
        'google' => 'text-[#1f1f1f] border border-[#747775] bg-white hover:bg-[#f2f2f2] active:bg-[#e8e8e8]',
        'twitch' => 'text-white bg-[#9146FF] hover:bg-[#772ce8] active:bg-[#5c16c5]',
    ];
@endphp
{{-- One column of equal width buttons, so the four read as one choice. --}}
<div class="flex w-full max-w-xs flex-col gap-3">
    @foreach (\App\Auth\HubSignIn::offered() as $id => $label)
        <form action="/auth/signin" method="post">
            @csrf
            <input type="hidden" name="next" value="{{ $next }}">
            <input type="hidden" name="provider" value="{{ $id }}">
            <button type="submit" class="{{ $button }} {{ $colours[$id] }}">
                <x-provider-logo :provider="$id" />
                Sign in with {{ $label }}
            </button>
        </form>
    @endforeach
</div>
