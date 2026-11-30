{{-- compare/CompareTable.tsx. The side by side table both comparisons draw.
     The `left` and `right` slots are the column heads. A row that differs has
     an amber edge, and a number on the right says how far it moved. The
     "Only show differences" box hides the other rows with CSS alone, so it
     works without script. A list of records, such as weapons, draws as its own
     small table in each cell. `leftName` and `rightName` say in plain text
     what each column is, to name those tables for a screen reader. --}}
@props(['rows', 'leftName' => 'Left', 'rightName' => 'Right'])
@use('App\Domain\Games\Stats')
@php
    $differ = count(array_filter($rows, fn (array $row) => $row['changed']));
    $toggle = $differ > 0 && $differ < count($rows);
@endphp
<div class="flex flex-col gap-3 [&:has(#compare-differences:checked)_tr[data-same]]:hidden">
    @if ($toggle)
        <label class="flex w-fit items-center gap-2 text-sm text-neutral-300">
            <input id="compare-differences" type="checkbox" class="size-4 accent-amber-400"/>
            Only show the {{ $differ === 1 ? 'stat that differs' : $differ.' stats that differ' }}
        </label>
    @endif
    <div class="overflow-x-auto">
        <table class="w-full border-collapse text-sm tabular-nums">
            <thead>
                <tr class="border-b border-neutral-800 text-left text-sm text-neutral-400">
                    <th scope="col" class="py-2 pr-4 pl-3 align-bottom font-normal">Stat</th>
                    <th scope="col" class="py-2 pr-4 align-bottom font-normal">{{ $left }}</th>
                    <th scope="col" class="py-2 pr-4 align-bottom font-normal">{{ $right }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    @php
                        $leftRecords = Stats::tabularStatRows($row['leftValue'] ?? null);
                        $rightRecords = Stats::tabularStatRows($row['rightValue'] ?? null);
                        $delta = $row['changed'] ? Stats::statDelta($row['leftValue'] ?? null, $row['rightValue'] ?? null) : null;
                    @endphp
                    <tr @unless ($row['changed']) data-same @endunless class="border-b border-neutral-900{{ $row['changed'] ? ' bg-amber-400/5' : '' }}">
                        <th scope="row" class="border-l-2 py-2 pr-4 pl-3 text-left align-top font-normal {{ $row['changed'] ? 'border-amber-400 text-neutral-200' : 'border-transparent text-neutral-400' }}" title="{{ $row['key'] }}">{{ $row['label'] }}@if ($row['changed'])<span class="sr-only"> (differs)</span>@endif</th>
                        <td class="max-w-md py-2 pr-4 align-top text-neutral-100">
                            @if ($leftRecords !== null)
                                <x-games.stat-records :records="$leftRecords" :label="$row['label'].', '.$leftName" />
                            @else
                                <span class="wrap-anywhere">{{ $row['left'] }}</span>
                            @endif
                        </td>
                        <td class="max-w-md py-2 pr-4 align-top text-neutral-100">
                            @if ($rightRecords !== null)
                                <x-games.stat-records :records="$rightRecords" :label="$row['label'].', '.$rightName" />
                            @else
                                <span class="wrap-anywhere">{{ $row['right'] }}</span>
                                @if ($delta !== null)
                                    <span class="ml-1.5 text-amber-300">{{ $delta }}</span>
                                @endif
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
