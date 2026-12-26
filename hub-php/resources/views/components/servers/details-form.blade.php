{{-- The Details section of a lobby server, for its owner and for moderators. --}}
@props(['server', 'path'])
@use('App\Domain\Replays\LobbyServerEdit')
@use('App\Domain\Replays\LobbyServers')
@use('App\Support\Ui')
@php
    $label = 'flex flex-col gap-1.5 text-sm';
    $value = fn (string $field) => (string) old($field, $server->{$field} ?? '');
    // An unticked box sends nothing, so the name tells whether the Details form was the one refused. It can be null.
    $checked = fn (string $field) => array_key_exists('label', session()->getOldInput()) ? old($field) !== null : (bool) $server->{$field};
@endphp

<section class="flex flex-col gap-4 border-t border-neutral-900 pt-6" aria-labelledby="server-details">
    <h2 id="server-details" class="{{ Ui::SECTION_LABEL }}">Details</h2>
    <form method="post" action="{{ $path }}" class="flex flex-col gap-4">
        @csrf
        <label class="{{ $label }}">
            <span class="text-neutral-400">Name</span>
            <input name="label" required maxlength="{{ LobbyServers::LABEL_MAX }}" value="{{ $value('label') }}" autocomplete="off" class="{{ Ui::FIELD }}">
        </label>
        <label class="{{ $label }}">
            <span class="text-neutral-400">Description, optional</span>
            <textarea name="description" rows="6" maxlength="{{ LobbyServerEdit::DESCRIPTION_MAX }}" class="{{ Ui::FIELD }}">{{ $value('description') }}</textarea>
        </label>
        <label class="{{ $label }}">
            <span class="text-neutral-400">Website, optional</span>
            <input type="url" name="website" maxlength="{{ LobbyServerEdit::URL_MAX }}" value="{{ $value('website') }}" placeholder="https://" class="{{ Ui::FIELD }}">
        </label>
        <label class="{{ $label }}">
            <span class="text-neutral-400">Discord invite, optional</span>
            <input type="url" name="discord" maxlength="{{ LobbyServerEdit::URL_MAX }}" value="{{ $value('discord') }}" placeholder="https://discord.gg/" class="{{ Ui::FIELD }}">
        </label>
        <label class="flex items-start gap-3 text-sm">
            <input type="checkbox" name="listed" value="1" @checked($checked('listed')) class="mt-0.5 size-6 shrink-0">
            <span class="flex flex-col gap-1">
                <span class="text-neutral-200">Listed</span>
                <span class="text-neutral-400">Shown on the servers list and to Coilbox. Unlisted, the page still opens for anyone with the link.</span>
            </span>
        </label>
        <div>
            <button type="submit" class="{{ Ui::button('primary') }}" data-busy-label="Saving…">Save the server</button>
        </div>
    </form>
</section>
