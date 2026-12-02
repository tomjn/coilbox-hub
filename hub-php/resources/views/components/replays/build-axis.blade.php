{{--
    The build orders' shared time axis (#780): a row for each minute and a
    column for each team, so what every team did in the same minute reads
    across one row. Times are row headers and teams column headers, so a
    screen reader can read along a minute. The time column stays in view
    while the teams scroll sideways. `columns` is each team's `team`, `name`,
    `colour` and `note`, said under its name when its column is empty. `rows`
    is {@see App\Domain\Replays\ReplayPage::byMinute()}. `cell` names the data
    attribute that marks each cell's team. `foot` is a last row's text by team.
--}}
@props(['id', 'caption', 'columns', 'rows', 'cell', 'buildpics' => [], 'footLabel' => null, 'foot' => []])
@php
    $time = 'sticky left-0 z-10 border-r border-neutral-800 bg-neutral-900 px-2 py-2 sm:px-3 text-left';
@endphp
<div class="flex flex-col gap-1">
    @if (count($columns) > 2)
        <p class="text-xs text-neutral-400">Where the teams do not fit, scroll the table sideways to see all {{ count($columns) }}. The time stays on the left.</p>
    @endif
    <div role="region" aria-labelledby="{{ $id }}" tabindex="0" class="overflow-x-auto rounded-lg border border-neutral-800 bg-card [scrollbar-color:var(--color-neutral-500)_transparent] [scrollbar-width:thin]">
        <table data-build-axis class="w-full border-separate border-spacing-0 text-sm">
            <caption id="{{ $id }}" class="sticky left-0 w-fit px-3 pt-2 text-left text-xs text-neutral-400">{{ $caption }}</caption>
            <thead>
                <tr>
                    <th scope="col" class="{{ $time }} align-bottom text-xs font-medium text-neutral-400">Time</th>
                    @foreach ($columns as $column)
                        <th scope="col" class="min-w-36 border-l border-neutral-800 sm:min-w-44 px-2 py-2 text-left align-bottom sm:px-3 font-medium">
                            <span class="flex items-center gap-2">
                                <span class="size-3 shrink-0 rounded-sm border border-neutral-700" style="background: {{ $column['colour'] ?? 'transparent' }}" aria-hidden="true"></span>
                                <span data-name class="min-w-0 break-words">{{ $column['name'] }}</span>
                            </span>
                            @if ($column['note'] !== null)
                                <span class="mt-0.5 block text-xs font-normal text-neutral-400">{{ $column['note'] }}</span>
                            @endif
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr>
                        <th scope="row" class="{{ $time }} border-t align-top text-xs font-normal leading-5 tabular-nums text-neutral-300">{{ $row['time'] }}</th>
                        @foreach ($columns as $column)
                            {{-- The team's colour down the edge of each of its cells, for when its name has scrolled away. --}}
                            <td {{ $cell }}="{{ $column['team'] }}" class="border-t border-l-2 border-t-neutral-800 px-2 py-2 sm:px-3 align-top" style="border-left-color: {{ $column['colour'] ?? 'var(--color-neutral-800)' }}">
                                @if ($row['cells'][$column['team']] !== [])
                                    <x-replays.order-list :entries="$row['cells'][$column['team']]" :buildpics="$buildpics" />
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
            @if ($footLabel !== null)
                <tfoot>
                    <tr>
                        <th scope="row" class="{{ $time }} border-t align-top text-xs font-normal text-neutral-400">{{ $footLabel }}</th>
                        @foreach ($columns as $column)
                            <td class="border-t border-l border-neutral-800 px-2 py-2 align-top text-xs sm:px-3 text-neutral-400">{{ $foot[$column['team']] ?? '' }}</td>
                        @endforeach
                    </tr>
                </tfoot>
            @endif
        </table>
    </div>
</div>
