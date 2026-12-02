@extends('layouts.app', ['title' => 'Your mirror requests', 'robots' => 'noindex'])
@use('App\Support\Ui')
@php
    $states = [
        'waiting' => ['Waiting', 'border-amber-900 text-amber-200'],
        'approved' => ['Approved', 'border-green-900 text-green-300'],
        'rejected' => ['Rejected', 'border-red-900 text-red-300'],
    ];
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="games" :strength="0.09" />
    <div class="relative z-10 {{ Ui::PAGE_FORM }} flex flex-col gap-8 py-12">
        <x-ui.page-header title="Your mirror requests" :crumbs="[['label' => 'Your account', 'href' => '/account'], ['label' => 'Your mirror requests']]">
            Requests you sent to add a download mirror to the hub. A hub moderator decides each one. The hub does not email you, so check here.
        </x-ui.page-header>

        @if ($requests === null)
            <p role="alert" class="rounded-md border border-red-950 bg-card p-6 text-sm text-red-300">Your requests could not be read. Reload the page to try again.</p>
        @elseif ($requests === [])
            <div class="{{ Ui::CARD }} flex flex-col gap-3 text-sm text-neutral-400">
                <p>You have not asked for a mirror yet. Your mirror's setup page links to the request form.</p>
            </div>
        @else
            <ul class="flex flex-col gap-4">
                @foreach ($requests as $r)
                    @php [$label, $class] = $states[$r['state']] ?? [$r['state'], 'border-neutral-700 text-neutral-400']; @endphp
                    <li class="{{ Ui::CARD }} flex flex-col gap-3">
                        <div class="flex items-start justify-between gap-3">
                            <h2 class="min-w-0 break-all text-base font-medium">{{ $r['name'] }}</h2>
                            <span class="shrink-0 rounded-full border px-2 py-0.5 text-xs {{ $class }}">{{ $label }}</span>
                        </div>
                        <dl class="grid grid-cols-[max-content_1fr] gap-x-4 gap-y-1 text-sm">
                            <dt class="text-neutral-400">ID</dt>
                            <dd class="break-all font-mono">{{ $r['mirror_id'] }}</dd>
                            <dt class="text-neutral-400">Address</dt>
                            <dd class="break-all">{{ $r['base_url'] }}</dd>
                            <dt class="text-neutral-400">Asked</dt>
                            <dd><x-ui.date-time :value="$r['requested_at']" /></dd>
                            @if ($r['decided_at'] !== null)
                                <dt class="text-neutral-400">{{ $label }}</dt>
                                <dd><x-ui.date-time :value="$r['decided_at']" /></dd>
                            @endif
                        </dl>
                        @if ($r['state'] === 'rejected')
                            <div class="rounded-md border border-red-900 p-3 text-sm">
                                <p class="text-neutral-400">The moderator's reason</p>
                                <p class="mt-1 whitespace-pre-line break-words text-neutral-200">{{ $r['rejection_reason'] }}</p>
                            </div>
                            <p class="text-sm text-neutral-400">If you have fixed the problem, <a href="/mirrors/new" class="{{ Ui::LINK }}">ask again</a>.</p>
                        @elseif ($r['state'] === 'approved')
                            <p class="text-sm text-neutral-400">Your mirror is on the hub. It gets no downloads until its first sync report passes the hub's check.</p>
                        @else
                            <p class="text-sm text-neutral-400">A moderator has not decided yet.</p>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</main>
@endsection
