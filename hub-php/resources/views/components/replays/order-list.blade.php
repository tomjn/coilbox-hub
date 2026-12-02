{{--
    One list of build orders or of first finishes: a time, the unit's buildpic
    where the game has any, its name, how many in a row and the milestones it
    reached. `timeWidth` is the time's width on a phone, the same for every
    entry in a table so the names line up.
--}}
@props(['entries', 'buildpics' => [], 'timeWidth' => 'w-12'])
<ol {{ $attributes->class('flex flex-col gap-0.5 text-sm') }}>
    @foreach ($entries as $entry)
        <li class="flex gap-1.5 sm:gap-2"><span class="{{ $timeWidth }} shrink-0 text-xs sm:w-12 leading-5 tabular-nums text-neutral-400">{{ $entry['time'] }}</span>@if ($buildpics !== [])<span class="hidden size-5 shrink-0 overflow-hidden rounded-sm bg-neutral-900 sm:block">@isset($buildpics[$entry['name'] ?? ''])<img src="{{ $buildpics[$entry['name']] }}" alt="" width="20" height="20" loading="lazy" decoding="async" class="size-5 object-cover">@endisset</span>@endif<span class="min-w-0 hyphens-auto break-words">{{ $entry['label'] }}@if (($entry['count'] ?? 1) > 1)&nbsp;<span class="whitespace-nowrap text-neutral-400">&times;{{ $entry['count'] }}</span>@endif @foreach ($entry['milestones'] ?? [] as $milestone) <span class="inline-block rounded border border-amber-500/40 px-1.5 text-xs leading-4 text-amber-400">{{ $milestone }}</span>@endforeach</span></li>
    @endforeach
</ol>
