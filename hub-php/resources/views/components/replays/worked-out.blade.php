{{-- When a section's replay figures were last worked out (#796). `at` is Figures::workedOut, in UTC, and nothing is drawn without it. --}}
@props(['at'])
@if ($at !== null)
    <p class="text-sm text-neutral-400">Figures last worked out <x-ui.date-time :value="\App\Support\Dates::stored($at)"/>.</p>
@endif
