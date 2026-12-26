{{-- The "Grant to someone" section: a search of the account directory with a grant button for each match. --}}
@props(['id', 'path', 'term', 'found', 'granted'])
@use('App\Support\Ui')

<section class="flex flex-col gap-4 border-t border-neutral-900 pt-6" aria-labelledby="{{ $id }}">
    <h2 id="{{ $id }}" class="{{ Ui::SECTION_LABEL }}">Grant to someone</h2>
    <form method="get" action="{{ $path }}" class="flex flex-wrap gap-3">
        <label class="sr-only" for="{{ $id }}-account">Find an account by id or name</label>
        <input id="{{ $id }}-account" name="q" value="{{ $term }}" placeholder="Find an account by id or name" class="{{ Ui::FIELD }} w-auto min-w-0 flex-1">
        <button type="submit" class="{{ Ui::button() }}">Find them</button>
    </form>

    @if ($found !== null)
        @if ($found['error'])
            <p role="alert" class="rounded-md border border-red-950 bg-card p-6 text-sm text-red-300">The directory could not be read: {{ $found['error'] }}</p>
        @elseif ($found['accounts'] === [])
            <p class="{{ Ui::CARD }} text-sm text-neutral-400">No account matches that.</p>
        @else
            <ul class="flex flex-col gap-3">
                @foreach ($found['accounts'] as $account)
                    @php $label = $account['display_name'] === '' ? 'Unknown' : $account['display_name']; @endphp
                    <li class="flex flex-col gap-2 rounded-md border border-neutral-800 bg-card p-4 text-sm">
                        <span class="font-medium text-neutral-100">{{ $label }}</span>
                        <p class="break-all font-mono text-neutral-400">{{ $account['id'] }}</p>
                        @if (isset($granted[$account['id']]))
                            <p class="text-neutral-400">Already granted.</p>
                        @else
                            <form method="post" action="{{ $path }}/grant">
                                @csrf
                                <input type="hidden" name="user_id" value="{{ $account['id'] }}">
                                <button type="submit" class="{{ Ui::button('primary') }}">Grant {{ $label }}</button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    @endif
</section>
