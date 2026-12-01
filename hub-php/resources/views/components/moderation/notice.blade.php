@props(['state'])
{{-- What just happened, at the top of a queue, after an action sent the
     moderator back to it. A success is a status and a failure an alert. The
     slot holds an undo, when there is one. --}}
@if (is_array($state))
    <div role="{{ $state['ok'] ? 'status' : 'alert' }}" class="flex flex-wrap items-center justify-between gap-3 rounded-md border px-4 py-3 text-sm {{ $state['ok'] ? 'border-emerald-800/70 bg-emerald-950/40 text-emerald-200' : 'border-red-900 bg-red-950/40 text-red-300' }}">
        <p class="min-w-0 break-words">{{ $state['message'] }}</p>
        {{ $slot }}
    </div>
@endif
