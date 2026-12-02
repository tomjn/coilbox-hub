{{-- components/UnitComparePicker.tsx. A GET form, so it works with no script and
     the URL is the state. With script, typing fills the datalist from the
     suggestions address. Each option's value is the unit def, which is what
     `with` carries. The page does not carry the game's whole unit list. --}}
@props(['game', 'unit', 'current' => null, 'release' => null, 'label' => 'Compare with another unit'])
@use('App\Domain\Games\Js')
@use('App\Support\Ui')
<form action="/games/{{ $game }}/units/{{ Js::encodeURIComponent($unit) }}/compare" method="get" class="flex flex-wrap items-end gap-3">
    <div class="flex min-w-48 flex-1 flex-col gap-1.5">
        <label for="compare-with" class="{{ Ui::SECTION_LABEL }}">{{ $label }}</label>
        <input id="compare-with" name="with" type="text" list="compare-with-units" @if ($current !== null) value="{{ $current }}" @endif autocomplete="off" data-compare-suggestions="/games/{{ $game }}/unit-suggestions?without={{ Js::encodeURIComponent($unit) }}" placeholder="Unit name or id" class="{{ Ui::FIELD }}"/>
        <datalist id="compare-with-units"></datalist>
    </div>
    @if ($release)
        <input type="hidden" name="release" value="{{ $release }}"/>
    @endif
    <button type="submit" class="{{ Ui::button('ghost', 'base') }}">Compare units</button>
</form>
@vite('resources/js/games/compareSuggestions.ts')
