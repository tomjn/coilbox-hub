{{--
    Whether a player page is claimed, and the claimant's settings (#797).
    `claim` is PlayerClaims::of, null when nobody claimed the page.
--}}
@use('App\Domain\Replays\PlayerClaims')
@use('App\Support\Ui')
@props(['path', 'claim', 'claimant', 'owner', 'moderator'])
@php
    $done = session('playerClaim');
    $box = 'size-4 shrink-0 accent-amber-500';
@endphp
@if (is_string($done) && isset(PlayerClaims::MESSAGES[$done]))
    @php $ok = $done !== 'notRemoved'; @endphp
    <p role="{{ $ok ? 'status' : 'alert' }}" class="text-sm {{ $ok ? 'text-neutral-300' : 'text-red-400' }}">{{ PlayerClaims::MESSAGES[$done] }}</p>
@endif
@if ($claim !== null)
    <section aria-labelledby="player-claim" class="flex flex-col gap-4 rounded-md border border-neutral-800 bg-card p-4">
        <h2 id="player-claim" class="text-base font-medium text-neutral-100">
            @if ($claim->show_owner)
                Claimed by <a class="{{ Ui::LINK }}" href="/profile/{{ $claim->user_id }}">{{ $claimant }}</a>
            @else
                Claimed by its player
            @endif
        </h2>
        @if ($owner)
            @if ($claim->hide_page)
                <p class="text-sm text-amber-300">Your page is hidden. Everyone else sees only that you hid it.</p>
            @endif
            <form method="post" action="{{ $path }}/claim" class="flex flex-col gap-3">
                @csrf
                <label class="flex items-start gap-2 text-sm text-neutral-300">
                    <input type="checkbox" name="hide_page" value="1" class="{{ $box }} mt-0.5" @checked($claim->hide_page)>
                    <span>Hide this page. It then says only that you hid it, your names stop linking here from replays, and you leave the player search.</span>
                </label>
                <label class="flex items-start gap-2 text-sm text-neutral-300">
                    <input type="checkbox" name="hide_names" value="1" class="{{ $box }} mt-0.5" @checked($claim->hide_names)>
                    <span>Hide my old names. The page and the player search show only the name you use now.</span>
                </label>
                <label class="flex items-start gap-2 text-sm text-neutral-300">
                    <input type="checkbox" name="show_owner" value="1" class="{{ $box }} mt-0.5" @checked($claim->show_owner)>
                    <span>Link this page to my hub profile.</span>
                </label>
                <p class="text-sm text-neutral-400">Replays do not change. Your names stay in each replay's player list, because they are in the file.</p>
                <button type="submit" class="self-start {{ Ui::button() }}" data-busy-label="Saving…">Save settings</button>
            </form>
            <x-players.claim-remove :path="$path" label="Remove my claim" note="Removing your claim shows the page and every name again." />
        @elseif ($moderator)
            <x-players.claim-remove :path="$path" label="Remove the claim" note="As a moderator you can remove the claim. Its settings go with it." />
        @endif
    </section>
@endif
