{{-- The optional games a widget was made for (#720). Most widgets run in any
     game, so the question stays closed unless games are already picked. With
     no script it is a list of checkboxes. `resources/js/widgets/gamePicker.ts`
     hides the list and drives the same checkboxes from a search field. --}}
@props(['games', 'picked', 'later' => 'You can add it later from the listing\'s edit page, once the game is on the hub.'])
@use('App\Support\Ui')
<details{{ $picked !== [] ? ' open' : '' }} class="group rounded-md border border-neutral-800 text-sm">
    <summary class="cursor-pointer rounded-md px-4 py-3 text-neutral-200 transition-colors hover:text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-neutral-400">Does this widget need a specific game?</summary>
    <div class="flex flex-col gap-3 border-t border-neutral-800 px-4 py-4" data-game-picker>
        <p class="text-neutral-400">Most widgets work in any game, so leave this empty unless the widget was made for one game. Is the game not on the hub yet? {{ $later }}</p>
        <div class="hidden flex-col gap-3" data-picker-search>
            <ul class="flex flex-wrap gap-2 empty:hidden" aria-label="Games picked" data-picker-chips></ul>
            <div class="relative flex flex-col gap-1.5">
                <label for="widget-game-search" class="text-neutral-400">Find a game</label>
                <input id="widget-game-search" type="text" role="combobox" aria-expanded="false" aria-autocomplete="list" aria-controls="widget-game-results" autocomplete="off" spellcheck="false" placeholder="Type part of its name" class="{{ Ui::FIELD }}">
                <ul id="widget-game-results" role="listbox" aria-label="Games" class="absolute top-full z-20 mt-1 hidden max-h-96 w-full overflow-y-auto rounded-md border border-neutral-800 bg-neutral-950 p-1 shadow-lg"></ul>
                <p class="hidden text-neutral-400" role="status" data-picker-none>No game on the hub matches that.</p>
            </div>
        </div>
        @if ($games === [])
            <p class="text-neutral-400">The hub has no games yet.</p>
        @else
            <fieldset class="flex flex-col gap-2" data-picker-list>
                <legend class="sr-only">Games</legend>
                @foreach ($games as $game)
                    <label class="flex items-start gap-3 rounded-md px-2 py-1.5" data-game="{{ $game['shortname'] }}" data-name="{{ $game['name'] }}" data-description="{{ $game['description'] }}">
                        <input type="checkbox" name="games[]" value="{{ $game['shortname'] }}" @checked(in_array($game['shortname'], $picked, true)) class="mt-2.5 size-4 shrink-0">
                        <span aria-hidden="true" class="flex h-8 w-12 shrink-0 items-center justify-center overflow-hidden rounded border border-neutral-800 bg-black" data-logo>
                            @if ($game['logo'])
                                <img src="{{ $game['logo'] }}" alt="" width="48" height="32" loading="lazy" decoding="async" class="size-full object-contain p-0.5">
                            @else
                                <x-icon name="games" class="w-4 text-neutral-600" />
                            @endif
                        </span>
                        <span class="flex min-w-0 flex-col">
                            <span class="text-neutral-100">{{ $game['name'] }}</span>
                            @if ($game['description'] !== '')
                                <span class="truncate text-neutral-400">{{ $game['description'] }}</span>
                            @endif
                        </span>
                    </label>
                @endforeach
            </fieldset>
        @endif
    </div>
</details>
@vite('resources/js/widgets/gamePicker.ts')
