@extends('layouts.app', ['title' => 'Uploads - Moderation'])
@use('App\Domain\Mirrors\Removal')
@use('App\Support\Ui')
@php
    $card = Ui::CARD.' flex flex-col gap-3';
    $state = session('archivesState');
    $facts = fn (array $a) => [
        'kind' => $a['kind'],
        'shortname' => $a['shortname'],
        'internal_name' => $a['internal_name'],
        'version' => $a['version'],
    ];
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="archives" :strength="0.08" />
    <x-moderation.nav current="archives" />
    <div class="relative z-10 {{ Ui::PAGE_READING }} flex flex-col gap-6 py-12">
        <x-ui.page-header title="Uploads">Maps, games and engines uploaded from Coilbox to the hub's mirrors. Removing one is permanent. <a href="#archives-removed" class="text-neutral-300 underline underline-offset-4 hover:text-neutral-100 active:text-neutral-100">See what was removed</a>.</x-ui.page-header>

        <x-moderation.notice :state="$state" />

        @if ($error)
            <p role="alert" class="rounded-md border border-red-950 bg-card p-6 text-sm text-red-300">The uploads could not be read. Reload the page to try again.</p>
        @else
            <section class="flex flex-col gap-4" aria-labelledby="archives-reported">
                <h2 id="archives-reported" class="{{ Ui::SECTION_LABEL }}">Reported{{ $reported === [] ? '' : ', '.count($reported) }}</h2>
                <p class="text-sm text-neutral-400">A player's copy matched the hub's hash, but the archive inside said something different. Download it, look, then remove it or dismiss the reports.</p>
                @if ($reported === [])
                    <p class="{{ Ui::CARD }} text-sm text-neutral-400">Nothing waiting.</p>
                @else
                    <ul class="flex flex-col gap-4">
                        @foreach ($reported as $a)
                            <li class="{{ $card }}">
                                @include('moderation.partials.archive-facts', ['a' => $a])
                                {{-- Scrolls sideways on a phone rather than squeezing hashes into one word a line. --}}
                                <div class="-mx-5 overflow-x-auto px-5">
                                <table class="w-full min-w-lg text-left text-sm">
                                    <caption class="sr-only">What reporters found, against what the hub says</caption>
                                    <thead class="text-neutral-400">
                                        <tr><th scope="col" class="py-1 font-normal">Field</th><th scope="col" class="py-1 font-normal">Hub says</th><th scope="col" class="py-1 font-normal">Reporter found</th><th scope="col" class="py-1 font-normal">When</th></tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($a['reports'] as $report)
                                            @foreach ($report['found'] as $field => $value)
                                                <tr class="border-t border-neutral-900">
                                                    <td class="py-1 text-neutral-400">{{ Removal::fieldLabel($field) }}</td>
                                                    <td class="py-1 break-all">{{ $facts($a)[$field] ?? 'none' }}</td>
                                                    <td class="py-1 break-all">{{ $value ?? 'none' }}</td>
                                                    <td class="py-1 text-neutral-400"><x-ui.date-time :value="$report['created_at']" /></td>
                                                </tr>
                                            @endforeach
                                        @endforeach
                                    </tbody>
                                </table>
                                </div>
                                <div class="flex flex-wrap items-start gap-3">
                                    @include('moderation.partials.archive-remove', ['a' => $a])
                                    <form method="post" action="/moderation/archives/dismiss">
                                        @csrf
                                        <input type="hidden" name="archive_id" value="{{ $a['id'] }}">
                                        <button type="submit" class="{{ Ui::button('quiet') }}">Dismiss the reports</button>
                                    </form>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section class="flex flex-col gap-4 border-t border-neutral-900 pt-6" aria-labelledby="archives-recent">
                <h2 id="archives-recent" class="{{ Ui::SECTION_LABEL }}">Recent uploads</h2>
                <form class="flex flex-wrap gap-3" role="search">
                    <label class="sr-only" for="find-an-upload">Find an upload by part of its file name</label>
                    <input id="find-an-upload" name="q" value="{{ $term }}" type="search" placeholder="Part of a file name" class="{{ Ui::FIELD }} w-auto min-w-0 flex-1">
                    <button type="submit" class="{{ Ui::button('ghost') }}">Find it</button>
                </form>
                @if ($recent === [])
                    <p class="{{ Ui::CARD }} text-sm text-neutral-400">{{ $term === '' ? 'Nothing has been uploaded yet.' : 'No listed upload has a file name containing "'.$term.'".' }}</p>
                @else
                    <ul class="flex flex-col gap-4">
                        @foreach ($recent as $a)
                            <li class="{{ $card }}">
                                @include('moderation.partials.archive-facts', ['a' => $a])
                                @include('moderation.partials.archive-remove', ['a' => $a])
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section class="flex flex-col gap-4 border-t border-neutral-900 pt-6" aria-labelledby="archives-removed">
                <h2 id="archives-removed" class="{{ Ui::SECTION_LABEL }} scroll-mt-24">Removed</h2>
                <p class="text-sm text-neutral-400">The newest removals first. Only moderators see the notes and who removed each upload.</p>
                @if ($removed === [])
                    <p class="{{ Ui::CARD }} text-sm text-neutral-400">Nothing has been removed yet.</p>
                @else
                    <ul class="flex flex-col gap-4">
                        @foreach ($removed as $a)
                            <li class="{{ $card }}">
                                @include('moderation.partials.archive-facts', ['a' => $a])
                                <dl class="grid grid-cols-[max-content_1fr] gap-x-4 gap-y-1 text-sm">
                                    <dt class="text-neutral-400">Reason</dt>
                                    <dd>{{ Removal::LABELS[$a['removal_reason']] ?? 'Removed' }}</dd>
                                    <dt class="text-neutral-400">Note</dt>
                                    <dd class="wrap-anywhere">{{ $a['removal_note'] ?? 'None' }}</dd>
                                    <dt class="text-neutral-400">Removed by</dt>
                                    <dd>
                                        @if ($a['removed_by_name'])
                                            <a href="/profile/{{ $a['removed_by'] }}" class="text-neutral-300 underline underline-offset-4 hover:text-neutral-100 active:text-neutral-100">{{ $a['removed_by_name'] }}</a>
                                        @else
                                            An account with no profile name <span class="break-all font-mono text-neutral-500">{{ $a['removed_by'] }}</span>
                                        @endif
                                    </dd>
                                    <dt class="text-neutral-400">Removed</dt>
                                    <dd><x-ui.date-time :value="$a['removed_at']" /></dd>
                                </dl>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endif
    </div>
</main>
@endsection
