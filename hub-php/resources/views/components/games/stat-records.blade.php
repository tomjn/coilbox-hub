{{-- A stat that is a list of records, such as a weapons summary, as a small
     table. `records` comes from Stats::tabularStatRows. It scrolls on its own
     so a wide list never pushes the page sideways on a phone. The scrolling
     box takes keyboard focus, so it can be scrolled with arrow keys, and
     `label` names it for a screen reader. --}}
@props(['records', 'label'])
@use('App\Domain\Games\Stats')
@php $columns = Stats::tabularColumns($records); @endphp
<div class="max-w-full overflow-x-auto" tabindex="0" role="region" aria-label="{{ $label }}">
    <table class="text-sm tabular-nums">
        <thead>
            <tr>
                @foreach ($columns as $column)
                    <th scope="col" class="border-b border-neutral-800 py-1 pr-4 text-left font-normal text-neutral-400 last:pr-0" title="{{ $column }}">{{ Stats::statLabel($column) }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($records as $record)
                <tr>
                    @foreach ($columns as $column)
                        <td class="whitespace-nowrap py-1 pr-4 text-neutral-100 last:pr-0">{{ Stats::formatStatValue($record[$column] ?? null) }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
