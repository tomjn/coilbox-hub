<?php

namespace App\Domain\Replays;

use App\Data\Data;
use App\Data\DataException;
use App\Domain\Games\Cached;
use App\Domain\Games\IconTypes;
use App\Domain\Replays\Stream\ChatMessage;
use App\Domain\Replays\Stream\Event;
use App\Domain\Replays\Stream\Stream;
use App\Support\HubCache;
use Illuminate\Support\Facades\DB;

/**
 * One listed replay's page (#667), laid out like Coilbox's replay page
 * (`src/content/pages/ReplayDetailPage.tsx`), so a player finds the same
 * things in the same places in both. Everything here is what the check
 * confirmed from the file.
 */
final class ReplayPage
{
    /** The panel's tabs, by the `tab` query value Coilbox uses too. */
    public const TABS = ['summary' => 'Summary', 'economy' => 'Economy', 'builds' => 'Build orders', 'armies' => 'Armies', 'battles' => 'Battles', 'units' => 'Units', 'events' => 'Events and chat'];

    /** What the event list can be narrowed to. */
    public const SHOW = ['all' => 'All', 'chat' => 'Chat', 'players' => 'Players'];

    /** The roster's figures after APM, in Coilbox's order: column => label. */
    public const ROSTER = [
        'metal_produced' => 'Metal produced', 'energy_produced' => 'Energy produced', 'damage_dealt' => 'Damage dealt',
        'damage_received' => 'Damage received', 'units_produced' => 'Units built', 'units_died' => 'Units lost', 'units_killed' => 'Units killed',
    ];

    /** The charts drawn when a replay holds a history: column => label. */
    public const CHARTS = [
        'metal_produced' => 'Metal produced', 'energy_produced' => 'Energy produced', 'damage_dealt' => 'Damage dealt',
        'damage_received' => 'Damage received', 'units_produced' => 'Units built', 'units_killed' => 'Units killed',
    ];

    /** Beyond All Reason's recorded awards, titled as Coilbox titles its own. */
    public const AWARDS = [
        'econDestroyed' => 'Most enemy economy destroyed',
        'fightingUnitsDestroyed' => 'Most enemy fighting units destroyed',
        'resourceEfficiency' => 'Most efficient',
        'cow' => 'Won every award',
        'mostResourcesProduced' => 'Most resources produced',
        'mostDamageTaken' => 'Most damage taken',
        'sleep' => 'Longest time without a kill',
    ];

    /** `ReplayAwards`' titles for awards worked out from an analysis. */
    public const ANALYSED_AWARDS = [
        'economyKilled' => 'Most enemy economy destroyed',
        'fightingKilled' => 'Most enemy fighting units destroyed',
        'efficiency' => 'Most efficient',
        'produced' => 'Most metal produced',
        'damageTaken' => 'Most damage taken',
        'noKill' => 'Longest time without a kill',
        'everything' => 'Won every award',
    ];

    /**
     * The map card's heat layers, in Coilbox's layer order, with the ramp
     * and legend of each (`deathLegend` and `damageLegend`).
     */
    public const HEAT_LAYERS = [
        'orders' => ['label' => 'Order density', 'title' => 'Where orders were aimed', 'ramp' => HeatPicture::RAMP,
            'one' => '%s order within %s elmos of one spot', 'many' => '%s orders within %s elmos of one spot'],
        'deaths' => ['label' => 'Deaths', 'title' => 'Where units died', 'ramp' => HeatPicture::DEATHS_RAMP,
            'one' => '%s death within %s elmos of one spot', 'many' => '%s deaths within %s elmos of one spot'],
        'damage' => ['label' => 'Damage dealt', 'title' => 'Where damage landed', 'ramp' => HeatPicture::DEATHS_RAMP,
            'one' => '%s damage landed within %s elmos of one spot', 'many' => '%s damage landed within %s elmos of one spot'],
    ];

    private const FRAMES_PER_SECOND = 30;

    /** `CHART_PALETTE` in Coilbox's `src/lib/chartPalette.ts`. */
    private const PALETTE = ['#b979c5', '#27a902', '#1c58fc', '#9a5835', '#067396', '#cf027e', '#4296fb', '#fa5e75'];

    /** A game id as the hub keeps it. */
    public static function isGameId(string $value): bool
    {
        return preg_match('/^[0-9a-f]{32}$/', $value) === 1;
    }

    /**
     * The page, or null when no listed replay has this game id. A replay being
     * checked, refused or removed has no page.
     *
     * @return array<string, mixed>|null
     */
    public static function load(string $gameId): ?array
    {
        if (! self::isGameId($gameId)) {
            return null;
        }
        $row = DB::table('replay')->where('game_id', $gameId)->where('state', 'listed')->first();
        if ($row === null) {
            return null;
        }
        $winners = json_decode((string) $row->winners, true) ?: [];
        $teams = self::coloured(DB::table('replay_team')->where('game_id', $gameId)->orderBy('team')->get()->keyBy('team'));
        $seats = DB::table('replay_player')->where('game_id', $gameId)
            ->orderBy('ally_team')->orderBy('team')->orderByDesc('kind')->orderBy('number')->get();
        $summary = json_decode((string) $row->summary, true);
        $units = self::units($row->game, is_array($summary) ? ($summary['units'] ?? []) : []);
        $factions = ReplayList::unitNames([$row], $seats->pluck('faction')->filter()->unique()->values()->all())[$row->game] ?? [];
        $logos = RecordedFactions::logos($seats->pluck('faction')->filter()->unique()->map(fn ($f) => [(string) $row->game, (string) $f])->values()->all());

        $players = $seats->where('kind', '!=', 'spectator');
        $byTeam = [];
        foreach ($players as $seat) {
            if ($seat->team !== null) {
                $byTeam[(int) $seat->team][] = $seat->kind === 'ai' ? $seat->name.' (AI)' : $seat->name;
            }
        }
        $teamName = fn (?int $team) => $team !== null && isset($byTeam[$team]) ? self::andList($byTeam[$team]) : 'Team '.(($team ?? -1) + 1);
        $map = ReplayList::maps([(string) $row->map])[$row->map] ?? null;
        $facts = self::facts($gameId);
        $shortname = DB::table('game')->whereNull('hidden_at')->where('display_name', $row->game)->value('shortname');
        $tracks = array_values(array_filter(Tracks::listed($gameId), fn ($t) => $t['url'] !== null));
        $recorded = self::awards(json_decode((string) $row->extra, true)['bar.awards'] ?? [], $teamName);
        $analysed = $recorded === [] && $facts !== null ? self::analysedAwards($facts['awards']['awards'], $teamName) : [];

        $page = [
            'game_id' => $gameId,
            'game' => $row->game,
            'game_version' => $row->game_version,
            // A replay names its game as the catalogue does. A hidden game has no page to link to.
            'game_shortname' => $shortname,
            'map' => $row->map,
            'map_title' => $map['title'] ?? $row->map,
            'map_slug' => $map['slug'] ?? null,
            'engine' => $row->engine,
            'started_at' => str_replace(' ', 'T', substr((string) $row->started_at, 0, 19)).'Z',
            'duration' => (int) $row->duration,
            'size' => (int) $row->size,
            'result' => self::result($winners),
            'sides' => self::sides($players, $teams, $winners, $factions, (int) $row->duration, Players::links([$gameId])[$gameId] ?? [], (string) $row->game, $logos),
            'spectators' => $seats->where('kind', 'spectator')->pluck('name')->all(),
            'tiles' => self::tiles($teams, $players, (int) $row->duration, self::result($winners)),
            // Awards the game recorded win over ones worked out from an analysis, and the two are never mixed (`pickAwards`).
            'awards' => $recorded !== [] ? $recorded : $analysed,
            'awards_source' => $recorded !== [] ? 'recorded' : 'analysis',
            // Enemy units destroyed that count nothing towards the kill awards worked out here.
            'awards_unpriced' => $recorded === [] && $facts !== null ? $facts['awards']['unpriced'] : 0,
            'analysis' => $facts === null ? null : self::analysis($gameId, $facts, $teams, $teamName),
            'history' => self::history($teams, $teamName),
            'builds' => self::builds($teams, $teamName),
            'units' => $units,
            'timeline' => self::timeline($gameId, json_decode((string) $row->events, true) ?: [], $seats, $teamName),
            'map_card' => self::mapCard($row, $map, $teams, $teamName, $facts) + ['track' => $tracks === [] ? null : [
                'url' => $tracks[0]['url'],
                // The page's team colours, so a unit is the colour its team is everywhere else on the page.
                'colours' => $teams->mapWithKeys(fn ($t) => [(int) $t->team => $t->colour])->filter()->all(),
                // What players drew on the map, which the units mode draws from its frame (#899).
                'drawings' => MapDrawings::forMap($gameId, $teams->mapWithKeys(fn ($t) => [(int) $t->team => $t->colour])->filter()->all()),
                // The game's unit icons, which the units mode draws each unit as (#904).
                'icons' => $shortname === null ? null : self::icons($shortname),
                // Who held each team, for the selected unit's card (#913).
                'owners' => $teams->mapWithKeys(fn ($t) => [(int) $t->team => $teamName((int) $t->team)])->all(),
                // The stats file, whose kills the card counts, or null when the hub keeps none.
                'stats' => MatchFigures::keptUrl($gameId),
            ]],
            'downloads' => [
                'replay' => self::replayUrl($row),
                'tracks' => $tracks,
            ],
        ];
        if ($page['map_card']['track'] !== null) {
            $page['map_card']['track']['units'] = self::cardUnits($page);
        }

        return $page;
    }

    /**
     * The name and build picture of each unit the match used, by unit name,
     * for the card of a unit clicked on the map (#913). A unit not listed
     * shows the name the track gives it.
     *
     * @param  array<string, mixed>  $replay  as {@see load()} gives it
     * @return array<string, array{label: string, picture: ?string}>
     */
    private static function cardUnits(array $replay): array
    {
        $names = array_values(array_filter(array_column($replay['units'], 'name')));
        $pictures = $names === [] ? [] : self::buildpics($replay, null, $names);
        $out = [];
        foreach ($replay['units'] as $unit) {
            if ($unit['name'] !== null) {
                $out[$unit['name']] = ['label' => $unit['label'], 'picture' => $pictures[$unit['name']] ?? null];
            }
        }

        return $out;
    }

    /**
     * The game's icon types that have a picture, with their size and address,
     * and each unit's icon type, or null when no icon type has a picture or
     * the read fails. The map then draws shapes or footprints.
     *
     * @return array{types: array<string, array{size: float, url: string}>, units: object}|null
     */
    private static function icons(string $shortname): ?array
    {
        try {
            $icons = IconTypes::load(Data::anon(), $shortname);
        } catch (DataException) {
            return null;
        }
        $types = [];
        foreach ($icons['icon_types'] ?? [] as $type) {
            if ($type['picture'] !== null) {
                $types[$type['name']] = ['size' => $type['size'], 'url' => $type['picture']['url']];
            }
        }

        // Only units whose icon has a picture, to keep the page small.
        $units = array_filter((array) ($icons['units'] ?? []), fn ($type) => isset($types[$type]));

        return $types === [] ? null : ['types' => $types, 'units' => (object) $units];
    }

    /** `formatDuration`: m:ss, or h:mm:ss from an hour. */
    public static function duration(int $seconds): string
    {
        return $seconds >= 3600
            ? sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60)
            : sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    /** A frame as match time, as the event list shows it. */
    public static function time(int $frame): string
    {
        return $frame <= Stream::PREGAME ? 'Pre-game' : self::duration(intdiv($frame, self::FRAMES_PER_SECOND));
    }

    /** `formatTotal`: whole numbers with separators below 10,000, then 12.3K and 1.2M. */
    public static function total(float $value): string
    {
        $v = round($value);
        if (abs($v) < 10_000) {
            return number_format($v);
        }
        foreach ([1e12 => 'T', 1e9 => 'B', 1e6 => 'M', 1e3 => 'K'] as $size => $suffix) {
            if (abs($v) >= $size) {
                $short = round($v / $size, 1);
                // 999,950 rounds to 1000K, which Intl writes as 1M.
                if (abs($short) >= 1000 && $suffix !== 'T') {
                    continue;
                }

                return rtrim(rtrim(number_format($short, 1, '.', ''), '0'), '.').$suffix;
            }
        }

        return number_format($v);
    }

    /**
     * Each team's colour: the start script's, or Coilbox's chart palette by
     * team order when the script gives none or gives every team the same one
     * (`colorSeries`), so teams can be told apart.
     */
    private static function coloured($teams)
    {
        $useGame = $teams->every(fn ($t) => $t->colour !== null) && ($teams->count() === 1 || $teams->pluck('colour')->unique()->count() > 1);
        $slot = 0;
        foreach ($teams as $team) {
            if (! $useGame) {
                $team->colour = self::PALETTE[$slot % count(self::PALETTE)];
            }
            $slot++;
        }

        return $teams;
    }

    /** `teamResultLabel`. */
    private static function result(array $winners): string
    {
        sort($winners);

        return $winners === [] ? 'Nobody won' : self::andList(array_map(fn ($a) => 'Team '.($a + 1), $winners), ', ').' won';
    }

    /** @param list<string> $names */
    private static function andList(array $names, ?string $glue = null): string
    {
        if ($glue !== null || count($names) < 2) {
            return implode($glue ?? '', $names);
        }

        return implode(', ', array_slice($names, 0, -1)).' and '.$names[array_key_last($names)];
    }

    /**
     * The roster: one side per ally team, each seat with its team's figures.
     *
     * @param  array<int, string>  $pages  player pages by seat number
     * @return list<array<string, mixed>>
     */
    private static function sides($players, $teams, array $winners, array $factions, int $duration, array $pages, string $game, array $logos): array
    {
        $sides = [];
        foreach ($players as $seat) {
            $ally = $seat->ally_team === null ? null : (int) $seat->ally_team;
            $key = $ally ?? -1;
            $sides[$key] ??= ['label' => $ally === null ? 'Unassigned' : 'Team '.($ally + 1), 'won' => in_array($ally, $winners, true), 'seats' => []];
            $team = $seat->team === null ? null : ($teams[(int) $seat->team] ?? null);
            $figures = [];
            foreach (array_keys(self::ROSTER) as $column) {
                $figures[$column] = $team?->{$column} === null ? null : (float) $team->{$column};
            }
            $sides[$key]['seats'][] = [
                'name' => $seat->name,
                'ai' => $seat->kind === 'ai',
                'href' => $seat->kind === 'ai' ? null : ReplayList::playerHref($seat->name, $pages[(int) $seat->number] ?? null),
                'colour' => $team?->colour,
                // A start unit the catalogue gives no faction reads better by the name the game shows for it.
                'faction' => $factions[$seat->faction ?? ''] ?? ($seat->faction ?: null),
                'logo' => RecordedFactions::logo($logos, $game, $seat->faction),
                'won' => (bool) $seat->won,
                // Coilbox's `apm`: commands a minute over the match.
                'apm' => $seat->commands === null || $duration <= 0 ? null : (int) round($seat->commands * 60 / $duration),
                'figures' => $figures,
            ];
        }
        ksort($sides);

        return array_values($sides);
    }

    /**
     * `MatchStatsSection`'s headline tiles. The damage and units tiles need the
     * teams' final totals.
     *
     * @return list<array{label: string, icon: string, value: string, sub: ?string}>
     */
    private static function tiles($teams, $players, int $duration, string $result): array
    {
        $bots = $players->where('kind', 'ai')->count();
        $tiles = [
            ['label' => 'Duration', 'icon' => 'clock', 'value' => self::duration($duration), 'sub' => null],
            ['label' => 'Result', 'icon' => 'trophy', 'value' => $result, 'sub' => null],
            ['label' => 'Players', 'icon' => 'users', 'value' => (string) $players->count(), 'sub' => $bots === 0 ? null : ($bots === 1 ? '1 of them bots' : $bots.' of them bots')],
        ];
        $measured = $teams->filter(fn ($t) => $t->damage_dealt !== null);
        if ($measured->isNotEmpty()) {
            $across = $measured->count() === 1 ? 'one team' : 'across '.$measured->count().' teams';
            $tiles[] = ['label' => 'Damage dealt', 'icon' => 'swords', 'value' => self::total($measured->sum(fn ($t) => (float) $t->damage_dealt)), 'sub' => $across];
            $tiles[] = ['label' => 'Units built', 'icon' => 'factory', 'value' => self::total($measured->sum(fn ($t) => (float) $t->units_produced)), 'sub' => $across];
        }

        return $tiles;
    }

    /**
     * Beyond All Reason's recorded awards, places in the order the game gave
     * them. An award nobody won is left out.
     *
     * @return list<array{title: string, places: list<array{place: int, team: string, value: ?string}>}>
     */
    private static function awards(array $recorded, callable $teamName): array
    {
        $out = [];
        foreach ($recorded as $award) {
            if (($award['team'] ?? null) === null) {
                continue;
            }
            $name = (string) $award['name'];
            $out[$name] ??= ['title' => self::AWARDS[$name] ?? $name, 'places' => []];
            $value = $award['value'];
            $out[$name]['places'][] = [
                'place' => count($out[$name]['places']) + 1,
                'team' => $teamName((int) $award['team']),
                'value' => $value === null || $name === 'cow' ? null : ($name === 'resourceEfficiency' ? number_format((float) $value, 2) : self::total((float) $value)),
            ];
        }

        return array_values($out);
    }

    /**
     * Each team's statistics over time for the Economy tab, or null when the
     * replay holds only final totals.
     *
     * @return array{frames: int, teams: list<array{team: int, name: string, colour: ?string, series: array<string, list<array{0: int, 1: float}>>}>}|null
     */
    private static function history($teams, callable $teamName): ?array
    {
        $out = [];
        $last = 0;
        foreach ($teams as $team) {
            $history = json_decode((string) $team->history, true);
            if (! is_array($history)) {
                continue;
            }
            $series = [];
            foreach (array_keys(self::CHARTS) as $column) {
                $series[$column] = array_map(null, $history['frame'], $history[$column]);
            }
            $last = max($last, (int) end($history['frame']));
            $out[] = ['team' => (int) $team->team, 'name' => $teamName((int) $team->team), 'colour' => $team->colour, 'series' => $series];
        }

        return $out === [] ? null : ['frames' => $last, 'teams' => $out];
    }

    /**
     * The summary's units by unit def id, each with the name to show and its
     * cost. A unit with neither cost is not priced.
     *
     * @return array<int, array{label: string, name: ?string, metal: float, energy: float, priced: bool, category: ?string}>
     */
    private static function units(?string $game, array $units): array
    {
        $names = array_values(array_filter(array_map(fn ($u) => $u['name'] ?? null, $units)));
        $full = $game === null ? [] : (ReplayList::unitNames([(object) ['game' => $game]], $names)[$game] ?? []);
        $out = [];
        foreach ($units as $u) {
            $metal = (float) ($u['metal'] ?? 0);
            $energy = (float) ($u['energy'] ?? 0);
            $out[(int) $u['unit_def_id']] = [
                'label' => $u['display_name'] ?? $full[$u['name']] ?? $u['name'],
                'name' => $u['name'] ?? null,
                'metal' => $metal, 'energy' => $energy, 'priced' => $metal > 0 || $energy > 0,
                'category' => $u['category'] ?? null,
            ];
        }

        return $out;
    }

    /**
     * Each team's build orders, as given. Teams come by side, as the roster
     * lists them. A team that ordered nothing is here too, since an analysis
     * can still say what it finished.
     *
     * @return list<array{team: int, side: ?int, name: string, colour: ?string, orders: list<array{frame: int, unit_def_id: int}>}>
     */
    private static function builds($teams, callable $teamName): array
    {
        $out = [];
        foreach ($teams->sortBy([['ally_team', 'asc'], ['team', 'asc']]) as $team) {
            $orders = json_decode((string) $team->build_orders, true) ?: [];
            $out[] = ['team' => (int) $team->team, 'side' => $team->ally_team === null ? null : (int) $team->ally_team, 'name' => $teamName((int) $team->team), 'colour' => $team->colour, 'orders' => $orders];
        }

        return $out;
    }

    /**
     * Each team's first finished buildings and units from the replay's
     * analysis (#804), named as the build orders name them, or null when the
     * replay has no ready times. `seconds` is match time.
     *
     * @param  array<string, mixed>  $replay  as {@see load()} gives it
     * @return array<int, list<array{seconds: int, name: string, label: string, milestones: list<string>}>>|null
     */
    public static function ready(array $replay): ?array
    {
        $openers = MilestoneTimes::openers($replay['game_id']);
        if ($openers === null) {
            return null;
        }
        $labels = array_column($replay['units'], 'label', 'name');

        return array_map(fn ($team) => array_map(fn ($e) => [
            'seconds' => $e['seconds'], 'name' => $e['unit'], 'label' => $labels[$e['unit']] ?? $e['unit'], 'milestones' => $e['milestones'],
        ], $team), $openers);
    }

    /**
     * The buildpic address for each unit in the build orders and ready times,
     * by unit name, from the game's catalogue. A unit with no buildpic is left
     * out, and so is every unit when the game has no page.
     *
     * @param  array<string, mixed>  $replay  as {@see load()} gives it
     * @param  array<int, list<array{name: string}>>|null  $ready  as {@see ready()} gives it
     * @param  list<string>  $more  other unit names to look up, such as the stats file's unit types
     * @return array<string, string>
     */
    public static function buildpics(array $replay, ?array $ready = null, array $more = []): array
    {
        if ($replay['game_shortname'] === null) {
            return [];
        }
        $ids = [];
        foreach ($replay['builds'] as $build) {
            foreach ($build['orders'] as $order) {
                $ids[(int) $order['unit_def_id']] = true;
            }
        }
        $names = array_map(fn ($id) => $replay['units'][$id]['name'] ?? null, array_keys($ids));
        foreach ($ready ?? [] as $team) {
            array_push($names, ...array_column($team, 'name'));
        }
        array_push($names, ...$more);
        $names = array_values(array_unique(array_filter($names)));
        sort($names);
        if ($names === []) {
            return [];
        }
        $urls = [];
        foreach (Cached::treeUnitPictures($replay['game_shortname'], $names) as $name => $picture) {
            if (($picture['from'] ?? 'placeholder') !== 'placeholder' && isset($picture['url'])) {
                $urls[$name] = $picture['url'];
            }
        }

        return $urls;
    }

    /**
     * The catalogue's full name of each named unit that has one, by unit
     * name. Empty when the game has no page.
     *
     * @param  array<string, mixed>  $replay  as {@see load()} gives it
     * @param  list<string>  $names
     * @return array<string, string>
     */
    public static function unitNames(array $replay, array $names): array
    {
        if ($replay['game_shortname'] === null || $names === []) {
            return [];
        }

        return ReplayList::unitNames([(object) ['game' => $replay['game']]], array_values(array_unique($names)))[$replay['game']] ?? [];
    }

    /**
     * The named units the game's catalogue has a page for, as a set by unit
     * name. Removed units keep their pages. Empty when the game has no page.
     *
     * @param  array<string, mixed>  $replay  as {@see load()} gives it
     * @param  list<string>  $names
     * @return array<string, true>
     */
    public static function catalogued(array $replay, array $names): array
    {
        if ($replay['game_shortname'] === null || $names === []) {
            return [];
        }
        $found = DB::table('game as g')->join('game_unit as u', 'u.game_id', '=', 'g.id')
            ->whereNull('g.hidden_at')->where('g.shortname', $replay['game_shortname'])
            ->whereIn('u.unit_name', array_values(array_unique($names)))->pluck('u.unit_name');

        return array_fill_keys($found->all(), true);
    }

    /**
     * Orders up to a minute of match time, folded into entries, with what they
     * cost by kind of unit (`ReplayOpeningSplit`). Null minutes is every order.
     *
     * @param  list<array{frame: int, unit_def_id: int}>  $orders
     * @param  array<int, array{label: string, name: ?string, metal: float, energy: float, priced: bool, category: ?string}>  $units
     * @return array{entries: list<array{time: string, seconds: int, label: string, name: ?string, count: int}>, metal: float, energy: float, unpriced: int, split: array<string, array{metal: float, energy: float}>}
     */
    public static function opening(array $orders, array $units, ?float $minutes): array
    {
        if ($minutes !== null) {
            $last = $minutes * 60 * self::FRAMES_PER_SECOND;
            $orders = array_values(array_filter($orders, fn ($o) => $o['frame'] <= $last));
        }
        $entries = array_map(fn ($e) => [
            // A pre-game order counts as the first second.
            'time' => self::time($e['frame']), 'seconds' => intdiv(max(0, $e['frame']), self::FRAMES_PER_SECOND),
            'label' => $units[$e['unit_def_id']]['label'] ?? 'Unit '.$e['unit_def_id'],
            'name' => $units[$e['unit_def_id']]['name'] ?? null, 'count' => $e['count'],
        ], self::folded($orders));
        $split = array_fill_keys(['economy', 'defence', 'offence', 'other', 'unclassified'], ['metal' => 0.0, 'energy' => 0.0]);
        $metal = $energy = 0.0;
        $unpriced = 0;
        foreach ($orders as $order) {
            $id = (int) $order['unit_def_id'];
            $unit = $units[$id] ?? null;
            if ($unit === null || ! $unit['priced']) {
                $unpriced++;

                continue;
            }
            $bucket = in_array($unit['category'], ['economy', 'defence', 'offence', 'unclassified'], true) ? $unit['category']
                : ($unit['category'] === null ? 'unclassified' : 'other');
            $split[$bucket]['metal'] += $unit['metal'];
            $split[$bucket]['energy'] += $unit['energy'];
            $metal += $unit['metal'];
            $energy += $unit['energy'];
        }

        return ['entries' => $entries, 'metal' => $metal, 'energy' => $energy, 'unpriced' => $unpriced, 'split' => $split];
    }

    /**
     * Each team's entries on a shared time axis (#780): one row for each
     * minute in which any team has an entry, with a cell for every team in
     * the order given, so the same minute lines up across teams. Minutes no
     * team used are left out. Entries keep their own order and exact times.
     *
     * @template T of array{seconds: int}
     *
     * @param  array<int, list<T>>  $lists  each team's entries, by team
     * @return list<array{minute: int, time: string, cells: array<int, list<T>>}>
     */
    public static function byMinute(array $lists): array
    {
        $rows = [];
        $empty = array_fill_keys(array_keys($lists), []);
        foreach ($lists as $team => $entries) {
            foreach ($entries as $entry) {
                $minute = intdiv($entry['seconds'], 60);
                $rows[$minute] ??= ['minute' => $minute, 'time' => self::duration($minute * 60), 'cells' => $empty];
                $rows[$minute]['cells'][$team][] = $entry;
            }
        }
        ksort($rows);

        return array_values($rows);
    }

    /**
     * Orders in the order given, with repeats of one unit folded into one
     * entry that starts at the first, as `collapseOrders` folds them.
     *
     * @param  list<array{frame: int, unit_def_id: int}>  $orders
     * @return list<array{frame: int, unit_def_id: int, count: int}>
     */
    public static function folded(array $orders): array
    {
        $entries = [];
        $previous = null;
        foreach ($orders as $order) {
            $id = (int) $order['unit_def_id'];
            if ($previous === $id) {
                $entries[array_key_last($entries)]['count']++;
            } else {
                $entries[] = ['frame' => (int) $order['frame'], 'unit_def_id' => $id, 'count' => 1];
            }
            $previous = $id;
        }

        return $entries;
    }

    /**
     * Events, chat and labelled map points in match order, as
     * `ReplayEventList` lists them. Chat and labels a moderator hid are left
     * out, and private messages were never kept. The
     * game over's winner is in `result`, apart from its text, so the page can
     * hide it until the visitor asks.
     *
     * @return list<array{frame: int, time: string, kind: string, text: string, result: ?string, seq: ?int, label: ?int}>
     */
    private static function timeline(string $gameId, array $events, $seats, callable $teamName): array
    {
        $names = [];
        foreach ($seats as $seat) {
            if ($seat->kind !== 'ai') {
                $names[(int) $seat->number] = $seat->name;
            }
        }
        $who = fn (int $player) => $names[$player] ?? 'Player '.$player;
        $rows = [];
        $over = false;
        foreach ($events as $i => $e) {
            // Every player's engine sends its own game over. One says it.
            if ($e['type'] === Event::GAME_OVER && $over) {
                continue;
            }
            $over = $over || $e['type'] === Event::GAME_OVER;
            $name = $who((int) $e['player']);
            $text = match ($e['type']) {
                Event::PAUSE => $name.(($e['data']['paused'] ?? true) ? ' paused the game' : ' unpaused the game'),
                Event::PLAYER_LEFT => $name.match ($e['data']['reason'] ?? null) {
                    'lost_connection' => ' lost connection', 'kicked' => ' was kicked', default => ' left',
                },
                Event::RESIGN => $name.' resigned',
                Event::GIVE_AWAY => $name.' gave units to '.$teamName((int) ($e['data']['to_team'] ?? -1)),
                Event::TEAM_DIED => $teamName((int) ($e['data']['team'] ?? -1)).' died',
                Event::GAME_OVER => 'Game over.',
                default => null,
            };
            if ($text !== null) {
                $result = $e['type'] === Event::GAME_OVER ? self::result($e['data']['winning_ally_teams'] ?? []) : null;
                $rows[] = ['frame' => (int) $e['frame'], 'order' => [0, $i], 'kind' => 'Player', 'text' => $text, 'result' => $result, 'seq' => null];
            }
        }
        $chat = DB::table('replay_chat')->where('game_id', $gameId)->whereNull('hidden_at')->orderBy('seq')->get();
        foreach ($chat as $m) {
            $to = match ($m->audience) {
                ChatMessage::ALLIES => ' to allies', ChatMessage::SPECTATORS => ' to spectators', default => '',
            };
            $rows[] = ['frame' => (int) $m->frame, 'order' => [1, (int) $m->seq], 'kind' => 'Chat', 'text' => ($m->name !== '' ? $m->name : 'Player '.$m->player).$to.': '.$m->text, 'result' => null, 'seq' => (int) $m->seq];
        }
        // A labelled point is text a player wrote, so it is listed with chat and hidden as chat is (#899).
        $labels = DB::table('replay_drawing')->where('game_id', $gameId)->where('kind', 'point')->where('label', '<>', '')
            ->whereNull('hidden_at')->orderBy('seq')->get(['seq', 'frame', 'player', 'label']);
        foreach ($labels as $d) {
            $rows[] = ['frame' => (int) $d->frame, 'order' => [2, (int) $d->seq], 'kind' => 'Label', 'text' => $who((int) $d->player).' marked the map: '.$d->label, 'result' => null, 'label' => (int) $d->seq];
        }
        usort($rows, fn ($a, $b) => [$a['frame'], $a['order']] <=> [$b['frame'], $b['order']]);

        return array_map(fn ($r) => ['frame' => $r['frame'], 'time' => self::time($r['frame']), 'kind' => $r['kind'], 'text' => $r['text'], 'result' => $r['result'], 'seq' => $r['seq'] ?? null, 'label' => $r['label'] ?? null], $rows);
    }

    /**
     * `ReplayMapCard` in its heat mode: the minimap with start boxes, start
     * positions and a heat layer. Order heat and start positions need the
     * map's size, so a map the catalogue does not publish shows the boxes
     * only. Deaths and damage come from a kept analysis, whose log gives the
     * map's size itself.
     *
     * @param  array<string, mixed>|null  $facts
     * @return array<string, mixed>
     */
    private static function mapCard(object $row, ?array $map, $teams, callable $teamName, ?array $facts): array
    {
        $boxes = [];
        $allyColours = [];
        foreach ($teams as $team) {
            if ($team->ally_team !== null) {
                $allyColours[(int) $team->ally_team] ??= $team->colour;
            }
        }
        foreach (json_decode((string) $row->start_boxes, true) ?: [] as $box) {
            $boxes[] = $box + ['colour' => $allyColours[$box['ally_team']] ?? '#94a3b8', 'label' => (string) ($box['ally_team'] + 1)];
        }
        $starts = [];
        if ($map !== null) {
            foreach ($teams as $team) {
                if ($team->start_x !== null && $team->start_z !== null) {
                    $starts[] = [
                        'left' => (float) $team->start_x / $map['width'] * 100, 'top' => (float) $team->start_z / $map['height'] * 100,
                        'colour' => $team->colour ?? '#94a3b8', 'name' => $teamName((int) $team->team),
                    ];
                }
            }
        }

        $layers = [];
        foreach (self::HEAT_LAYERS as $key => $layer) {
            $heat = $key === 'orders' ? json_decode((string) $row->order_heat, true) : self::analysisHeat($facts, $key);
            if (! is_array($heat) || $heat['cells'] === []) {
                continue;
            }
            $layers[$key] = self::cardLayer($key, $heat, '/replays/'.$row->game_id.'/heat.png');
        }

        return [
            'map' => $map,
            'picture' => $map['picture'] ?? ReplayList::placeholder((string) $row->map),
            'boxes' => $boxes,
            'starts' => $starts,
            'layers' => $layers,
            'no_heat' => 'This replay has no order heat yet.',
            'no_boxes' => 'This match set no start boxes.',
        ];
    }

    /**
     * One heat layer as the map card shows it, with the legend of its
     * brightest spot and the picture's address under `$picture`.
     *
     * @param  array<string, mixed>  $heat
     * @return array{label: string, title: string, ramp: list<string>, url: string, legend: string}
     */
    public static function cardLayer(string $key, array $heat, string $picture): array
    {
        $layer = self::HEAT_LAYERS[$key];
        $hash = md5(json_encode($heat));
        // The blur is the slow part of a page view, and one grid always reads the same.
        $legend = HubCache::remember('replays:heat-legend:'.$hash, [], HubCache::WEEKS, function () use ($heat) {
            $field = HeatPicture::field($heat);

            return ['within' => $field['peak_within_radius'], 'radius' => (int) round($field['radius'])];
        });
        $within = (int) round($legend['within']);

        return [
            'label' => $layer['label'], 'title' => $layer['title'], 'ramp' => $layer['ramp'],
            // The link carries the heat's hash, so a changed heat is a new address.
            'url' => $picture.'?'.($key === 'orders' ? '' : 'layer='.$key.'&').'v='.substr($hash, 0, 8),
            'legend' => sprintf($within === 1 ? $layer['one'] : $layer['many'], number_format($within), number_format($legend['radius'])),
        ];
    }

    /**
     * Deaths or damage from an analysis's facts as a heat grid, or null when
     * it has none.
     *
     * @param  array<string, mixed>|null  $facts
     * @return array<string, mixed>|null
     */
    public static function analysisHeat(?array $facts, string $layer): ?array
    {
        if ($facts === null || $facts['grid'] === null || ! in_array($layer, ['deaths', 'damage'], true)) {
            return null;
        }

        return $facts['grid'] + ['cells' => $facts[$layer]];
    }

    /**
     * The facts the pages draw from the replay's kept analysis, or null when
     * it has none or they are not worked out in this shape yet.
     *
     * @return array<string, mixed>|null
     */
    public static function facts(string $gameId): ?array
    {
        $facts = json_decode((string) DB::table('replay_analysis')->where('game_id', $gameId)->value('facts'), true);

        return is_array($facts) && ($facts['v'] ?? null) === AnalysisFacts::VERSION ? $facts : null;
    }

    /**
     * The analysis parts of the Summary tab: how many people's runs agreed,
     * each team's living value and its finished units, kills and losses.
     *
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    private static function analysis(string $gameId, array $facts, $teams, callable $teamName): array
    {
        $named = fn (int $team) => ['name' => $teamName($team), 'colour' => $teams[$team]->colour ?? null];
        $living = $facts['living'];

        return [
            'agreements' => ReplayAnalyses::agreements($gameId),
            'partly_checked' => (bool) DB::table('replay_analysis')->where('game_id', $gameId)->value('partly_checked'),
            'living' => [
                'period' => $living['period'], 'seconds' => $living['seconds'], 'finished' => $living['finished'], 'unpriced' => $living['unpriced'],
                'teams' => array_map(fn ($t) => $named($t['team']) + ['samples' => $t['samples']], $living['teams']),
            ],
            'teams' => array_map(fn ($t) => $named($t['team']) + $t, $facts['teams']),
        ];
    }

    /**
     * The page with the awards from its match stats file (#956), which are
     * Coilbox's own, in place of the ones worked out here. Awards the game
     * recorded still win. A file with no `awards` part, which is an older
     * file or one that names it in `missing`, leaves the page as it is. An
     * award this page has no title for is left out.
     *
     * @param  array<string, mixed>  $replay  as {@see load()} gives it
     * @return array<string, mixed>
     */
    public static function withFileAwards(array $replay, MatchStats $stats): array
    {
        $file = $stats->awards();
        if ($replay['awards_source'] === 'recorded' || $file === null) {
            return $replay;
        }
        $awards = [];
        foreach ($file['award'] as $i => $id) {
            if (isset(self::ANALYSED_AWARDS[$id])) {
                $awards[$id] ??= ['id' => $id, 'places' => []];
                $awards[$id]['places'][] = ['place' => $file['place'][$i], 'team' => $file['team'][$i], 'score' => $file['score'][$i]];
            }
        }
        $names = array_column($replay['builds'], 'name', 'team');

        return [
            'awards' => self::analysedAwards(array_values($awards), fn (int $team) => $names[$team] ?? 'Team '.($team + 1)),
            'awards_source' => 'stats',
            'awards_unpriced' => $file['unpriced'],
        ] + $replay;
    }

    /**
     * Awards worked out from an analysis, in the recorded awards' shape.
     *
     * @param  list<array{id: string, places: list<array{place: int, team: int, score: int|float|null}>}>  $awards
     * @return list<array{title: string, places: list<array{place: int, team: string, value: ?string}>}>
     */
    private static function analysedAwards(array $awards, callable $teamName): array
    {
        return array_map(fn ($award) => [
            'title' => self::ANALYSED_AWARDS[$award['id']] ?? $award['id'],
            'places' => array_map(fn ($p) => [
                'place' => $p['place'],
                'team' => $teamName($p['team']),
                'value' => $p['score'] === null ? null : match ($award['id']) {
                    'efficiency' => rtrim(rtrim(number_format($p['score'], 2), '0'), '.').' metal destroyed for each metal spent',
                    'damageTaken' => self::total($p['score']).' damage',
                    'noKill' => self::duration((int) round($p['score'])),
                    default => self::total($p['score']).' metal',
                },
            ], $award['places']),
        ], $awards);
    }

    /**
     * Where to download the replay. Every mirror copies a listed replay, but
     * the hub only knows the one it was uploaded to holds it, so this is null
     * while that mirror is off or unhealthy, as for tracks.
     */
    public static function replayUrl(object $row): ?string
    {
        $base = DB::table('mirror')->where('id', $row->upload_mirror_id)->where('enabled', true)->where('healthy', true)->value('base_url');

        return $base === null ? null : rtrim((string) $base, '/').'/replays/'.$row->game_id.'.sdfz';
    }

    /**
     * One heat layer for the picture route, with the ramp to draw it in, or
     * null when the replay has none.
     *
     * @return array{heat: array<string, mixed>, ramp: list<string>}|null
     */
    public static function heat(string $gameId, string $layer = 'orders'): ?array
    {
        if (! self::isGameId($gameId) || ! isset(self::HEAT_LAYERS[$layer])) {
            return null;
        }
        if (DB::table('replay')->where('game_id', $gameId)->where('state', 'listed')->doesntExist()) {
            return null;
        }
        $heat = $layer === 'orders'
            ? json_decode((string) DB::table('replay')->where('game_id', $gameId)->value('order_heat'), true)
            : self::analysisHeat(self::facts($gameId), $layer);

        return is_array($heat) && $heat['cells'] !== [] ? ['heat' => $heat, 'ramp' => self::HEAT_LAYERS[$layer]['ramp']] : null;
    }
}
