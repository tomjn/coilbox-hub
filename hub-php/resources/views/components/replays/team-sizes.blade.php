{{--
    How many replays were played at each team size, on a game's page and a
    map's. `sizes` is GameTotals::sizes, and `headline` an optional line over
    the table.
--}}
@props(['sizes', 'headline' => null])
@use('App\Domain\Replays\GameTotals')
<x-replays.figures title="Team sizes" :games="array_sum(array_column($sizes, 'replays'))">
    @if ($headline !== null)
        <p class="text-sm text-neutral-100">{{ $headline }}</p>
    @endif
    <table class="w-full text-sm">
        <thead class="text-neutral-400"><tr class="border-b border-neutral-800"><th scope="col" class="py-2 pr-4 text-left font-normal">Size</th><th scope="col" class="py-2 pl-4 text-right whitespace-nowrap tabular-nums font-normal">Replays</th></tr></thead>
        <tbody>
            @foreach ($sizes as $team)
                <tr class="border-b border-neutral-900"><th scope="row" class="py-2 pr-4 text-left font-normal break-words text-neutral-100">{{ GameTotals::sizeLabel($team['size']) }}</th><td class="py-2 pl-4 text-right whitespace-nowrap tabular-nums text-neutral-100">{{ number_format($team['replays']) }}</td></tr>
            @endforeach
        </tbody>
    </table>
</x-replays.figures>
