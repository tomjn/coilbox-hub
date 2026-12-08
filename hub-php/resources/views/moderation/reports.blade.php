@extends('layouts.app', ['title' => 'Reports - Moderation'])
@use('App\Domain\Gallery\Labels as ItemLabels')
@use('App\Domain\Maps\Labels')
@use('App\Domain\Maps\Report')
@use('App\Domain\Moderation\ReportQueue')
@use('App\Domain\Replays\ReplayModeration')
@use('App\Domain\Skins\Skins')
@use('App\Support\Ui')
@php
    $card = Ui::CARD.' flex flex-col gap-3';
    $state = session('reportsState') ?? session('replayModeration');
    $total = array_sum(array_map(fn ($g) => count($g['reports']), $groups));
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    {{-- A handful of reports, so a little stronger than the gallery. --}}
    <x-ui.art-backdrop drawing="archives" :strength="0.08" />
    <x-moderation.nav current="reports" />
    <div class="relative z-10 {{ Ui::PAGE_READING }} flex flex-col gap-6 py-12">
        <x-ui.page-header title="Reports">
            @if ($groups === [])
                Nothing is waiting.
            @else
                {{ ReportQueue::count($total) }} on {{ count($groups) === 1 ? '1 thing' : count($groups).' things' }}, newest first. Reports on the same thing are decided together.
            @endif
        </x-ui.page-header>

        <x-moderation.notice :state="$state">
            @if ($state['undo'] ?? false)
                <form method="post" action="/moderation/reports/reopen">
                    @csrf
                    @foreach ($state['undo'] as $id)
                        <input type="hidden" name="report_id[]" value="{{ $id }}">
                    @endforeach
                    <button type="submit" class="{{ Ui::button('ghost', 'sm') }}">Undo</button>
                </form>
            @endif
            @if ($state['undoWithdraw'] ?? false)
                <form method="post" action="/moderation/items/restore">
                    @csrf
                    <input type="hidden" name="item_id" value="{{ $state['undoWithdraw'] }}">
                    <input type="hidden" name="title" value="{{ $state['undoTitle'] ?? '' }}">
                    <input type="hidden" name="from" value="queue">
                    <button type="submit" class="{{ Ui::button('ghost', 'sm') }}">Undo</button>
                </form>
            @endif
            @if ($state['restoreSkin'] ?? false)
                <form method="post" action="/moderation/skins/restore">
                    @csrf
                    <input type="hidden" name="skin_id" value="{{ $state['restoreSkin'] }}">
                    <input type="hidden" name="from" value="queue">
                    <button type="submit" class="{{ Ui::button('ghost', 'sm') }}">Restore it</button>
                </form>
            @endif
        </x-moderation.notice>

        @if ($groups === [])
            <div class="{{ Ui::CARD }} flex flex-col items-center gap-3 p-8 text-center">
                <x-ui.unit-art class="w-40" :caption="false" />
                <p class="text-sm text-neutral-400">Nothing waiting. New reports show up here.</p>
            </div>
        @else
            <ul class="flex flex-col gap-4">
                @foreach ($groups as $group)
                    @php
                        $first = $group['reports'][0];
                        $ids = array_column($group['reports'], 'id');
                        $item = $first['item'] ?? null;
                        $map = $first['map'] ?? null;
                        $replay = $group['target'] === 'replay' ? ($replays[$first['replay_id']] ?? null) : null;
                        $listed = $replay && $replay['state'] === 'listed';
                        $withdrawn = $item && $item['deleted_at'];
                        $skin = $group['target'] === 'skin' ? ($skins[$first['skin_id']] ?? null) : null;
                        [$title, $href, $meta] = match ($group['target']) {
                            'replay' => [
                                $listed ? 'Replay on '.($replay['map'] ?? 'an unknown map') : 'A replay that is no longer on the hub',
                                $listed ? '/replays/'.$first['replay_id'] : null,
                                'Replay'.($replay && $replay['game'] ? ', '.$replay['game'] : ''),
                            ],
                            'map' => [
                                $map ? Labels::title($map['display_name'], $map['map_name'], $map['map_version'] ?? null) : 'A deleted map',
                                $map ? '/map/'.$map['slug'] : null,
                                'Map',
                            ],
                            'skin' => [
                                $skin['title'] ?? 'A deleted skin',
                                $skin ? Skins::pagePath($first['skin_id']) : null,
                                'Skin'.(($skin['author'] ?? null) !== null ? ' by '.$skin['author'] : '').($skin && ! $skin['listed'] ? ', already removed' : ''),
                            ],
                            default => [
                                $item['title'] ?? 'A deleted item',
                                $item ? ($withdrawn ? '/item/'.$item['id'].'/withdrawn' : '/item/'.$item['id']) : null,
                                $item ? ItemLabels::item((string) $item['kind']).(($item['author_name'] ?? '') !== '' ? ' by '.$item['author_name'] : '').($withdrawn ? ', already withdrawn' : '') : 'Gallery item',
                            ],
                        };
                    @endphp
                    <li class="{{ $card }}">
                        <div class="flex flex-col gap-1">
                            <p class="text-sm text-neutral-400">{{ $meta }}</p>
                            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                                @if ($href)
                                    <a href="{{ $href }}" class="min-w-0 break-words text-lg font-medium text-neutral-100 underline-offset-4 hover:underline active:underline">{{ $title }}</a>
                                @else
                                    <span class="min-w-0 break-words text-lg font-medium">{{ $title }}</span>
                                @endif
                                @if (count($group['reports']) > 1)
                                    <span class="rounded-full bg-amber-400/15 px-2 py-0.5 text-sm font-medium text-amber-300">{{ ReportQueue::count(count($group['reports'])) }}</span>
                                @endif
                            </div>
                        </div>

                        <ul class="flex flex-col divide-y divide-neutral-800 border-y border-neutral-800">
                            @foreach ($group['reports'] as $r)
                                <li class="flex flex-col gap-1 py-3">
                                    @if ($group['target'] === 'map')
                                        <p class="text-sm font-medium text-neutral-200">{{ Report::KINDS[$r['kind']] ?? 'Unknown kind' }}</p>
                                    @endif
                                    <p class="whitespace-pre-wrap break-words text-sm text-neutral-300">{{ $r['reason'] }}</p>
                                    <p class="text-sm text-neutral-400">{{ ($r['reporter_id'] ?? null) ? ($reporters[$r['reporter_id']] ?? 'Unknown') : 'An account that has closed' }}, <x-ui.date-time :value="$r['created_at']" /></p>
                                </li>
                            @endforeach
                        </ul>

                        <div class="flex flex-wrap items-start gap-3">
                            @if ($group['target'] === 'replay' && $listed)
                                <x-moderation.confirm label="Remove the replay" :name="$title">
                                    <p>It leaves the hub, and every mirror deletes its files on the next sync. The same match can never be uploaded again. Every open report on it is upheld.</p>
                                    <form method="post" action="/moderation/replays/remove" class="flex flex-col gap-3">
                                        @csrf
                                        <input type="hidden" name="game_id" value="{{ $first['replay_id'] }}">
                                        <label class="flex flex-col gap-1.5 text-sm text-neutral-300">
                                            Why it is coming down
                                            <select name="reason" required class="{{ Ui::FIELD }}">
                                                @foreach (ReplayModeration::REASONS as $code => $label)
                                                    <option value="{{ $code }}">{{ $label }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                        <div>
                                            <button type="submit" class="{{ Ui::button('destructive') }}">Yes, remove it</button>
                                        </div>
                                    </form>
                                </x-moderation.confirm>
                            @elseif ($group['target'] === 'skin' && ($skin['listed'] ?? false))
                                <x-moderation.confirm label="Remove the listing" :name="$title">
                                    <p>It leaves the gallery, its page stops answering for everyone but moderators, and its repo cannot be added again. Every open report on it is upheld. Copies players have installed stay. You can restore it.</p>
                                    <form method="post" action="/moderation/skins/remove">
                                        @csrf
                                        <input type="hidden" name="skin_id" value="{{ $first['skin_id'] }}">
                                        <input type="hidden" name="from" value="queue">
                                        <button type="submit" class="{{ Ui::button('destructive') }}">Yes, remove it</button>
                                    </form>
                                </x-moderation.confirm>
                            @elseif ($group['target'] === 'map')
                                <form method="post" action="/moderation/reports">
                                    @csrf
                                    @foreach ($ids as $id)<input type="hidden" name="report_id[]" value="{{ $id }}">@endforeach
                                    <input type="hidden" name="title" value="{{ $title }}">
                                    <input type="hidden" name="outcome" value="upheld">
                                    <button type="submit" title="The report was right. The reporter earns points." class="{{ Ui::button('ghost') }}">Uphold</button>
                                </form>
                            @elseif ($group['target'] === 'item' && $item && ! $withdrawn)
                                <x-moderation.confirm label="Withdraw it" :name="$title">
                                    <p>It leaves the gallery and every list it is on, and its author loses the points for it. You can undo this straight after. Later, a moderator can put it back from the item's page if a report was upheld.</p>
                                    <form method="post" action="/moderation/reports">
                                        @csrf
                                        @foreach ($ids as $id)<input type="hidden" name="report_id[]" value="{{ $id }}">@endforeach
                                        <input type="hidden" name="item_id" value="{{ $item['id'] }}">
                                        <input type="hidden" name="title" value="{{ $title }}">
                                        <input type="hidden" name="withdraw" value="true">
                                        <button type="submit" class="{{ Ui::button('destructive') }}">Yes, withdraw it</button>
                                    </form>
                                </x-moderation.confirm>
                            @endif
                            <form method="post" action="/moderation/reports">
                                @csrf
                                @foreach ($ids as $id)<input type="hidden" name="report_id[]" value="{{ $id }}">@endforeach
                                @if ($item)<input type="hidden" name="item_id" value="{{ $item['id'] }}">@endif
                                <input type="hidden" name="title" value="{{ $title }}">
                                <input type="hidden" name="outcome" value="dismissed">
                                <button type="submit" title="Nothing needs doing. You can undo this straight after." class="{{ Ui::button('quiet') }}">Dismiss{{ count($ids) > 1 ? ' all '.count($ids) : '' }}<span class="sr-only"> reports on {{ $title }}</span></button>
                            </form>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif

        <section class="flex flex-col gap-3 border-t border-neutral-900 pt-6" aria-labelledby="mod-featured">
            <h2 id="mod-featured" class="{{ Ui::SECTION_LABEL }}">Featured</h2>
            <p class="text-sm text-neutral-400">A featured item sits above the rest of the gallery, whatever the reader has sorted or filtered by. Feature one from its own page.</p>
            @if (session('featureState'))
                <p role="{{ session('featureState')['ok'] ? 'status' : 'alert' }}" class="w-full text-sm {{ session('featureState')['ok'] ? 'text-neutral-300' : 'text-red-400' }}">{{ session('featureState')['message'] }}</p>
            @endif
            @if ($featured !== [])
                <ul class="flex flex-col gap-1.5">
                    @foreach ($featured as $row)
                        <li class="flex items-center justify-between gap-3 text-sm">
                            <a href="/item/{{ $row['id'] }}" class="min-w-0 break-words text-neutral-300 underline-offset-4 hover:underline active:underline">{{ $row['title'] }}</a>
                            {{-- The item page's own feature action, which says how it went. --}}
                            <form method="post" action="/item/{{ $row['id'] }}/feature" class="flex flex-col gap-1.5">
                                @csrf
                                <input type="hidden" name="id" value="{{ $row['id'] }}">
                                <input type="hidden" name="featured" value="false">
                                <button type="submit" class="{{ Ui::button('quiet', 'sm') }}">Unfeature<span class="sr-only"> {{ $row['title'] }}</span></button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="text-sm text-neutral-400">Nothing is featured right now.</p>
            @endif
        </section>
    </div>
</main>
@endsection
