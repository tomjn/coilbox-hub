{{--
    Games or maps with the replays behind each. A row links to `href` followed
    by its `keyName` value, and is plain text where the hub has no page for it.
--}}
@props(['rows', 'href', 'keyName'])
@use('App\Domain\Replays\Figures')
@use('App\Support\Ui')
<ul {{ $attributes->class('flex flex-col gap-1') }}>
    @foreach ($rows as $row)
        <li class="flex flex-wrap items-baseline justify-between gap-x-4">
            @if ($row[$keyName] !== null)
                <a href="{{ $href.rawurlencode($row[$keyName]) }}" class="{{ Ui::LINK }} min-w-0 break-words py-0.5">{{ $row['name'] }}</a>
            @else
                <span class="min-w-0 break-words py-0.5 text-neutral-100">{{ $row['name'] }}</span>
            @endif
            <span class="shrink-0 tabular-nums text-neutral-400">{{ Figures::replays($row['replays']) }}</span>
        </li>
    @endforeach
</ul>
