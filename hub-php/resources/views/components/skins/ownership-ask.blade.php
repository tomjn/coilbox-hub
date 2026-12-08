{{--
    Asking to own a skin listing (#977), for a signed in visitor who does not
    own it. Folded to one quiet line, open only just after this person added
    the skin, as on a widget's page.
--}}
@use('App\Domain\Skins\SkinOwnership')
@use('App\Support\Ui')
@props(['path', 'asked', 'open' => false])
@php $answer = session('skinOwnership'); @endphp
@if (is_string($answer) && isset(SkinOwnership::MESSAGES[$answer]))
    @php $ok = $answer !== 'notSent'; @endphp
    <p role="{{ $ok ? 'status' : 'alert' }}" class="text-sm {{ $ok ? 'text-neutral-300' : 'text-red-400' }}">{{ SkinOwnership::MESSAGES[$answer] }}</p>
@elseif ($asked)
    <p class="text-sm text-neutral-400">{{ SkinOwnership::MESSAGES['already'] }}</p>
@endif
@if (! $asked)
    <details{{ $open ? ' open' : '' }}>
        <summary class="w-fit cursor-pointer list-none text-sm {{ Ui::LINK }}">Ask to own this skin</summary>
        <form method="post" action="{{ $path }}/ownership" class="mt-4 flex flex-col gap-3">
            @csrf
            <p class="text-sm text-neutral-400">The owner can add a picture and have the listing fetched again. A moderator reads each request.</p>
            <label for="skin-ownership-note" class="text-sm text-neutral-400">Say who you are and how you&rsquo;re involved, optional</label>
            <textarea id="skin-ownership-note" name="note" rows="4" maxlength="{{ SkinOwnership::MAX_NOTE }}" class="{{ Ui::FIELD }}"></textarea>
            <button type="submit" class="self-start {{ Ui::button() }}">Send the request</button>
        </form>
    </details>
@endif
