@props(['label', 'name' => null, 'size' => 'base'])
{{-- A destructive action that takes a second, deliberate click. The first
     opens a red panel saying what will happen, and the button in the slot
     does it. A details element, so it works without JavaScript and closes
     with the same button. `name` says what it acts on to a screen reader. --}}
<details {{ $attributes }}>
    <summary class="{{ App\Support\Ui::button('destructive', $size, 'inline-flex cursor-pointer list-none [&::-webkit-details-marker]:hidden') }}">{{ $label }}@if ($name)<span class="sr-only">, {{ $name }}</span>@endif</summary>
    <div class="mt-3 flex max-w-md flex-col gap-3 rounded-md border border-red-900 bg-red-950/30 p-4 text-sm text-neutral-200">
        {{ $slot }}
    </div>
</details>
