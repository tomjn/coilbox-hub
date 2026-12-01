{{-- UnitRenders in components/UnitPictures.tsx. Every angle the hub holds, or
     nothing when it holds none. A substituted render is the buildpic, which the
     portrait already shows. Two across on a phone and up to four across from
     sm, inside the page column, so all four angles fit on one screen. --}}
@props(['label', 'renders'])
@php
    $angles = ['top' => 'Top down', 'front' => 'Front', 'side' => 'Side', 'angled' => 'Angled'];
    $shown = array_values(array_filter($renders, fn (array $render) => $render['asset']['from'] !== 'placeholder' && ! $render['asset']['substituted']));
    $columns = [1 => 'sm:grid-cols-2 sm:max-w-sm', 2 => 'sm:grid-cols-2 sm:max-w-xl', 3 => 'sm:grid-cols-3 sm:max-w-3xl'][count($shown)] ?? 'sm:grid-cols-4';
@endphp
@if ($shown !== [])
    <section class="flex flex-col gap-3" aria-labelledby="unit-renders">
        <h2 id="unit-renders" class="{{ App\Support\Ui::SECTION_LABEL }}">Renders</h2>
        <ul class="grid grid-cols-2 gap-3 {{ $columns }}">
            @foreach ($shown as $render)
                @php $caption = $angles[$render['angle']] ?? $render['angle']; @endphp
                <li>
                    <figure class="flex h-full flex-col items-center gap-1 rounded-md border border-neutral-800 bg-[radial-gradient(closest-side,var(--color-neutral-800),black)] p-2">
                        <img src="{{ $render['asset']['url'] }}" alt="{{ $caption }} render of {{ $label }}" width="{{ $render['asset']['width'] }}" height="{{ $render['asset']['height'] }}" decoding="async" class="aspect-square h-auto w-full object-contain"/>
                        <figcaption class="text-sm text-neutral-400">{{ $caption }}</figcaption>
                    </figure>
                </li>
            @endforeach
        </ul>
    </section>
@endif
