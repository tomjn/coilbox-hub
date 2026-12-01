{{-- Games and wins in rows (#793). A row with a `game` gets a Game column, and a row with an `href` links its name. --}}
@props(['rows', 'label'])
@use('App\Domain\Replays\Figures')
@use('App\Support\Ui')
@php
    $withGame = isset($rows[0]['game']);
    $th = 'py-2 pr-4 text-left font-normal';
    $num = 'py-2 pl-4 text-right whitespace-nowrap tabular-nums';
@endphp
<div class="overflow-x-auto">
    <table class="w-full text-sm">
        <thead class="text-neutral-400">
            <tr class="border-b border-neutral-800">
                <th scope="col" class="{{ $th }}">{{ $label }}</th>
                @if ($withGame)
                    <th scope="col" class="{{ $th }}">Game</th>
                @endif
                <th scope="col" class="{{ $num }} font-normal">Games</th>
                <th scope="col" class="{{ $num }} font-normal">Won</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr class="border-b border-neutral-900 text-neutral-100">
                    <th scope="row" class="{{ $th }} break-words">@isset($row['href'])<a class="{{ Ui::LINK }}" href="{{ $row['href'] }}">{{ $row['name'] }}</a>@else{{ $row['name'] }}@endisset</th>
                    @if ($withGame)
                        <td class="py-2 pr-4 break-words text-neutral-400">{{ $row['game'] }}</td>
                    @endif
                    <td class="{{ $num }}">{{ number_format($row['replays']) }}</td>
                    <td class="{{ $num }}">{{ Figures::rate($row['won'], $row['decided']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
