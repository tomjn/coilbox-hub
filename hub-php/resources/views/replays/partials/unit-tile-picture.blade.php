{{--
    The picture and name on a unit's tile. The picture has no words of its own,
    because the name follows it. Included, not a component: the Armies tab draws
    hundreds, and components made that page much slower to render.
--}}
<span class="size-12 overflow-hidden rounded-sm bg-neutral-900">
    @if ($picture !== null)
        <img src="{{ $picture }}" alt="" width="48" height="48" loading="lazy" decoding="async" class="size-12 object-cover">
    @endif
</span>
<span class="line-clamp-2 w-full break-words text-[11px] leading-tight text-neutral-300">{{ $label }}</span>
