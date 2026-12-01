@extends('layouts.app', [
    'title' => $player->name.' on '.$player->label,
    'description' => 'Games '.$player->name.' played on '.$player->label.', from replays shared to Coilbox Hub.',
])

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="skirmish" :strength="0.05" />
    <div class="relative z-10 flex flex-col gap-10 py-12 {{ App\Support\Ui::PAGE_WIDE }}">
        <x-ui.page-header :title="$player->name">
            <p>Player on {{ $player->label }}. These figures come only from replays that players shared from Coilbox, so they may not cover every match.</p>
        </x-ui.page-header>
        <x-players.claim :path="$path" :claim="$claim" :claimant="$claimant" :owner="$owner" :moderator="$moderator" />

        {{-- One component for each section, so more can be added between them. --}}
        <x-players.games :figures="$figures" :worked-out="$workedOut" />
        <x-players.wins :figures="$figures" :worked-out="$workedOut" />
        <x-players.maps :figures="$figures" :worked-out="$workedOut" />
        <x-players.milestones :figures="$figures" :worked-out="$workedOut" />
        <x-players.company :player="$player" :figures="$figures" :worked-out="$workedOut" />
        <x-players.replays :player="$player" :replays="$replays" :maps="$maps" :page="$page" :last-page="$lastPage" />
    </div>
</main>
@endsection

@if ($claim !== null)
    <x-ui.busy-submit />
@endif

@push('scripts')
    @vite('resources/js/maps/listing.js')
@endpush
