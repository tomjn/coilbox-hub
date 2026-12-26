{{--
    The minute a replay tab shows, sent in the address so it works without
    JavaScript. The stats scripts find the box by `name=minutes`, so the form
    stays inside their block. `hidden` is what else the address must keep.
--}}
@props(['action', 'minutes', 'hidden' => [], 'label' => 'At minute', 'placeholder' => 'End of match'])
@use('App\Support\Ui')
@php
    $shown = $minutes === null ? null : rtrim(rtrim(number_format($minutes, 2, '.', ''), '0'), '.');
    $field = 'w-32 rounded-md border border-neutral-500 bg-card px-2 py-1.5 text-sm text-neutral-100 placeholder:text-neutral-400';
@endphp
<form method="get" action="{{ $action }}" class="flex flex-wrap items-end gap-2">
    @foreach ($hidden as $name => $value)
        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
    @endforeach
    <label class="flex flex-col gap-1 text-xs text-neutral-400">
        {{ $label }}
        <input type="text" inputmode="decimal" name="minutes" value="{{ $shown }}" placeholder="{{ $placeholder }}" class="{{ $field }}">
    </label>
    <button type="submit" class="{{ Ui::button('ghost', 'md') }} min-h-9">Apply</button>
</form>
