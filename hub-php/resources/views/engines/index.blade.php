@extends('layouts.app', ['title' => 'Engines', 'robots' => 'noindex'])
@use('App\Domain\Engines\Engines')
@use('App\Support\Ui')

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="relative z-10 {{ Ui::PAGE_READING }} flex flex-col gap-8 py-12">
        <x-ui.page-header title="Engines">
            Unofficial Recoil engine builds for platforms the official releases do not cover. Coilbox can install them for you. Open its settings, go to Engines and look under Hub test builds.
        </x-ui.page-header>

        <p role="note" class="rounded-md border border-amber-900 bg-card p-4 text-sm text-amber-200">{{ Engines::WARNING }}</p>

        @if ($state)
            <p role="{{ $state['ok'] ? 'status' : 'alert' }}" class="text-sm {{ $state['ok'] ? 'text-green-400' : 'text-red-400' }}">{{ $state['message'] }}</p>
        @endif

        @forelse ($byPlatform as $platform => $engines)
            <section class="flex flex-col gap-3" aria-labelledby="platform-{{ $platform }}">
                <h2 id="platform-{{ $platform }}" class="text-lg font-semibold tracking-tight">
                    {{ Engines::platformLabel($platform) }}
                    <span class="ml-2 font-mono text-sm font-normal text-neutral-400">{{ $platform }}</span>
                </h2>
                <ul class="flex flex-col gap-3">
                    @foreach ($engines as $engine)
                        <li class="relative flex flex-col gap-1 rounded-md border border-neutral-800 bg-card p-4 transition-colors hover:border-neutral-600">
                            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                                {{-- The link covers the whole card, so a tap anywhere on it opens the build. --}}
                                <a href="{{ Engines::pagePath($engine['version'], $engine['platform']) }}" class="break-all text-base font-medium text-neutral-100 underline decoration-neutral-500 underline-offset-4 after:absolute after:inset-0 after:rounded-md hover:decoration-current">{{ $engine['version'] }}</a>
                                <span class="text-sm text-neutral-400">{{ Engines::size($engine['size']) }}, listed <x-ui.date-time :value="$engine['listed_at']" /></span>
                            </div>
                            <p class="whitespace-pre-line break-words text-sm text-neutral-400">{{ $engine['note'] }}</p>
                            @if ($engine['sources'] === [])
                                <p class="text-sm text-amber-200">No mirror holds this build right now.</p>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @empty
            <div class="{{ Ui::CARD }} flex flex-col items-center gap-4 py-10 text-center">
                <x-ui.unit-art class="mx-auto w-32" />
                <p class="text-neutral-300">No engine builds are listed right now.</p>
            </div>
        @endforelse
    </div>
</main>
@endsection
