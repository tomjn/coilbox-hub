{{--
    Asking to own a lobby server's page (#809), for a signed in visitor who
    does not own it. Rare, so it folds down to one quiet line.
--}}
@use('App\Domain\Replays\LobbyServerOwnership')
@use('App\Support\Ui')
@props(['path', 'asked'])
@php $answer = session('serverOwnership'); @endphp
@if (is_string($answer) && isset(LobbyServerOwnership::MESSAGES[$answer]))
    @php $ok = $answer !== 'notSent'; @endphp
    <p role="{{ $ok ? 'status' : 'alert' }}" class="text-sm {{ $ok ? 'text-neutral-300' : 'text-red-400' }}">{{ LobbyServerOwnership::MESSAGES[$answer] }}</p>
@elseif ($asked)
    <p class="text-sm text-neutral-400">{{ LobbyServerOwnership::MESSAGES['already'] }}</p>
@endif
@if (! $asked)
    <details>
        <summary class="w-fit cursor-pointer list-none py-1 text-sm {{ Ui::LINK }}">Request ownership of this server</summary>
        <form method="post" action="{{ $path }}/ownership" class="mt-4 flex flex-col gap-3">
            @csrf
            <p class="text-sm text-neutral-400">The owner can change the name, description, links, icon and banner, and whether the server is listed. A moderator reads each request.</p>
            <label for="server-ownership-note" class="text-sm text-neutral-400">Say who you are and how you run the server, optional</label>
            <textarea id="server-ownership-note" name="note" rows="4" maxlength="{{ LobbyServerOwnership::MAX_NOTE }}" class="{{ Ui::FIELD }}"></textarea>
            <button type="submit" class="self-start {{ Ui::button() }}" data-busy-label="Sending…">Send the request</button>
        </form>
    </details>
@endif
