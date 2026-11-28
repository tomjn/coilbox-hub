{{--
    Asking to own a widget listing (#713), for a signed in visitor who does not
    own it. Whoever added a listing owns it at first, so this is how the
    widget's author takes it over. Rare, so it folds down to one quiet line.
--}}
@use('App\Domain\Widgets\WidgetOwnership')
@props(['path', 'asked'])
@php $answer = session('widgetOwnership'); @endphp
@if (is_string($answer) && isset(WidgetOwnership::MESSAGES[$answer]))
    @php $ok = in_array($answer, ['sent', 'already', 'owner'], true); @endphp
    <p role="{{ $ok ? 'status' : 'alert' }}" class="text-sm {{ $ok ? 'text-neutral-300' : 'text-red-400' }}">{{ WidgetOwnership::MESSAGES[$answer] }}</p>
@elseif ($asked)
    <p class="text-sm text-neutral-400">{{ WidgetOwnership::MESSAGES['already'] }}</p>
@endif
@if (! $asked)
    <details>
        <summary class="w-fit cursor-pointer list-none text-sm text-neutral-400 underline-offset-4 transition-colors hover:text-neutral-200 hover:underline active:text-neutral-200 active:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-neutral-400">Ask to own this widget</summary>
        <form method="post" action="{{ $path }}/ownership" class="mt-3 flex max-w-xl flex-col gap-3">
            @csrf
            <p class="text-sm text-neutral-400">The owner can change the title, description, author credit and games, and add an image. A moderator reads each request.</p>
            <label for="widget-ownership-note" class="text-sm uppercase tracking-wide text-neutral-400">Say who you are and how you&rsquo;re involved</label>
            <textarea id="widget-ownership-note" name="note" rows="4" maxlength="{{ WidgetOwnership::MAX_NOTE }}" class="w-full resize-none rounded-md border border-neutral-800 bg-card px-3 py-2 text-sm text-neutral-100 focus-visible:border-neutral-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-neutral-400"></textarea>
            <button type="submit" class="self-start rounded-md bg-neutral-100 px-5 py-2.5 text-sm font-medium text-neutral-900 transition-colors hover:bg-white active:bg-neutral-300">Send the request</button>
        </form>
    </details>
@endif
