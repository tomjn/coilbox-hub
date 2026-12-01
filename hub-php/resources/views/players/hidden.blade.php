@extends('layouts.app', [
    'title' => 'Hidden player page',
    'description' => 'This player hid their page.',
    'robots' => 'noindex',
])

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="skirmish" :strength="0.05" />
    <div class="relative z-10 flex flex-col gap-8 py-12 {{ App\Support\Ui::PAGE_WIDE }}">
        <x-ui.page-header title="Hidden player page">
            <p>This player hid their page.</p>
            <p class="mt-1 text-sm">Their names still show in the replays they played in.</p>
        </x-ui.page-header>
        @if ($moderator)
            <x-players.claim-remove :path="$path" label="Remove the claim" note="As a moderator you can remove the claim. The page shows again, with every name." />
        @endif
    </div>
</main>
@endsection

@if ($moderator)
    <x-ui.busy-submit />
@endif
