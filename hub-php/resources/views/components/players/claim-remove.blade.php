{{-- Removing a claim on a player page (#797), for its owner or a moderator. --}}
@use('App\Support\Ui')
@props(['path', 'label', 'note'])
<form method="post" action="{{ $path }}/claim/remove" class="flex flex-col gap-2">
    @csrf
    <p class="text-sm text-neutral-400">{{ $note }}</p>
    <button type="submit" class="self-start {{ Ui::button('quiet') }}" data-busy-label="Removing…">{{ $label }}</button>
</form>
