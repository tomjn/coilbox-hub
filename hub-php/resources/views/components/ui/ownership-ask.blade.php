{{--
    Asking to own a widget (#713), skin (#977) or lobby server (#809) page, for
    a signed in visitor who does not own it. Rare, so it folds down to one quiet
    line, open only when `open` says the visitor has just added the listing.
    `kind` picks the request's class and names its session answer and note.
    The slot says what an owner can do.
--}}
@use('App\Support\Ui')
@props(['kind', 'path', 'asked', 'summary', 'label' => 'Say who you are and how you’re involved, optional', 'open' => false])
@php
    $ownership = match ($kind) {
        'widget' => App\Domain\Widgets\WidgetOwnership::class,
        'skin' => App\Domain\Skins\SkinOwnership::class,
        'server' => App\Domain\Replays\LobbyServerOwnership::class,
    };
    $answer = session($kind.'Ownership');
@endphp
@if (is_string($answer) && isset($ownership::MESSAGES[$answer]))
    @php $ok = $answer !== 'notSent'; @endphp
    <p role="{{ $ok ? 'status' : 'alert' }}" class="text-sm {{ $ok ? 'text-neutral-300' : 'text-red-400' }}">{{ $ownership::MESSAGES[$answer] }}</p>
@elseif ($asked)
    <p class="text-sm text-neutral-400">{{ $ownership::MESSAGES['already'] }}</p>
@endif
@if (! $asked)
    <details{{ $open ? ' open' : '' }}>
        <summary class="w-fit cursor-pointer list-none py-1 text-sm {{ Ui::LINK }}">{{ $summary }}</summary>
        <form method="post" action="{{ $path }}/ownership" class="mt-4 flex flex-col gap-3">
            @csrf
            <p class="text-sm text-neutral-400">{{ $slot }} A moderator reads each request.</p>
            <label for="{{ $kind }}-ownership-note" class="text-sm text-neutral-400">{{ $label }}</label>
            <textarea id="{{ $kind }}-ownership-note" name="note" rows="4" maxlength="{{ $ownership::MAX_NOTE }}" class="{{ Ui::FIELD }}"></textarea>
            <button type="submit" class="self-start {{ Ui::button() }}" data-busy-label="Sending…">Send the request</button>
        </form>
    </details>
@endif
