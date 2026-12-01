{{-- The list of what to fix, at the top of a form that came back with
     errors. Each line links to its field. The page script moves focus here,
     so a screen reader reads it out and a keyboard starts from it. It is not
     an alert as well, which would read it out twice.
     `problems` maps a field's id to its message. The key `form` is for a
     message about no one field, and is not linked. --}}
@if ($problems !== [])
    <div role="group" class="flex flex-col gap-3 rounded-md border-2 border-red-500 p-5" aria-labelledby="error-summary-title" tabindex="-1" data-error-summary>
        <h2 id="error-summary-title" class="text-lg font-semibold">There is a problem</h2>
        <ul class="flex flex-col gap-1.5 text-sm">
            @foreach ($problems as $field => $message)
                <li>
                    @if ($field !== 'form')
                        <a href="#{{ $field }}" class="text-red-300 underline underline-offset-4 transition-colors hover:text-red-200 active:text-red-200">{{ $message }}</a>
                    @else
                        <span class="text-red-300">{{ $message }}</span>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
@endif
