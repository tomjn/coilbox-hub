@props(['form'])
{{-- A form's own answer, flashed back under its key by ModerationController::answer().
     Boxed so a save or a refusal stands out from the hints around it. --}}
@php
    $answer = session('toggle');
    $state = is_array($answer) && ($answer['form'] ?? null) === $form ? $answer : null;
@endphp
@if ($state)
    <p role="{{ $state['ok'] ? 'status' : 'alert' }}" {{ $attributes->merge(['class' => 'rounded-md border px-3 py-2 text-sm '.($state['ok'] ? 'border-neutral-700 bg-neutral-900 text-neutral-200' : 'border-red-800 bg-red-950/40 text-red-300')]) }}>{{ $state['message'] }}</p>
@endif
