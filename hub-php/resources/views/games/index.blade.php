@extends('layouts.app', [
    'title' => 'Games',
    'description' => 'Browse the games the hub holds facts about: their factions, their units and their build trees.',
])

@use('App\Support\Ui')

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="games" :strength="0.05" />
    <div class="relative z-10 flex flex-col gap-8 py-12 {{ Ui::PAGE_READING }}">
        <x-ui.page-header title="Games">
            The games people play, what they are called, and every unit in them. <a class="{{ Ui::LINK }}" href="/add">Add your own game</a>
        </x-ui.page-header>

        @if ($error)
            <p class="text-sm text-red-400">The catalog could not be read just now. Try again in a moment.</p>
        @elseif ($rows === [])
            <div class="rounded-md border border-neutral-800 bg-card p-8 text-center">
                <p class="text-sm text-neutral-400">The hub holds facts about no games yet.</p>
            </div>
        @else
            {{-- Featured above the rule, everything else below it. Two lists
                 rather than one with a divider item, which would be a lie to a
                 screen reader. --}}
            <div class="flex flex-col gap-8">
                @foreach ([['Featured', $featured, false], [$featured !== [] ? 'All games' : 'Games', $rest, $featured !== []]] as [$heading, $block, $ruled])
                    @if ($block !== [])
                        <section class="flex flex-col gap-4{{ $ruled ? ' border-t border-neutral-800 pt-8' : '' }}">
                            <h2 class="{{ Ui::SECTION_LABEL }}">{{ $heading }}</h2>
                            <ul class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                @foreach ($block as $index => $game)
                                    <x-games.card :game="$game" :sides="$sides[$game['shortname']] ?? null" :art="$art[$game['shortname']] ?? []" :eager="! $ruled && $index < 6" />
                                @endforeach
                            </ul>
                        </section>
                    @endif
                @endforeach
            </div>
        @endif

        <p class="text-sm text-neutral-400">Looking for a map instead? <a class="{{ Ui::LINK }}" href="/maps">Every map the hub knows about</a>.</p>
    </div>
</main>
@endsection
