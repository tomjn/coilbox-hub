@props(['commands'])
{{-- The way to use an item without coilbox
     (issue #418): the autohost commands, copied from one block. A project's
     lines each set one option, so their order is only for reading. A preset's
     rebuild a game setup step by step, and the map has to come first. --}}
@php
    use App\Domain\Gallery\ModProject;

    // A project can have thousands of each, more than anybody can read.
    $reasons = array_slice($commands['withheld'], 0, ModProject::CHANGELOG_ROW_LIMIT);
    $moreReasons = count($commands['withheld']) - count($reasons);
    $lines = $commands['lines'];
    $preset = $commands['kind'] === 'preset';
    $chunks = array_slice($commands['chunks'], 0, ModProject::CHANGELOG_ROW_LIMIT);
    $moreChunks = count($commands['chunks']) - count($chunks);
@endphp
<section id="lobby" class="flex min-w-0 flex-col gap-4 rounded-md border border-neutral-800 bg-card p-5">
    <div class="flex flex-col gap-1.5">
        <h2 class="text-lg font-semibold tracking-tight">Autohost commands</h2>
        @if (count($lines) > 0)
            <p class="text-sm text-neutral-400">Paste {{ count($lines) === 1 ? 'this command' : 'these '.count($lines).' commands' }} into a lobby&rsquo;s chat.</p>
        @endif
    </div>

    @if (count($lines) > 0)
        <x-ui.copy-commands :lines="$lines" />
        @if ($commands['typedValuesNote'])
            <p class="text-sm text-neutral-400">{{ $commands['typedValuesNote'] }}</p>
        @endif
    @else
        <div class="flex flex-col gap-1.5 text-sm text-neutral-400">
            <p>This {{ $preset ? 'preset' : 'project' }} cannot be {{ $preset ? 'rebuilt in a lobby' : 'pasted into a lobby whole' }}, so no commands are offered.</p>
            <ul class="list-disc pl-5">
                @foreach ($reasons as $reason)
                    <li>{{ $reason }}</li>
                @endforeach
            </ul>
            @if ($moreReasons > 0)
                <p>and {{ $moreReasons }} more part{{ $moreReasons === 1 ? '' : 's' }}</p>
            @endif
            <p>Import it into Coilbox to play {{ $preset ? 'it' : 'with it' }}.</p>
        </div>
    @endif

    @if (count($lines) > 0 && count($commands['notCarried']) > 0)
        <div class="flex flex-col gap-1.5 text-sm text-neutral-400">
            <p>What these commands could not set:</p>
            <ul class="list-disc pl-5">
                @foreach ($commands['notCarried'] as $note)
                    <li>{{ $note }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- A preset carries no Lua at all, so there is nothing behind its commands to read. --}}
    @if (count($chunks) > 0)
        <details class="group text-sm">
            <summary class="cursor-pointer self-start text-neutral-300 underline-offset-4 hover:text-white hover:underline">Read the Lua {{ count($lines) > 0 ? 'these commands carry' : 'it compiles to' }}</summary>
            <div class="mt-3 flex flex-col gap-4">
                @foreach ($chunks as $chunk)
                    <figure class="flex flex-col gap-1.5">
                        <figcaption class="flex flex-col gap-0.5">
                            <span class="text-neutral-100">{{ $chunk['title'] }}</span>
                            <span class="text-sm text-neutral-400">{{ $chunk['reason'] }}</span>
                        </figcaption>
                        <pre class="max-h-96 overflow-auto rounded border border-neutral-800 bg-black p-3 text-sm text-neutral-300">{{ $chunk['lua'] }}</pre>
                    </figure>
                @endforeach
                @if ($moreChunks > 0)
                    <p class="text-neutral-400">and {{ $moreChunks }} more part{{ $moreChunks === 1 ? '' : 's' }}</p>
                @endif
            </div>
        </details>
    @endif
</section>
