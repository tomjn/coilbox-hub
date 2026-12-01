{{--
    Asking to own a widget listing (#713), for a signed in visitor who does not
    own it. A listing has no owner until a request is approved, whoever
    added it. Rare, so it folds down to one quiet line, open only just after
    this person added the widget.
--}}
@use('App\Domain\Widgets\WidgetOwnership')
@use('App\Support\Ui')
@props(['path', 'asked', 'open' => false])
@php $answer = session('widgetOwnership'); @endphp
@if (is_string($answer) && isset(WidgetOwnership::MESSAGES[$answer]))
    @php $ok = in_array($answer, ['sent', 'already', 'owner'], true); @endphp
    <p role="{{ $ok ? 'status' : 'alert' }}" class="text-sm {{ $ok ? 'text-neutral-300' : 'text-red-400' }}">{{ WidgetOwnership::MESSAGES[$answer] }}</p>
@elseif ($asked)
    <p class="text-sm text-neutral-400">{{ WidgetOwnership::MESSAGES['already'] }}</p>
@endif
@if (! $asked)
    <details{{ $open ? ' open' : '' }}>
        <summary class="w-fit cursor-pointer list-none text-sm {{ Ui::LINK }}">Ask to own this widget</summary>
        <form method="post" action="{{ $path }}/ownership" class="mt-4 flex flex-col gap-3">
            @csrf
            <p class="text-sm text-neutral-400">The owner can change the title, description, author credit and games, and add an image. A moderator reads each request.</p>
            <label for="widget-ownership-note" class="text-sm text-neutral-400">Say who you are and how you&rsquo;re involved, optional</label>
            <textarea id="widget-ownership-note" name="note" rows="4" maxlength="{{ WidgetOwnership::MAX_NOTE }}" class="{{ Ui::FIELD }}"></textarea>
            <button type="submit" class="self-start {{ Ui::button() }}">Send the request</button>
        </form>
    </details>
@endif
