{{-- components/StatTable.tsx. A unit's stats, with a list of records drawn as
     its own table rather than a JSON blob. The label column is only as wide as
     its longest label, so each value sits close to its name. The key the
     catalog uses is the label's tooltip, for modders. --}}
@props(['stats'])
@use('App\Domain\Games\Stats')
@php $rows = Stats::statRows($stats); @endphp
@if ($rows === [])
    <p class="text-sm text-neutral-400">No stats reported for this unit yet.</p>
@else
    <dl class="grid grid-cols-[minmax(7rem,max-content)_minmax(0,1fr)] gap-x-8 text-sm sm:max-w-2xl">
        @foreach ($rows as $row)
            @php $tabular = Stats::tabularStatRows($stats[$row['key']]); @endphp
            @if ($tabular !== null)
                <div class="col-span-2 flex flex-col gap-1 border-b border-neutral-900 py-2">
                    <dt class="text-neutral-400" title="{{ $row['key'] }}">{{ $row['label'] }}</dt>
                    <dd class="min-w-0"><x-games.stat-records :records="$tabular" :label="$row['label']" /></dd>
                </div>
            @else
                <div class="col-span-2 grid grid-cols-subgrid border-b border-neutral-900 py-1.5">
                    <dt class="text-neutral-400" title="{{ $row['key'] }}">{{ $row['label'] }}</dt>
                    <dd class="min-w-0 break-words tabular-nums text-neutral-100">{{ Stats::formatStatValue($stats[$row['key']]) }}</dd>
                </div>
            @endif
        @endforeach
    </dl>
@endif
