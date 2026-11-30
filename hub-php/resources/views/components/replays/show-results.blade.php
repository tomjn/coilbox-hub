{{--
    The "Show results" box on the replay list and each replay's page (#757).
    Who won stays hidden until it is ticked, so nobody is spoiled. The page's
    style shows the results from this box, so it works with scripting off.
    The choice is remembered for the next page and visit.
--}}
@props(['label' => 'Show results'])
<label {{ $attributes->class('inline-flex min-h-8 cursor-pointer items-center gap-2 text-sm text-neutral-300') }}>
    <input type="checkbox" id="replays-show-results" class="size-4 accent-amber-500">
    {{ $label }}
</label>
<script>
    (() => {
        // Storage may be turned off, and then the choice is not remembered.
        const box = document.getElementById('replays-show-results');
        try {
            box.checked = localStorage.getItem('replays.show-results') === '1';
            box.addEventListener('change', () => localStorage.setItem('replays.show-results', box.checked ? '1' : '0'));
        } catch {}
    })();
</script>
