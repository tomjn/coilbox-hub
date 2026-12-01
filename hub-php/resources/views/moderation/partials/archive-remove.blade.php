@use('App\Domain\Mirrors\Removal')
@use('App\Support\Ui')
{{-- Folded away until asked for, because removing is permanent and a list of
     uploads with a form open under each one is hard to read. --}}
<x-moderation.confirm label="Remove" :name="$a['filename']">
    <p>The hub stops linking it at once, and every mirror deletes it on its next sync. Its file and file name can never be uploaded again.</p>
    <form method="post" action="/moderation/archives/remove" class="flex flex-col gap-3">
        @csrf
        <input type="hidden" name="archive_id" value="{{ $a['id'] }}">
        @if (! empty($return))
            <input type="hidden" name="return" value="{{ $return }}">
        @endif
        <label class="flex flex-col gap-1.5 text-sm">
            <span class="text-neutral-300">Reason</span>
            <select name="reason" required class="{{ Ui::FIELD }}">
                <option value="">Pick a reason</option>
                @foreach (Removal::MODERATOR_REASONS as $code => $label)
                    <option value="{{ $code }}">{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="flex flex-col gap-1.5 text-sm">
            <span class="text-neutral-300">Note, only moderators see it</span>
            <input name="note" maxlength="2000" class="{{ Ui::FIELD }}">
        </label>
        <div>
            <button type="submit" class="{{ Ui::button('destructive') }}">Remove it for good<span class="sr-only">, {{ $a['filename'] }}</span></button>
        </div>
    </form>
</x-moderation.confirm>
