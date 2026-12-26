@extends('layouts.app', ['title' => 'Engine uploaders - Moderation'])
@use('App\Support\Ui')
@php
    $state = session('engineUploadersState');
    $card = 'flex flex-col gap-2 rounded-md border border-neutral-800 bg-card p-4 text-sm';
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="archives" :strength="0.08" />
    <x-moderation.nav current="engines" />
    <div class="relative z-10 {{ Ui::PAGE_READING }} flex flex-col gap-6 py-12">
        <x-ui.page-header title="Engine uploaders">People with this grant can upload test engine builds from Coilbox. Moderators can upload without it.</x-ui.page-header>

        <x-moderation.notice :state="$state" />

        <section class="flex flex-col gap-4" aria-labelledby="engines-grants">
            <h2 id="engines-grants" class="{{ Ui::SECTION_LABEL }}">Granted</h2>
            @if ($grants === [])
                <p class="{{ Ui::CARD }} text-sm text-neutral-400">Nobody has the grant yet.</p>
            @else
                <ul class="flex flex-col gap-3">
                    @foreach ($grants as $g)
                        @php $name = $names[$g['user_id']] ?? $g['user_id']; @endphp
                        <li class="{{ $card }}">
                            <div class="flex flex-wrap items-baseline justify-between gap-3">
                                <span class="font-medium text-neutral-100">{{ $name }}</span>
                                <span class="text-neutral-400"><x-ui.date-time :value="$g['granted_at']" /></span>
                            </div>
                            <p class="break-all font-mono text-neutral-400">{{ $g['user_id'] }}</p>
                            <p class="text-neutral-400">Granted by {{ $names[$g['granted_by']] ?? $g['granted_by'] }}</p>
                            <form method="post" action="/moderation/engines/revoke">
                                @csrf
                                <input type="hidden" name="user_id" value="{{ $g['user_id'] }}">
                                <button type="submit" class="{{ Ui::button('destructive') }}">Revoke {{ $name }}</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <x-moderation.account-finder id="engines-find" path="/moderation/engines" :term="$term" :found="$found" :granted="$granted" />
    </div>
</main>
@endsection
