@props(['lines'])
{{-- components/CopyCommands.tsx. Every autohost command in one block, with one
     button that copies the lot. The button sits in a bar above the commands,
     not beside or over them, because a tweakdef line is thousands of
     characters wide and a phone has no room to spare. The pre has select-all
     so dragging across it by hand still takes every line. --}}
<div class="flex flex-col gap-2" data-copy-commands>
    <div class="overflow-hidden rounded border border-neutral-800 bg-black">
        <div class="flex justify-end border-b border-neutral-800 px-2 py-1.5">
            <button type="button" data-copy-button class="{{ App\Support\Ui::button('ghost', 'sm', 'shrink-0') }}"><span aria-live="polite">{{ count($lines) === 1 ? 'Copy' : 'Copy all' }}</span></button>
        </div>
        <pre class="max-h-80 select-all overflow-auto p-3 text-sm leading-relaxed text-neutral-100" data-copy-text>{{ implode("\n", $lines) }}</pre>
    </div>
    <p class="text-sm text-neutral-400" data-copy-refused hidden>Your browser refused the copy. Click the commands to select them, then copy them yourself.</p>
</div>
@once
    @push('scripts')
        <script>
            document.addEventListener('click', async (event) => {
                const button = event.target instanceof Element ? event.target.closest('[data-copy-button]') : null;
                if (!button) return;
                const root = button.closest('[data-copy-commands]');
                try {
                    await navigator.clipboard.writeText(root.querySelector('[data-copy-text]').textContent);
                    button.firstElementChild.textContent = 'Copied';
                } catch {
                    root.querySelector('[data-copy-refused]').removeAttribute('hidden');
                }
            });
        </script>
    @endpush
@endonce
