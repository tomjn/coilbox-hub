{{-- One changed unit and what moved on it, ChangesView.tsx ChangedUnit. --}}
@props(['game', 'unit', 'from', 'to', 'labels', 'factionNames', 'picture' => null])
@use('App\Domain\Games\Js')
@use('App\Domain\Games\Stats')
@php
    $link = App\Support\Ui::LINK;
    $compare = '/games/'.$game.'/units/'.Js::encodeURIComponent($unit['unit_name']).'/compare?left='.Js::encodeURIComponent($from).'&right='.Js::encodeURIComponent($to);
    $side = fn (?string $key) => $key ? ($factionNames[$key] ?? $key) : 'none';
    $builds = function (array $names) use ($labels, $game, $link) {
        $parts = [];
        foreach ($names as $index => $name) {
            $known = $labels[$name] ?? null;
            $parts[] = '<span>'.($index > 0 ? ', ' : '').($known
                ? '<a href="/games/'.e($game).'/units/'.e(Js::encodeURIComponent($known['name'])).'" class="'.$link.'">'.e($known['label']).'</a>'
                : e($name)).'</span>';
        }

        return new Illuminate\Support\HtmlString(implode('', $parts));
    };
@endphp
<div class="flex flex-col gap-2">
    <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
        <x-games.change-unit-link :game="$game" :unit="$unit" :picture="$picture" />
        <a href="{{ $compare }}" class="text-sm text-neutral-400 {{ $link }}">Compare releases<span class="sr-only"> of {{ $unit['full_name'] ?? $unit['unit_name'] }}</span></a>
    </div>
    <dl class="grid grid-cols-[minmax(7rem,max-content)_1fr] gap-x-4 gap-y-1 text-sm tabular-nums sm:pl-10">
        @if ($unit['renamed'])
            <dt class="text-neutral-400">Name</dt>
            <dd class="break-words text-neutral-100">{{ $unit['renamed']['from'] ?? '-' }} to {{ $unit['renamed']['to'] ?? '-' }}</dd>
        @endif
        @if ($unit['faction'])
            <dt class="text-neutral-400">Faction</dt>
            <dd class="break-words text-neutral-100">{{ $side($unit['faction']['from']) }} to {{ $side($unit['faction']['to']) }}</dd>
        @endif
        @foreach ($unit['stats'] as $stat)
            @php
                // An entry cached before the raw values were added has neither.
                $hasValues = array_key_exists('fromValue', $stat) && array_key_exists('toValue', $stat);
                $fromRecords = $hasValues ? Stats::tabularStatRows($stat['fromValue']) : null;
                $toRecords = $hasValues ? Stats::tabularStatRows($stat['toValue']) : null;
                $differing = $hasValues ? Stats::differingRecords($stat['fromValue'], $stat['toValue']) : null;
                $delta = $hasValues ? Stats::statDelta($stat['fromValue'], $stat['toValue']) : null;
                $name = $unit['full_name'] ?? $unit['unit_name'];
            @endphp
            @if ($fromRecords !== null || $toRecords !== null)
                <div class="col-span-2 flex flex-col gap-1">
                    <dt class="text-neutral-400">{{ $stat['label'] }}</dt>
                    <dd class="flex min-w-0 flex-col gap-4 text-neutral-100">
                        @foreach ([
                            [$from, $differing['left'] ?? $fromRecords, $stat['from']],
                            [$to, $differing['right'] ?? $toRecords, $stat['to']],
                        ] as [$release, $records, $text])
                            <div class="flex min-w-0 flex-col gap-1">
                                <div class="text-neutral-400">In {{ $release }}</div>
                                @if ($records)
                                    <x-games.stat-records :records="$records" :label="$stat['label'].' in '.$release.', '.$name" />
                                @elseif ($differing !== null)
                                    <span class="text-neutral-400">None</span>
                                @else
                                    <span>{{ $text }}</span>
                                @endif
                            </div>
                        @endforeach
                    </dd>
                </div>
            @else
                <div class="contents">
                    <dt class="text-neutral-400">{{ $stat['label'] }}</dt>
                    <dd class="break-all text-neutral-100">{{ $stat['from'] }} to {{ $stat['to'] }}@if ($delta !== null)<span class="ml-1.5 text-amber-300">{{ $delta }}</span>@endif</dd>
                </div>
            @endif
        @endforeach
        @if ($unit['builds']['gained'] !== [])
            <dt class="text-neutral-400">Can now build</dt>
            <dd class="text-neutral-100">{{ $builds($unit['builds']['gained']) }}</dd>
        @endif
        @if ($unit['builds']['lost'] !== [])
            <dt class="text-neutral-400">Can no longer build</dt>
            <dd class="text-neutral-100">{{ $builds($unit['builds']['lost']) }}</dd>
        @endif
    </dl>
</div>
