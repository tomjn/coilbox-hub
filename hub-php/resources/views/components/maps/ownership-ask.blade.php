{{--
    Asking to own this map or one of its authors, for a signed in visitor who
    cannot edit it yet. Owning a map or an author lets you say where the map
    can be downloaded. Rare, so it folds down to one quiet line.
--}}
@use('App\Domain\Maps\MapEdits')
@use('App\Support\Ui')
@props(['slug', 'targets'])
@php $asked = session('mapOwnership'); @endphp
@if (is_string($asked) && isset(MapEdits::OWNERSHIP_MESSAGES[$asked]))
    @php $ok = in_array($asked, ['sent', 'already'], true); @endphp
    <p role="{{ $ok ? 'status' : 'alert' }}" class="text-sm {{ $ok ? 'text-neutral-300' : 'text-red-400' }}">{{ MapEdits::OWNERSHIP_MESSAGES[$asked] }}</p>
@endif
@if ($targets !== [] && ! (is_string($asked) && in_array($asked, ['sent', 'already'], true)))
    <details>
        <summary class="w-fit cursor-pointer list-none text-sm {{ Ui::LINK }}">Did you make this map?</summary>
        <form method="post" action="/map/{{ $slug }}/ownership" class="{{ Ui::CARD }} mt-3 flex flex-col gap-4">
            @csrf
            <fieldset class="flex flex-col gap-1.5">
                <legend class="mb-1 text-sm font-medium text-neutral-200">What do you want to own?</legend>
                @foreach ($targets as $i => $target)
                    <label class="flex items-center gap-2 py-0.5 text-sm text-neutral-200">
                        <input type="radio" name="target" value="{{ $target['value'] }}" @checked($i === 0)>
                        {{ $target['label'] }}
                    </label>
                @endforeach
            </fieldset>
            <p class="text-sm text-neutral-400">An owner can say where the map can be downloaded. Owning an author covers every map credited to them.</p>
            <div class="flex flex-col gap-1.5">
                <label for="map-ownership-note" class="text-sm font-medium text-neutral-200">Who are you, and how are you involved?</label>
                <textarea id="map-ownership-note" name="note" rows="4" maxlength="2000" class="{{ Ui::FIELD }} resize-y"></textarea>
            </div>
            {{-- Not the white button: the download at the top is this page's main action. --}}
            <button type="submit" class="{{ Ui::button('ghost', 'base', 'self-start') }}">Request ownership</button>
        </form>
    </details>
@endif
