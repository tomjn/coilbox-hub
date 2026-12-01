@extends('layouts.app')

@use('App\Domain\Games\GameArt')
@use('App\Domain\Games\GameEdits')
@use('App\Domain\Games\ImageUpload')
@use('App\Domain\Games\Milestones')
@use('App\Supabase\Local\GameStore')
@use('App\Support\Ui')

{{-- app/games/[shortname]/edit/page.tsx. One form per kind of write, so a
     failed upload never takes the description with it. Every form is a plain
     post, and its answer comes back to its own section's anchor, shown under
     the section heading. The two ordered lists and the picture uploads need
     the script below: the lists are reordered in the browser, and a picture
     is shrunk or converted there before it is sent. --}}
@php
    $base = '/games/'.$shortname.'/edit';
    $label = 'text-sm font-medium text-neutral-200';
    $hint = 'text-sm text-neutral-400';
    $heading = 'text-lg font-semibold tracking-tight text-neutral-100';
    $section = 'flex scroll-mt-6 flex-col gap-4 border-t border-neutral-800 pt-8';
    $links = old('label') !== null
        ? array_map(fn ($l, $u) => ['label' => (string) $l, 'url' => (string) $u], (array) old('label'), (array) old('url'))
        : $page['links'];
    // A refused save keeps the list as it was sent, as useActionState did.
    $downloads = old('downloads', json_encode(array_map(fn ($d) => [
        'kind' => $d['kind'], 'value' => $d['value'], 'asset' => $d['asset'] ?? '', 'filename' => $d['filename'] ?? '',
    ], $page['downloads'])));
    $factions = old('factions', json_encode($page['conquest_factions']));
    // What each picture is for and the shape its preview is drawn in.
    $pictures = [
        'logo' => ['help' => 'Square. Shown beside the game\'s name.', 'width' => 'w-24', 'shape' => 'aspect-square'],
        'banner' => ['help' => 'Wide. Shown across the top of the game\'s page.', 'width' => 'w-full max-w-md', 'shape' => 'aspect-[4/1]'],
        'card' => ['help' => '16:9. Shown above the name on the games list, and on the game\'s card in a lobby.', 'width' => 'w-full max-w-xs', 'shape' => 'aspect-video'],
    ];
    $offerCount = count($offers);
    $showFactionText = GameStore::local() && $page['factions'] !== [];
    $sections = array_filter([
        'details' => 'Details',
        'pictures' => 'Pictures',
        'downloads' => 'Downloads',
        'factions' => 'Conquest factions',
        'faction-descriptions' => $showFactionText ? 'Faction descriptions' : null,
        'milestones' => 'Milestones',
        'visibility' => 'Visibility',
    ]);
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="{{ Ui::PAGE_FORM }} flex-1 py-10">
    <x-ui.page-header :title="'Edit '.$gameTitle" :crumbs="[['label' => 'Games', 'href' => '/games'], ['label' => $gameTitle, 'href' => '/games/'.$shortname], ['label' => 'Edit']]">
        Each section saves on its own. What you write here shows instead of what the hub read from the game&apos;s files.
    </x-ui.page-header>

    <nav aria-label="Sections of this page" class="mt-6">
        <ul class="flex flex-wrap gap-x-4 gap-y-2 text-sm">
            @foreach ($sections as $id => $name)
                <li><a href="#{{ $id }}" class="{{ Ui::LINK }}">{{ $name }}</a></li>
            @endforeach
        </ul>
    </nav>

    <div class="mt-8 flex flex-col gap-10">
        <section id="details" aria-labelledby="details-heading" class="{{ $section }}">
            <h2 id="details-heading" class="{{ $heading }}">Details</h2>
            <x-games.form-answer form="details" />
            <form method="post" action="{{ $base }}/details" class="flex flex-col gap-5">
                @csrf
                <input type="hidden" name="_form" value="details">
                <div class="flex flex-col gap-1.5">
                    <label for="display_name" class="{{ $label }}">Display name</label>
                    <p id="display_name-help" class="{{ $hint }}">Leave blank to use {{ $page['shortname'] }}.</p>
                    <input id="display_name" name="display_name" value="{{ old('display_name', $page['display_name'] ?? '') }}" maxlength="256" autocomplete="off" aria-describedby="display_name-help" class="{{ Ui::FIELD }}">
                </div>
                <div class="flex flex-col gap-1.5">
                    <label for="description" class="{{ $label }}">Description</label>
                    <p id="description-help" class="{{ $hint }}">Leave a blank line to start a new paragraph. Use **two asterisks** for bold and *one asterisk* for italic. Links, headings and HTML show as plain text.</p>
                    <textarea id="description" name="description" maxlength="4000" rows="6" aria-describedby="description-help" class="{{ Ui::FIELD }}">{{ old('description', $page['description'] ?? '') }}</textarea>
                </div>
                <fieldset class="flex flex-col gap-2">
                    <legend class="{{ $label }}">Links</legend>
                    <p id="links-help" class="{{ $hint }}">Up to five, such as a forum, a wiki or a Discord invite. A link needs both a label and an address.</p>
                    <div aria-hidden="true" class="mt-1 flex gap-2 text-sm text-neutral-400">
                        <span class="w-28 shrink-0 sm:w-40">Label</span>
                        <span>Address</span>
                    </div>
                    @foreach ([0, 1, 2, 3, 4] as $row)
                        <div class="flex gap-2">
                            {{-- The widths sit on wrappers because every field carries w-full. --}}
                            <div class="w-28 shrink-0 sm:w-40">
                                <input name="label[]" placeholder="Forum" value="{{ $links[$row]['label'] ?? '' }}" aria-label="Link {{ $row + 1 }} label" aria-describedby="links-help" autocomplete="off" class="{{ Ui::FIELD }}">
                            </div>
                            <div class="min-w-0 flex-1">
                                <input name="url[]" placeholder="https://" type="url" inputmode="url" value="{{ $links[$row]['url'] ?? '' }}" aria-label="Link {{ $row + 1 }} address" autocomplete="off" class="{{ Ui::FIELD }}">
                            </div>
                        </div>
                    @endforeach
                </fieldset>
                <button type="submit" class="{{ Ui::button('primary', 'base', 'self-start') }}">Save details</button>
            </form>
        </section>

        <section id="pictures" aria-labelledby="pictures-heading" class="{{ $section }}">
            <h2 id="pictures-heading" class="{{ $heading }}">Pictures</h2>
            <p class="{{ $hint }}">PNG, WebP or JPEG. If a picture is too big, your browser shrinks it before sending, and a JPEG is converted.</p>
            @foreach ($pictures as $kind => $picture)
                @php
                    $lower = ImageUpload::LOWER_LABELS[$kind];
                    $current = GameArt::fromRow($page, $kind);
                @endphp
                <div id="picture-{{ $kind }}" class="{{ Ui::CARD }} flex scroll-mt-6 flex-col gap-4" data-picture>
                    <div class="flex flex-col gap-1">
                        <h3 class="font-medium text-neutral-100">{{ ImageUpload::LABELS[$kind] }}</h3>
                        <p class="{{ $hint }}">{{ $picture['help'] }}</p>
                    </div>
                    <x-games.form-answer :form="'image-'.$kind" />
                    <x-games.form-answer :form="'remove-'.$kind" />
                    <div class="flex flex-wrap items-start gap-4">
                        <figure class="{{ $picture['width'] }} flex flex-col gap-1.5">
                            <div class="{{ $picture['shape'] }} w-full flex items-center justify-center overflow-hidden rounded-md border border-neutral-800 bg-black">
                                @if ($current)
                                    <img src="{{ $current }}" alt="Current {{ $lower }}" class="size-full object-contain">
                                @else
                                    <span class="p-2 text-center text-sm text-neutral-400">No {{ $lower }} yet</span>
                                @endif
                            </div>
                            <figcaption class="text-sm text-neutral-400">Now</figcaption>
                        </figure>
                        {{-- Filled in by the script with the file chosen, before it is sent. --}}
                        <figure class="{{ $picture['width'] }} hidden flex-col gap-1.5" data-preview>
                            <div class="{{ $picture['shape'] }} w-full flex items-center justify-center overflow-hidden rounded-md border border-neutral-600 bg-black">
                                <img alt="Chosen {{ $lower }}, not uploaded yet" class="size-full object-contain">
                            </div>
                            <figcaption class="text-sm text-neutral-400">Chosen, not uploaded yet</figcaption>
                        </figure>
                    </div>
                    {{-- The script shrinks or converts a picture before it is sent and
                         writes what it did into `note`. --}}
                    <form method="post" action="{{ $base }}/image" enctype="multipart/form-data" class="flex flex-col gap-3" data-game-image>
                        @csrf
                        <input type="hidden" name="_form" value="image-{{ $kind }}">
                        <input type="hidden" name="kind" value="{{ $kind }}">
                        <input type="hidden" name="note" value="">
                        <label for="image-{{ $kind }}" class="{{ $label }}">{{ $current ? 'Choose a new '.$lower : 'Choose a '.$lower }}</label>
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                            <input id="image-{{ $kind }}" type="file" name="image" accept="image/png,image/webp,image/jpeg" required class="{{ Ui::FILE }}">
                            <button type="submit" class="{{ Ui::button('ghost', 'base', 'self-start sm:self-auto') }}" data-label="Upload {{ $lower }}">Upload {{ $lower }}</button>
                        </div>
                        <p role="alert" class="hidden text-sm text-red-400" data-refusal></p>
                    </form>
                    @if ($current !== null || $page[$kind.'_path'] !== null)
                        <details>
                            <summary class="{{ Ui::button('quiet', 'sm', 'w-fit cursor-pointer list-none [&::-webkit-details-marker]:hidden') }}">Remove {{ $lower }}</summary>
                            <form method="post" action="{{ $base }}/image/remove" class="mt-3 flex flex-col gap-3 rounded-md border border-red-900/60 p-4">
                                @csrf
                                <input type="hidden" name="_form" value="remove-{{ $kind }}">
                                <input type="hidden" name="kind" value="{{ $kind }}">
                                <p class="text-sm text-neutral-300">The game page, the games list and link previews stop showing this {{ $lower }} straight away. To show one again, upload a picture.</p>
                                <button type="submit" class="{{ Ui::button('destructive', 'base', 'self-start') }}">Yes, remove the {{ $lower }}</button>
                            </form>
                        </details>
                    @endif
                </div>
            @endforeach
        </section>

        <section id="downloads" aria-labelledby="downloads-heading" class="{{ $section }}">
            <h2 id="downloads-heading" class="{{ $heading }}">Downloads</h2>
            <x-games.form-answer form="downloads" />
            @if ($offerCount > 0)
                <div class="flex flex-col gap-3">
                    <p class="{{ $hint }}">Coilbox has offered {{ $offerCount === 1 ? 'a place' : 'these places' }} to fetch {{ $shortname }} from. Nobody sees {{ $offerCount === 1 ? 'it' : 'them' }} until you add {{ $offerCount === 1 ? 'it' : 'them' }}, and adding puts {{ $offerCount === 1 ? 'it' : 'them' }} at the end of the list below.</p>
                    <x-games.download-offers :offers="$offers" :action="$base.'/offer'" />
                </div>
            @endif
            {{-- The rows sit outside the form and carry no names. The list travels
                 as one hidden JSON value, kept up to date by the script. --}}
            <div class="flex flex-col gap-3" data-list-editor="downloads" data-control-class="{{ Ui::FIELD }}" data-row-button-class="{{ Ui::button('quiet', 'xs') }}">
                <p class="{{ $hint }}">Every place this game can be downloaded from, best first. Coilbox tries them in order and stops at the first that works. Keep a GitHub repo with no release files below a rapid tag, not in place of it.</p>
                <div class="flex flex-col gap-2" data-rows></div>
                <noscript><p class="{{ $hint }}">Changing this list needs JavaScript.</p></noscript>
                <button type="button" data-add class="{{ Ui::button('ghost', 'sm', 'self-start') }}">Add source</button>
                <form method="post" action="{{ $base }}/downloads">
                    @csrf
                    <input type="hidden" name="_form" value="downloads">
                    <input type="hidden" name="downloads" value="{{ $downloads }}" data-payload>
                    <button type="submit" class="{{ Ui::button('ghost', 'base') }}">Save downloads</button>
                </form>
            </div>
        </section>

        <section id="factions" aria-labelledby="factions-heading" class="{{ $section }}">
            <h2 id="factions-heading" class="{{ $heading }}">Conquest factions</h2>
            <x-games.form-answer form="factions" />
            <form method="post" action="{{ $base }}/factions" class="flex flex-col gap-3" data-list-editor="factions" data-control-class="{{ Ui::FIELD }}" data-row-button-class="{{ Ui::button('quiet', 'xs') }}">
                @csrf
                <input type="hidden" name="_form" value="factions">
                <input type="hidden" name="factions" value="{{ $factions }}" data-payload>
                <p class="{{ $hint }}">In the order a conquest galaxy fills them. The first is the player&apos;s own faction and the rest are enemies. Colour is optional, as #rrggbb. In-game side is the side the faction plays as, and two factions can share one.</p>
                <div class="flex flex-col gap-3" data-rows></div>
                <noscript><p class="{{ $hint }}">Changing this list needs JavaScript.</p></noscript>
                <button type="button" data-add class="{{ Ui::button('ghost', 'sm', 'self-start') }}">Add faction</button>
                <button type="submit" class="{{ Ui::button('ghost', 'base', 'self-start') }}">Save factions</button>
            </form>
        </section>

        @if ($showFactionText)
            <section id="faction-descriptions" aria-labelledby="faction-descriptions-heading" class="{{ $section }}">
                <h2 id="faction-descriptions-heading" class="{{ $heading }}">Faction descriptions</h2>
                <p class="{{ $hint }}">The tagline is one line under the faction&apos;s name. The description shows on the faction&apos;s units page and in Coilbox. It takes Markdown, so headings, lists, links and tables work. HTML shows as plain text.</p>
                @foreach ($page['factions'] as $i => $faction)
                    @php
                        // A refused save refills only the faction it was for.
                        $mine = old('faction_key') === $faction['key'];
                    @endphp
                    <form id="faction-{{ $faction['key'] }}" method="post" action="{{ $base }}/faction-text" class="{{ Ui::CARD }} flex scroll-mt-6 flex-col gap-4">
                        @csrf
                        <input type="hidden" name="_form" value="faction-{{ $faction['key'] }}">
                        <input type="hidden" name="faction_key" value="{{ $faction['key'] }}">
                        <h3 class="font-medium text-neutral-100">{{ $faction['name'] }}</h3>
                        <x-games.form-answer :form="'faction-'.$faction['key']" />
                        <div class="flex flex-col gap-1.5">
                            <label for="faction-{{ $i }}-tagline" class="{{ $label }}">Tagline</label>
                            <input id="faction-{{ $i }}-tagline" name="faction_tagline" value="{{ $mine ? old('faction_tagline') : ($faction['tagline'] ?? '') }}" maxlength="{{ GameEdits::TAGLINE_MAX }}" autocomplete="off" class="{{ Ui::FIELD }}">
                        </div>
                        <div class="flex flex-col gap-1.5">
                            <label for="faction-{{ $i }}-description" class="{{ $label }}">Description</label>
                            <textarea id="faction-{{ $i }}-description" name="faction_description" maxlength="{{ GameEdits::FACTION_DESCRIPTION_MAX }}" rows="6" class="{{ Ui::FIELD }} font-mono text-sm">{{ $mine ? old('faction_description') : ($faction['description'] ?? '') }}</textarea>
                        </div>
                        <button type="submit" class="{{ Ui::button('ghost', 'base', 'self-start') }}">Save {{ $faction['name'] }}</button>
                    </form>
                @endforeach
            </section>
        @endif

        <section id="milestones" aria-labelledby="milestones-heading" class="{{ $section }}">
            <h2 id="milestones-heading" class="{{ $heading }}">Milestones</h2>
            <x-games.form-answer form="milestones" />
            <p class="{{ $hint }}">The hub times when players first finish these units in replays. Every game has the general milestones, worked out from the units&apos; facts. Add your own for builds that matter in this game, such as a fusion reactor. A release without the unit skips that milestone.</p>
            @if ($milestones === null)
                <p role="alert" class="rounded-md border border-red-800 bg-red-950/40 px-3 py-2 text-sm text-red-300">The milestones could not be read. Reload the page in a few minutes.</p>
            @else
                @php
                    $unitNames = array_column($milestones['pickable'], 'full_name', 'unit_name');
                    $shown = fn (string $unit) => ($unitNames[$unit] ?? null) ? $unitNames[$unit].' ('.$unit.')' : $unit;
                    $inRelease = array_merge([], ...array_column($milestones['all'], 'units'));
                @endphp
                <h3 class="mt-2 font-medium text-neutral-100">General milestones{{ $milestones['release'] !== null ? ' in release '.$milestones['release'] : '' }}</h3>
                @php($general = array_values(array_filter($milestones['all'], fn ($m) => ! str_starts_with($m['key'], Milestones::UNIT_KEY))))
                @if ($general === [])
                    <p class="{{ $hint }}">The hub has no units for this game yet, so there are none.</p>
                @else
                    <ul class="flex flex-col divide-y divide-neutral-800 border-y border-neutral-800 text-sm">
                        @foreach ($general as $milestone)
                            <li class="py-2">
                                <details>
                                    <summary class="cursor-pointer text-neutral-200">{{ $milestone['label'] }} <span class="text-neutral-400">({{ count($milestone['units']) }} {{ count($milestone['units']) === 1 ? 'unit' : 'units' }})</span></summary>
                                    <p class="mt-2 text-neutral-400">{{ implode(', ', array_map($shown, $milestone['units'])) }}</p>
                                </details>
                            </li>
                        @endforeach
                    </ul>
                @endif

                <h3 class="mt-2 font-medium text-neutral-100">Your milestones</h3>
                @if ($milestones['chosen'] === [])
                    <p class="{{ $hint }}">None yet.</p>
                @else
                    <ul class="flex flex-col divide-y divide-neutral-800 border-y border-neutral-800 text-sm">
                        @foreach ($milestones['chosen'] as $i => $pick)
                            <li class="flex flex-wrap items-end justify-between gap-3 py-3">
                                <form method="post" action="{{ $base }}/milestones/rename" class="flex flex-wrap items-end gap-3">
                                    @csrf
                                    <input type="hidden" name="_form" value="milestones">
                                    <input type="hidden" name="unit_name" value="{{ $pick['unit_name'] }}">
                                    <div class="flex flex-col gap-1.5">
                                        <label for="milestone-{{ $i }}-label" class="{{ $label }}">Label for {{ $shown($pick['unit_name']) }}</label>
                                        <input id="milestone-{{ $i }}-label" name="milestone_label" value="{{ $pick['label'] }}" required maxlength="{{ Milestones::LABEL_MAX }}" autocomplete="off" class="{{ Ui::FIELD }}">
                                    </div>
                                    <button type="submit" class="{{ Ui::button('ghost', 'sm') }}">Rename</button>
                                </form>
                                <form method="post" action="{{ $base }}/milestones/remove">
                                    @csrf
                                    <input type="hidden" name="_form" value="milestones">
                                    <input type="hidden" name="unit_name" value="{{ $pick['unit_name'] }}">
                                    <button type="submit" class="{{ Ui::button('quiet', 'sm') }}">Remove {{ $pick['label'] }}</button>
                                </form>
                                @if (! in_array($pick['unit_name'], $inRelease, true))
                                    <p class="w-full {{ $hint }}">Not in release {{ $milestones['release'] ?? 'the current catalogue' }}, so it is skipped there.</p>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($milestones['pickable'] !== [])
                    <form method="post" action="{{ $base }}/milestones/add" class="flex flex-wrap items-end gap-3">
                        @csrf
                        <input type="hidden" name="_form" value="milestones">
                        <div class="flex flex-col gap-1.5">
                            <label for="milestone-unit" class="{{ $label }}">Unit</label>
                            <select id="milestone-unit" name="unit_name" required class="{{ Ui::FIELD }}">
                                <option value="">Pick a unit</option>
                                @foreach ($milestones['pickable'] as $unit)
                                    <option value="{{ $unit['unit_name'] }}" @selected(old('unit_name') === $unit['unit_name'])>{{ $shown($unit['unit_name']) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="flex flex-col gap-1.5">
                            <label for="milestone-label" class="{{ $label }}">Label</label>
                            <input id="milestone-label" name="milestone_label" value="{{ old('milestone_label') }}" required maxlength="{{ Milestones::LABEL_MAX }}" placeholder="Fusion" autocomplete="off" class="{{ Ui::FIELD }}">
                        </div>
                        <button type="submit" class="{{ Ui::button('ghost', 'base') }}">Add milestone</button>
                    </form>
                @endif
            @endif
        </section>

        <section id="visibility" aria-labelledby="visibility-heading" class="{{ $section }}">
            <h2 id="visibility-heading" class="{{ $heading }}">Visibility</h2>
            @if ($flash)
                <p role="status" class="rounded-md border border-neutral-700 bg-neutral-900 px-3 py-2 text-sm text-neutral-200">{{ $flash }}</p>
            @endif
            <p class="text-sm text-neutral-200">{{ $page['hidden_at'] ? 'This game is hidden. Only you and moderators can see it.' : 'This game is visible to everyone.' }}</p>
            <p class="{{ $hint }}">Hiding takes the game off the hub for everybody but its owner and moderators. Coilbox keeps sending facts about it, and showing it again brings everything back.</p>
            <x-moderation.toggle-form :action="$base.'/visibility'" :fields="['shortname' => $shortname, 'hidden' => $page['hidden_at'] ? 'false' : 'true']" :label="$page['hidden_at'] ? 'Show this game' : 'Hide this game'" form-class="flex flex-col items-start gap-1.5" :button-class="Ui::button('ghost', 'base')" />
            @if ($versions !== [])
                <h3 class="mt-2 font-medium text-neutral-100">Releases</h3>
                <p class="{{ $hint }}">Newest first.</p>
                <ul class="flex flex-col divide-y divide-neutral-800 border-y border-neutral-800 text-sm">
                    @foreach ($versions as $row)
                        <li class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 py-2">
                            <span class="flex items-center gap-2">
                                <span class="font-mono text-neutral-200">{{ $row['version'] }}</span>
                                @if ($row['hidden_at'])
                                    <span class="rounded border border-neutral-700 px-1.5 text-sm text-neutral-400">Hidden</span>
                                @endif
                            </span>
                            <x-moderation.toggle-form :action="$base.'/version-visibility'" :fields="['shortname' => $shortname, 'version' => $row['version'], 'hidden' => $row['hidden_at'] ? 'false' : 'true']" :label="$row['hidden_at'] ? 'Show release '.$row['version'] : 'Hide release '.$row['version']" form-class="flex flex-col items-end gap-1.5" :button-class="Ui::button('quiet', 'sm')" />
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>
</main>
@vite('resources/js/games/edit.ts')
@endsection
