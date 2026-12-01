{{--
    Asking to own a game nobody owns, for a signed in visitor. Rare, so it
    folds down to one quiet line. After a request the page says what
    happened, and a visitor with an open request is told so in place of the
    form. The open request is read here, with the visitor's own client, so
    the game page's cached read stays the same for everybody.
--}}
@use('App\Auth\HubSession')
@use('App\Domain\Games\GameEdits')
@use('App\Support\Ui')
@props(['shortname', 'gameId'])
@php
    $answer = session('gameOwnership');
    $known = is_string($answer) && isset(GameEdits::OWNERSHIP_MESSAGES[$answer]);
    $ok = $known && in_array($answer, ['sent', 'already'], true);
    $session = HubSession::client();
    $userId = HubSession::userId();
    $asked = ! $ok && $session !== null && $userId !== null && is_string($gameId) && GameEdits::askedToOwn($session, $userId, $gameId);
@endphp
<div id="ownership" {{ $attributes->class('flex scroll-mt-6 flex-col gap-3') }}>
    @if ($known)
        <p role="{{ $ok ? 'status' : 'alert' }}" class="rounded-md border px-3 py-2 text-sm {{ $ok ? 'border-neutral-700 bg-neutral-900 text-neutral-200' : 'border-red-800 bg-red-950/40 text-red-300' }}">{{ GameEdits::OWNERSHIP_MESSAGES[$answer] }}</p>
    @elseif ($asked)
        <p class="text-sm text-neutral-400">{{ GameEdits::OWNERSHIP_MESSAGES['already'] }}</p>
    @endif
    @unless ($ok || $asked)
        {{-- Open again after a refused request, so the visitor can send it again. --}}
        <details @if ($known) open @endif>
            <summary class="w-fit cursor-pointer list-none text-sm text-neutral-400 underline underline-offset-4 transition-colors hover:text-neutral-200 active:text-neutral-200 [&::-webkit-details-marker]:hidden">Are you this game&rsquo;s author? Ask to own it</summary>
            <form method="post" action="/games/{{ $shortname }}/ownership" class="mt-3 flex max-w-xl flex-col gap-3">
                @csrf
                <p class="text-sm text-neutral-400">The owner can change the game&rsquo;s name, description, links, pictures and downloads. A moderator reads each request.</p>
                <div class="flex flex-col gap-1.5">
                    <label for="ownership-note" class="text-sm font-medium text-neutral-200">Who are you, and how are you involved with this game?</label>
                    <p id="ownership-note-help" class="text-sm text-neutral-400">Links to where you work on it, such as a repo or a forum thread, help the moderator decide.</p>
                    <textarea id="ownership-note" name="note" rows="4" maxlength="{{ GameEdits::OWNERSHIP_NOTE_MAX }}" aria-describedby="ownership-note-help" class="{{ Ui::FIELD }}">{{ old('note') }}</textarea>
                </div>
                <button type="submit" class="{{ Ui::button('ghost', 'base', 'self-start') }}">Send the request</button>
            </form>
        </details>
    @endunless
</div>
