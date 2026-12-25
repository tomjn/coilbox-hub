<?php

namespace App\Domain\Replays;

use Illuminate\Support\Facades\DB;

/**
 * A match stats file, as Coilbox's `docs/reference/match-stats-format.md`
 * describes it (#900). It is one gzip JSON object with tables written as
 * columns. This reader knows versions 1 to 5: the header, `unitTypes`,
 * `composition` and `value`, version 2's `kills` and `teamUnitTypes`,
 * version 3's `mobile` column on `unitTypes`, version 4's `battles` with
 * its `battleRules`, version 5's `advantage` and `keyMoments` with their
 * `advantageRules`, version 6's `economy` with its `economyRules`, and
 * version 7's `matchups`, version 8's `awards`, and version 9's `scouting`. An older file has none of the
 * parts a later version added. A newer file is read the same way, and the parts
 * this reader does not know are left out, never refused. Pages read a kept
 * file only through here.
 */
final class MatchStats
{
    /** The newest `statsVersion` this reader knows the parts of. */
    public const VERSION = 9;

    /**
     * The most JSON the hub reads out of one file. Reading 32 MB of number
     * columns peaked at 160 MB, under a job's 256 MB. The largest file Coilbox
     * measured is 482,556 bytes of JSON.
     */
    public const MAX_JSON_BYTES = 32 * 1024 * 1024;

    /** `why` in the composition table. */
    public const STARTED = 0;

    public const FINISHED = 1;

    public const LOST = 2;

    public const GIVEN = 3;

    public const RECEIVED = 4;

    public const REPLACED = 5;

    private const HEADER = ['statsVersion', 'loggerVersion', 'recorderVersion', 'framesPerSecond', 'firstFrame', 'lastFrame'];

    private const UNIT_TYPE_COLUMNS = ['name', 'class', 'metal', 'energy', 'icon'];

    /** From version 3. Absent in an older file. */
    private const MOBILE = 'mobile';

    private const COMPOSITION_COLUMNS = ['frame', 'team', 'type', 'why', 'built', 'building'];

    private const KILL_COLUMNS = ['frame', 'unit', 'type', 'team', 'killer', 'killerType', 'killerTeam', 'metal', 'energy'];

    private const TEAM_UNIT_TYPE_COLUMNS = ['team', 'type', 'built', 'lost', 'kills', 'killedMetal', 'killedEnergy', 'damageDealt', 'damageTaken'];

    /** From version 7. `damage` is absent when the log had no damage by unit type, before logger version 10. */
    private const MATCHUP_COLUMNS = ['team', 'type', 'targetTeam', 'targetType', 'kills', 'killedMetal', 'killedEnergy'];

    private const MATCHUP_DAMAGE = 'damage';

    /** From version 8. `score` may hold null, and the part also has `unpriced`. */
    private const AWARD_COLUMNS = ['award', 'place', 'team', 'score'];

    /** From version 9, the `scouting` part's two tables. Every frame may hold null. */
    private const SCOUTING_TYPE_COLUMNS = ['side', 'type', 'seen', 'radar'];

    private const SCOUTING_TEAM_COLUMNS = ['side', 'team', 'startUnit', 'building'];

    /** From version 4. `wreckMetal` may hold null, and `teams` and `types` are tables of their own. */
    private const BATTLE_COLUMNS = ['start', 'end', 'minX', 'minZ', 'maxX', 'maxZ', 'wreckMetal'];

    private const BATTLE_TEAM_COLUMNS = ['battle', 'team', 'lost', 'lostMetal', 'lostEnergy', 'damageDealt', 'damageTaken', 'present', 'presentMetal', 'presentEnergy'];

    private const BATTLE_TYPE_COLUMNS = ['battle', 'team', 'type', 'lost', 'present'];

    /** From version 5. Each side's shares, in ten thousandths. `metalIncome` and `energyIncome` may be absent. */
    public const ADVANTAGE_SHARES = ['army', 'economy', 'metalIncome', 'energyIncome'];

    /** A share's whole, as ten thousandths. */
    public const WHOLE_SHARE = 10000;

    /** From version 5. `battle` may hold null. */
    private const KEY_MOMENT_COLUMNS = ['frame', 'start', 'end', 'side', 'swing', 'battle'];

    /** From version 6. Each team's totals, one entry per team of `economy.teams`. */
    private const ECONOMY_TOTALS = ['factoryFrames', 'idleFactoryFrames', 'builderFrames', 'idleBuilderFrames'];

    /** From version 6. Totals split by resource, absent together when the track has no team numbers. */
    public const ECONOMY_RESOURCE_TOTALS = ['stallFrames', 'excess', 'excessFrames'];

    /** From version 6. `unit` and `amount` may hold null. */
    private const ECONOMY_STRETCH_COLUMNS = ['team', 'kind', 'start', 'end', 'unit', 'amount'];

    /** `kind` in the economy stretches table. */
    public const METAL_STALL = 0;

    public const ENERGY_STALL = 1;

    public const METAL_EXCESS = 2;

    public const ENERGY_EXCESS = 3;

    public const IDLE_FACTORY = 4;

    /** Whole number tables: their columns, the columns that may hold null, and the columns that are rows of unitTypes. */
    private const WHOLE_NUMBER_TABLES = [
        'composition' => [self::COMPOSITION_COLUMNS, [], ['type']],
        'kills' => [self::KILL_COLUMNS, ['killer', 'killerType', 'killerTeam'], ['type', 'killerType']],
        'teamUnitTypes' => [self::TEAM_UNIT_TYPE_COLUMNS, [], ['type']],
        'matchups' => [self::MATCHUP_COLUMNS, [], ['type', 'targetType']],
    ];

    /** @param array<string, mixed> $file */
    private function __construct(private readonly array $file) {}

    /** Reads a file as sent, or says why it will not. */
    public static function read(string $gzip): self|string
    {
        if (! str_starts_with($gzip, "\x1f\x8b")) {
            return 'The file is not gzip.';
        }
        $json = self::unpack($gzip);
        if ($json === null) {
            return 'The file does not unpack, or unpacks to more than '.self::MAX_JSON_BYTES.' bytes.';
        }
        $file = json_decode($json, true);
        if (! is_array($file) || ($file !== [] && array_is_list($file))) {
            return 'The file is not one JSON object.';
        }
        foreach (self::HEADER as $key) {
            if (! is_int($file[$key] ?? null) || $file[$key] < 0) {
                return "The header's {$key} is not a whole number.";
            }
        }
        // Pages divide by it to turn frames into times.
        if ($file['framesPerSecond'] === 0) {
            return "The header's framesPerSecond is 0.";
        }
        if (! is_string($file['gameId'] ?? null)) {
            return "The header's gameId is not a string.";
        }
        if (! is_array($file['missing'] ?? null) || ! array_is_list($file['missing'])) {
            return "The header's missing is not a list.";
        }
        $reader = new self($file);

        return $reader->problem() ?? $reader;
    }

    /**
     * The gzip file's JSON, or null when it is broken or too large. It is
     * unpacked a few KB at a time, because `gzdecode`'s length limit lets
     * more through than it is given.
     */
    private static function unpack(string $gzip): ?string
    {
        $stream = @inflate_init(ZLIB_ENCODING_GZIP);
        if ($stream === false) {
            return null;
        }
        $json = '';
        foreach (str_split($gzip, 4096) as $chunk) {
            $out = @inflate_add($stream, $chunk, ZLIB_SYNC_FLUSH);
            if ($out === false) {
                return null;
            }
            $json .= $out;
            if (strlen($json) > self::MAX_JSON_BYTES) {
                return null;
            }
        }

        return inflate_get_status($stream) === ZLIB_STREAM_END ? $json : null;
    }

    /** The file a replay keeps, or null when it keeps none. */
    public static function kept(string $gameId): ?self
    {
        $file = DB::table('replay_stats')->where('game_id', $gameId)->value('file');
        if ($file === null) {
            return null;
        }
        $stats = self::read((string) $file);

        return $stats instanceof self ? $stats : null;
    }

    public function statsVersion(): int
    {
        return $this->file['statsVersion'];
    }

    public function gameId(): string
    {
        return $this->file['gameId'];
    }

    public function loggerVersion(): int
    {
        return $this->file['loggerVersion'];
    }

    public function recorderVersion(): int
    {
        return $this->file['recorderVersion'];
    }

    public function framesPerSecond(): int
    {
        return $this->file['framesPerSecond'];
    }

    public function firstFrame(): int
    {
        return $this->file['firstFrame'];
    }

    public function lastFrame(): int
    {
        return $this->file['lastFrame'];
    }

    /** @return list<mixed> the keys of the parts the writer could not make */
    public function missing(): array
    {
        return $this->file['missing'];
    }

    /**
     * The unit types table, or null when the file has none. `mobile` is there
     * only in a file that has it, from version 3.
     *
     * @return array{name: list<string>, class: list<string>, metal: list<int|float|null>, energy: list<int|float|null>, icon: list<?string>, mobile?: list<bool>}|null
     */
    public function unitTypes(): ?array
    {
        return $this->part('unitTypes', [...self::UNIT_TYPE_COLUMNS, self::MOBILE]);
    }

    /**
     * The composition table, or null when the file has none.
     *
     * @return array{frame: list<int>, team: list<int>, type: list<int>, why: list<int>, built: list<int>, building: list<int>}|null
     */
    public function composition(): ?array
    {
        return $this->part('composition', self::COMPOSITION_COLUMNS);
    }

    /**
     * Every unit lost, from version 2. Null when the file has none.
     *
     * @return array{frame: list<int>, unit: list<int>, type: list<int>, team: list<int>, killer: list<?int>, killerType: list<?int>, killerTeam: list<?int>, metal: list<int>, energy: list<int>}|null
     */
    public function kills(): ?array
    {
        return $this->part('kills', self::KILL_COLUMNS);
    }

    /**
     * What each team did with each unit type, from version 2. Null when the
     * file has none.
     *
     * @return array{team: list<int>, type: list<int>, built: list<int>, lost: list<int>, kills: list<int>, killedMetal: list<int>, killedEnergy: list<int>, damageDealt: list<int>, damageTaken: list<int>}|null
     */
    public function teamUnitTypes(): ?array
    {
        return $this->part('teamUnitTypes', self::TEAM_UNIT_TYPE_COLUMNS);
    }

    /**
     * What each team's units of one type killed of each other team's units of
     * one type, from version 7. Null when the file has none. `damage` is there
     * only when the file has it.
     *
     * @return array{team: list<int>, type: list<int>, targetTeam: list<int>, targetType: list<int>, kills: list<int>, killedMetal: list<int>, killedEnergy: list<int>, damage?: list<int>}|null
     */
    public function matchups(): ?array
    {
        return $this->part('matchups', [...self::MATCHUP_COLUMNS, self::MATCHUP_DAMAGE]);
    }

    /**
     * Coilbox's awards, from version 8, one row for each place in each award,
     * in award order and then best first. `unpriced` counts the enemy units
     * destroyed that have no metal cost. Null when the file has none.
     *
     * @return array{award: list<string>, place: list<int>, team: list<int>, score: list<int|float|null>, unpriced: int}|null
     */
    public function awards(): ?array
    {
        $awards = $this->part('awards', self::AWARD_COLUMNS);

        return $awards === null ? null : $awards + ['unpriced' => $this->file['awards']['unpriced']];
    }

    /**
     * When each side first saw what its enemies had, from version 9. `types`
     * has a row for each side and each unit type an enemy had, and `teams` a
     * row for each side and each enemy team. A frame is null where the side
     * never saw it. Null when the file has none.
     *
     * @return array{types: array{side: list<int>, type: list<int>, seen: list<?int>, radar: list<?int>}, teams: array{side: list<int>, team: list<int>, startUnit: list<?int>, building: list<?int>}}|null
     */
    public function scouting(): ?array
    {
        $scouting = $this->file['scouting'] ?? null;
        if (! is_array($scouting)) {
            return null;
        }

        return [
            'types' => array_intersect_key($scouting['types'], array_flip(self::SCOUTING_TYPE_COLUMNS)),
            'teams' => array_intersect_key($scouting['teams'], array_flip(self::SCOUTING_TEAM_COLUMNS)),
        ];
    }

    /**
     * The fights of the match, from version 4. Null when the file has none.
     * `teams` and `types` name a battle by its row, counting from 0.
     *
     * @return array{start: list<int>, end: list<int>, minX: list<int>, minZ: list<int>, maxX: list<int>, maxZ: list<int>, wreckMetal: list<?int>, teams: array<string, list<int>>, types: array{battle: list<int>, team: list<int>, type: list<int>, lost: list<int>, present: list<int>}}|null
     */
    public function battles(): ?array
    {
        $battles = $this->part('battles', self::BATTLE_COLUMNS);
        if ($battles === null) {
            return null;
        }

        return $battles + [
            'teams' => array_intersect_key($this->file['battles']['teams'], array_flip(self::BATTLE_TEAM_COLUMNS)),
            'types' => array_intersect_key($this->file['battles']['types'], array_flip(self::BATTLE_TYPE_COLUMNS)),
        ];
    }

    /**
     * The rules the battles were found with, such as `margin`, how far
     * outside a battle's box a unit still counts as in it. Null when the file
     * has no battles.
     *
     * @return array<string, int|float>|null
     */
    public function battleRules(): ?array
    {
        $rules = $this->file['battleRules'] ?? null;

        return is_array($rules) && $this->battles() !== null ? array_filter($rules, fn ($v) => is_int($v) || is_float($v)) : null;
    }

    /**
     * Which side was ahead over the match, from version 5. Null when the file
     * has none. `sides` are ally teams and `teams` the teams of each. Each
     * share list is side, then sample, in ten thousandths that add up to
     * `WHOLE_SHARE` at every sample. Sample `i` is at `firstFrame + i *
     * advantageRules.step`. `metalIncome` and `energyIncome` are absent from a
     * file made with a track that has no team numbers.
     *
     * @return array{sides: list<int>, teams: list<list<int>>, army: list<list<int>>, economy: list<list<int>>, metalIncome?: list<list<int>>, energyIncome?: list<list<int>>}|null
     */
    public function advantage(): ?array
    {
        return $this->part('advantage', ['sides', 'teams', ...self::ADVANTAGE_SHARES]);
    }

    /**
     * The rules advantage and key moments were worked out with, such as
     * `step`, the frames between two samples. Null when the file has no
     * advantage.
     *
     * @return array<string, int|float>|null
     */
    public function advantageRules(): ?array
    {
        $rules = $this->file['advantageRules'] ?? null;

        return is_array($rules) && $this->advantage() !== null ? array_filter($rules, fn ($v) => is_int($v) || is_float($v)) : null;
    }

    /**
     * The moments the lead in army value changed most, from version 5,
     * largest swing first. `side` is an ally team and `battle` a row of
     * `battles` or null. Null when the file has none.
     *
     * @return array{frame: list<int>, start: list<int>, end: list<int>, side: list<int>, swing: list<int>, battle: list<?int>}|null
     */
    public function keyMoments(): ?array
    {
        return $this->part('keyMoments', self::KEY_MOMENT_COLUMNS);
    }

    /**
     * Where each team's economy let it down, from version 6. Null when the
     * file has none. Every time is in frames. `stallFrames`, `excess` and
     * `excessFrames` are each `metal` and `energy` lists, and absent when the
     * track has no team numbers. The other totals add frames up over a
     * team's factories or builders. `idleBuilders` is team, then sample, in
     * ten thousandths or null, a sample every `economyRules.builderStep`
     * frames. `stretches` is a table whose `kind` is one of the stall, excess
     * and idle factory constants, and whose `end` is the first frame after.
     *
     * @return array{teams: list<int>, stallFrames?: array{metal: list<int>, energy: list<int>}, excess?: array{metal: list<int>, energy: list<int>}, excessFrames?: array{metal: list<int>, energy: list<int>}, factoryFrames: list<int>, idleFactoryFrames: list<int>, builderFrames: list<int>, idleBuilderFrames: list<int>, idleBuilders: list<list<?int>>, stretches: array{team: list<int>, kind: list<int>, start: list<int>, end: list<int>, unit: list<?int>, amount: list<?int>}}|null
     */
    public function economy(): ?array
    {
        $economy = $this->part('economy', ['teams', ...self::ECONOMY_RESOURCE_TOTALS, ...self::ECONOMY_TOTALS, 'idleBuilders', 'stretches']);
        if ($economy === null) {
            return null;
        }
        foreach (self::ECONOMY_RESOURCE_TOTALS as $key) {
            if (isset($economy[$key])) {
                $economy[$key] = ['metal' => $economy[$key]['metal'], 'energy' => $economy[$key]['energy']];
            }
        }
        $economy['stretches'] = array_intersect_key($economy['stretches'], array_flip(self::ECONOMY_STRETCH_COLUMNS));

        return $economy;
    }

    /**
     * The rules economy was worked out with, such as `builderStep`, the
     * frames between two samples of `idleBuilders`. Null when the file has no
     * economy.
     *
     * @return array<string, int|float>|null
     */
    public function economyRules(): ?array
    {
        $rules = $this->file['economyRules'] ?? null;

        return is_array($rules) && $this->economy() !== null ? array_filter($rules, fn ($v) => is_int($v) || is_float($v)) : null;
    }

    /**
     * The value part, or null when the file has none.
     *
     * @return array{step: int, classes: list<string>, teams: list<int>, alive: array{metal: list<list<list<int>>>, energy: list<list<list<int>>>}, production: array{metal: list<list<int>>, energy: list<list<int>>}}|null
     */
    public function value(): ?array
    {
        $value = $this->file['value'] ?? null;
        if (! is_array($value)) {
            return null;
        }

        return [
            'step' => $value['step'], 'classes' => $value['classes'], 'teams' => $value['teams'],
            'alive' => ['metal' => $value['alive']['metal'], 'energy' => $value['alive']['energy']],
            'production' => ['metal' => $value['production']['metal'], 'energy' => $value['production']['energy']],
        ];
    }

    /**
     * For each team, its `started` rows, and its `lost` and `replaced` rows,
     * which are the units the engine counts as made and as died. Null when the
     * file has no composition.
     *
     * @return array<int, array{created: int, destroyed: int}>|null
     */
    public function unitCounts(): ?array
    {
        $composition = $this->composition();
        if ($composition === null) {
            return null;
        }
        $counts = [];
        foreach ($composition['why'] as $i => $why) {
            $kind = match ($why) {
                self::STARTED => 'created',
                self::LOST, self::REPLACED => 'destroyed',
                default => null,
            };
            if ($kind !== null) {
                $team = $composition['team'][$i];
                $counts[$team] ??= ['created' => 0, 'destroyed' => 0];
                $counts[$team][$kind]++;
            }
        }
        ksort($counts);

        return $counts;
    }

    /**
     * @param  list<string>  $columns
     * @return array<string, list<mixed>>|null
     */
    private function part(string $key, array $columns): ?array
    {
        $table = $this->file[$key] ?? null;

        return is_array($table) ? array_intersect_key($table, array_flip($columns)) : null;
    }

    /** What is wrong with the parts this reader knows, or null. */
    private function problem(): ?string
    {
        $types = null;
        if (array_key_exists('unitTypes', $this->file)) {
            $problem = self::table($this->file['unitTypes'], self::UNIT_TYPE_COLUMNS, 'unitTypes');
            if ($problem !== null) {
                return $problem;
            }
            $types = count($this->file['unitTypes']['name']);
            foreach (['name', 'class'] as $column) {
                foreach ($this->file['unitTypes'][$column] as $cell) {
                    if (! is_string($cell)) {
                        return "unitTypes.{$column} holds something other than text.";
                    }
                }
            }
            foreach (['metal', 'energy'] as $column) {
                foreach ($this->file['unitTypes'][$column] as $cell) {
                    if ($cell !== null && ! is_int($cell) && ! is_float($cell)) {
                        return "unitTypes.{$column} holds something other than a number or null.";
                    }
                }
            }
            foreach ($this->file['unitTypes']['icon'] as $cell) {
                if ($cell !== null && ! is_string($cell)) {
                    return 'unitTypes.icon holds something other than text or null.';
                }
            }
            if (array_key_exists(self::MOBILE, $this->file['unitTypes'])) {
                $mobile = $this->file['unitTypes'][self::MOBILE];
                if (! is_array($mobile) || ! array_is_list($mobile) || count($mobile) !== $types) {
                    return "unitTypes.mobile is not a list as long as the table's other columns.";
                }
                if (count(array_filter($mobile, 'is_bool')) !== $types) {
                    return 'unitTypes.mobile holds something other than true or false.';
                }
            }
        }
        foreach (self::WHOLE_NUMBER_TABLES as $key => [$columns, $nullable, $typeColumns]) {
            if (! array_key_exists($key, $this->file)) {
                continue;
            }
            $problem = self::table($this->file[$key], $columns, $key);
            if ($problem !== null) {
                return $problem;
            }
            foreach ($columns as $column) {
                $orNull = in_array($column, $nullable, true);
                foreach ($this->file[$key][$column] as $cell) {
                    if (! is_int($cell) && ! ($orNull && $cell === null)) {
                        return "{$key}.{$column} holds something other than a whole number".($orNull ? ' or null.' : '.');
                    }
                    if ($cell !== null && in_array($column, $typeColumns, true) && ($cell < 0 || ($types !== null && $cell >= $types))) {
                        return "{$key}.{$column} {$cell} is not a row of unitTypes.";
                    }
                }
            }
        }
        if (array_key_exists(self::MATCHUP_DAMAGE, $this->file['matchups'] ?? [])) {
            $damage = $this->file['matchups'][self::MATCHUP_DAMAGE];
            if (! is_array($damage) || ! array_is_list($damage) || count($damage) !== count($this->file['matchups']['team'])) {
                return "matchups.damage is not a list as long as the table's other columns.";
            }
            if (count(array_filter($damage, 'is_int')) !== count($damage)) {
                return 'matchups.damage holds something other than a whole number.';
            }
        }
        if (array_key_exists('awards', $this->file)) {
            $problem = self::awardsProblem($this->file['awards']);
            if ($problem !== null) {
                return $problem;
            }
        }
        if (array_key_exists('scouting', $this->file)) {
            $problem = self::scoutingProblem($this->file['scouting'], $types);
            if ($problem !== null) {
                return $problem;
            }
        }
        if (array_key_exists('battles', $this->file)) {
            $problem = self::battlesProblem($this->file['battles'], $types);
            if ($problem !== null) {
                return $problem;
            }
        }
        if (array_key_exists('advantage', $this->file)) {
            $problem = self::advantageProblem($this->file['advantage'], $this->file['advantageRules'] ?? null, $this->firstFrame(), $this->lastFrame());
            if ($problem !== null) {
                return $problem;
            }
        }
        if (array_key_exists('keyMoments', $this->file)) {
            $battles = array_key_exists('battles', $this->file) ? count($this->file['battles']['start']) : 0;
            $problem = self::keyMomentsProblem($this->file['keyMoments'], $this->file['advantage']['sides'] ?? null, $battles);
            if ($problem !== null) {
                return $problem;
            }
        }
        if (array_key_exists('economy', $this->file)) {
            $problem = self::economyProblem($this->file['economy'], $this->file['economyRules'] ?? null, $this->firstFrame(), $this->lastFrame());
            if ($problem !== null) {
                return $problem;
            }
        }
        if (array_key_exists('value', $this->file)) {
            return self::valueProblem($this->file['value'], $this->firstFrame(), $this->lastFrame());
        }

        return null;
    }

    /** @param list<string> $columns */
    private static function table(mixed $table, array $columns, string $key): ?string
    {
        if (! is_array($table)) {
            return "{$key} is not an object.";
        }
        $rows = null;
        foreach ($columns as $column) {
            $cells = $table[$column] ?? null;
            if (! is_array($cells) || ! array_is_list($cells)) {
                return "{$key}.{$column} is not a list.";
            }
            $rows ??= count($cells);
            if (count($cells) !== $rows) {
                return "{$key}'s columns are not all the same length.";
            }
        }

        return null;
    }

    /** What is wrong with the awards part, or null. An award the hub does not know is kept, and pages leave it out. */
    private static function awardsProblem(mixed $awards): ?string
    {
        $problem = self::table($awards, self::AWARD_COLUMNS, 'awards');
        if ($problem !== null) {
            return $problem;
        }
        if (! is_int($awards['unpriced'] ?? null) || $awards['unpriced'] < 0) {
            return 'awards.unpriced is not a whole number from 0 up.';
        }
        foreach ($awards['award'] as $i => $award) {
            if (! is_string($award)) {
                return 'awards.award holds something other than text.';
            }
            if (! is_int($awards['place'][$i]) || $awards['place'][$i] < 1) {
                return 'awards.place holds something other than a whole number from 1 up.';
            }
            if (! is_int($awards['team'][$i])) {
                return 'awards.team holds something other than a whole number.';
            }
            $score = $awards['score'][$i];
            if ($score !== null && ! is_int($score) && ! is_float($score)) {
                return 'awards.score holds something other than a number or null.';
            }
        }

        return null;
    }

    /** What is wrong with the scouting part, or null. Sides and teams are whole numbers, types are rows of unitTypes, and frames are whole numbers or null. */
    private static function scoutingProblem(mixed $scouting, ?int $types): ?string
    {
        if (! is_array($scouting)) {
            return 'scouting is not an object.';
        }
        foreach (['types' => self::SCOUTING_TYPE_COLUMNS, 'teams' => self::SCOUTING_TEAM_COLUMNS] as $key => $columns) {
            $problem = self::table($scouting[$key] ?? null, $columns, "scouting.{$key}");
            if ($problem !== null) {
                return $problem;
            }
            foreach ($columns as $i => $column) {
                // The first two columns name who saw what, and the rest are frames.
                $orNull = $i >= 2;
                foreach ($scouting[$key][$column] as $cell) {
                    if (! is_int($cell) && ! ($orNull && $cell === null)) {
                        return "scouting.{$key}.{$column} holds something other than a whole number".($orNull ? ' or null.' : '.');
                    }
                }
            }
        }
        foreach ($scouting['types']['type'] as $type) {
            if ($type < 0 || ($types !== null && $type >= $types)) {
                return "scouting.types.type {$type} is not a row of unitTypes.";
            }
        }

        return null;
    }

    /** What is wrong with the battles part, or null. Every cell is a whole number, but `wreckMetal` may be null. */
    private static function battlesProblem(mixed $battles, ?int $types): ?string
    {
        $problem = self::table($battles, self::BATTLE_COLUMNS, 'battles')
            ?? self::table($battles['teams'] ?? null, self::BATTLE_TEAM_COLUMNS, 'battles.teams')
            ?? self::table($battles['types'] ?? null, self::BATTLE_TYPE_COLUMNS, 'battles.types');
        if ($problem !== null) {
            return $problem;
        }
        $count = count($battles['start']);
        foreach (['battles' => [$battles, self::BATTLE_COLUMNS], 'battles.teams' => [$battles['teams'], self::BATTLE_TEAM_COLUMNS], 'battles.types' => [$battles['types'], self::BATTLE_TYPE_COLUMNS]] as $key => [$table, $columns]) {
            foreach ($columns as $column) {
                foreach ($table[$column] as $cell) {
                    if (! is_int($cell) && ! ($column === 'wreckMetal' && $cell === null)) {
                        return "{$key}.{$column} holds something other than a whole number".($column === 'wreckMetal' ? ' or null.' : '.');
                    }
                    if ($column === 'battle' && ($cell < 0 || $cell >= $count)) {
                        return "{$key}.battle {$cell} is not a row of battles.";
                    }
                    if ($column === 'type' && ($cell < 0 || ($types !== null && $cell >= $types))) {
                        return "{$key}.type {$cell} is not a row of unitTypes.";
                    }
                }
            }
        }

        return null;
    }

    /**
     * What is wrong with the advantage part, or null. Each share list has a
     * list for each side, as many samples as `advantageRules.step` gives, and
     * the sides' shares add up to the whole at every sample.
     */
    private static function advantageProblem(mixed $advantage, mixed $rules, int $firstFrame, int $lastFrame): ?string
    {
        if (! is_array($advantage)) {
            return 'advantage is not an object.';
        }
        if (! is_array($rules) || ! is_int($rules['step'] ?? null) || $rules['step'] < 1) {
            return 'advantageRules.step is not a whole number above 0.';
        }
        if ($lastFrame < $firstFrame) {
            return 'lastFrame is before firstFrame.';
        }
        $sides = $advantage['sides'] ?? null;
        if (! is_array($sides) || ! array_is_list($sides) || $sides === [] || count(array_filter($sides, 'is_int')) !== count($sides)) {
            return 'advantage.sides is not a list of whole numbers.';
        }
        $teams = $advantage['teams'] ?? null;
        if (! is_array($teams) || ! array_is_list($teams) || count($teams) !== count($sides)) {
            return 'advantage.teams does not have one entry per side.';
        }
        foreach ($teams as $list) {
            if (! is_array($list) || ! array_is_list($list) || count(array_filter($list, 'is_int')) !== count($list)) {
                return 'advantage.teams holds something other than lists of whole numbers.';
            }
        }
        $samples = intdiv($lastFrame - $firstFrame, $rules['step']) + 1;
        foreach (self::ADVANTAGE_SHARES as $key) {
            // Income shares are absent when the track had no team numbers.
            if (! array_key_exists($key, $advantage) && in_array($key, ['metalIncome', 'energyIncome'], true)) {
                continue;
            }
            $perSide = $advantage[$key] ?? null;
            if (! is_array($perSide) || ! array_is_list($perSide) || count($perSide) !== count($sides)) {
                return "advantage.{$key} does not have one entry per side.";
            }
            foreach ($perSide as $list) {
                if (! is_array($list) || ! array_is_list($list) || count(array_filter($list, 'is_int')) !== count($list)) {
                    return "advantage.{$key} holds something other than lists of whole numbers.";
                }
                if (count($list) !== $samples) {
                    return "advantage.{$key} has ".count($list)." samples where the frames give {$samples}.";
                }
            }
            for ($i = 0; $i < $samples; $i++) {
                if (array_sum(array_column($perSide, $i)) !== self::WHOLE_SHARE) {
                    return "advantage.{$key}'s shares do not add up to ".self::WHOLE_SHARE." at sample {$i}.";
                }
            }
        }

        return null;
    }

    /**
     * What is wrong with the key moments table, or null. Every cell is a
     * whole number, but `battle` may be null. `side` is one of the advantage
     * part's sides, and `battle` a row of `battles`.
     */
    private static function keyMomentsProblem(mixed $moments, mixed $sides, int $battles): ?string
    {
        $problem = self::table($moments, self::KEY_MOMENT_COLUMNS, 'keyMoments');
        if ($problem !== null) {
            return $problem;
        }
        foreach (self::KEY_MOMENT_COLUMNS as $column) {
            foreach ($moments[$column] as $cell) {
                if (! is_int($cell) && ! ($column === 'battle' && $cell === null)) {
                    return "keyMoments.{$column} holds something other than a whole number".($column === 'battle' ? ' or null.' : '.');
                }
                if ($column === 'battle' && $cell !== null && ($cell < 0 || $cell >= $battles)) {
                    return "keyMoments.battle {$cell} is not a row of battles.";
                }
                if ($column === 'side' && ! (is_array($sides) && in_array($cell, $sides, true))) {
                    return "keyMoments.side {$cell} is not one of advantage.sides.";
                }
            }
        }

        return null;
    }

    /**
     * What is wrong with the economy part, or null. Every total has one whole
     * number per team, `idleBuilders` has a list for each team as many
     * samples long as `economyRules.builderStep` gives, and each stretch
     * names one of the teams and a kind from 0 to 4, and ends after it starts.
     */
    private static function economyProblem(mixed $economy, mixed $rules, int $firstFrame, int $lastFrame): ?string
    {
        if (! is_array($economy)) {
            return 'economy is not an object.';
        }
        if (! is_array($rules) || ! is_int($rules['builderStep'] ?? null) || $rules['builderStep'] < 1) {
            return 'economyRules.builderStep is not a whole number above 0.';
        }
        if ($lastFrame < $firstFrame) {
            return 'lastFrame is before firstFrame.';
        }
        $teams = $economy['teams'] ?? null;
        if (! is_array($teams) || ! array_is_list($teams) || count(array_filter($teams, 'is_int')) !== count($teams)) {
            return 'economy.teams is not a list of whole numbers.';
        }
        $perTeam = fn (mixed $list) => is_array($list) && array_is_list($list) && count($list) === count($teams) && count(array_filter($list, fn ($n) => is_int($n) && $n >= 0)) === count($list);
        foreach (self::ECONOMY_TOTALS as $key) {
            if (! $perTeam($economy[$key] ?? null)) {
                return "economy.{$key} is not a whole number from 0 up for each team.";
            }
        }
        // Absent together when the track had no team numbers.
        $resources = array_filter(self::ECONOMY_RESOURCE_TOTALS, fn ($key) => array_key_exists($key, $economy));
        if ($resources !== [] && count($resources) !== count(self::ECONOMY_RESOURCE_TOTALS)) {
            return 'economy has only some of stallFrames, excess and excessFrames.';
        }
        foreach ($resources as $key) {
            foreach (['metal', 'energy'] as $resource) {
                if (! $perTeam($economy[$key][$resource] ?? null)) {
                    return "economy.{$key}.{$resource} is not a whole number from 0 up for each team.";
                }
            }
        }
        $samples = intdiv($lastFrame - $firstFrame, $rules['builderStep']) + 1;
        $idle = $economy['idleBuilders'] ?? null;
        if (! is_array($idle) || ! array_is_list($idle) || count($idle) !== count($teams)) {
            return 'economy.idleBuilders does not have one entry per team.';
        }
        foreach ($idle as $list) {
            if (! is_array($list) || ! array_is_list($list) || count(array_filter($list, fn ($n) => $n === null || (is_int($n) && $n >= 0 && $n <= self::WHOLE_SHARE))) !== count($list)) {
                return 'economy.idleBuilders holds something other than lists of shares or null.';
            }
            if (count($list) !== $samples) {
                return 'economy.idleBuilders has '.count($list)." samples where the frames give {$samples}.";
            }
        }
        $stretches = $economy['stretches'] ?? null;
        $problem = self::table($stretches, self::ECONOMY_STRETCH_COLUMNS, 'economy.stretches');
        if ($problem !== null) {
            return $problem;
        }
        foreach (self::ECONOMY_STRETCH_COLUMNS as $column) {
            $orNull = in_array($column, ['unit', 'amount'], true);
            foreach ($stretches[$column] as $cell) {
                if (! is_int($cell) && ! ($orNull && $cell === null)) {
                    return "economy.stretches.{$column} holds something other than a whole number".($orNull ? ' or null.' : '.');
                }
            }
        }
        foreach ($stretches['team'] as $i => $team) {
            if (! in_array($team, $teams, true)) {
                return "economy.stretches.team {$team} is not one of economy.teams.";
            }
            $kind = $stretches['kind'][$i];
            if ($kind < self::METAL_STALL || $kind > self::IDLE_FACTORY) {
                return "economy.stretches.kind {$kind} is not a kind from 0 to 4.";
            }
            if ($stretches['end'][$i] <= $stretches['start'][$i]) {
                return "economy.stretches row {$i} does not end after it starts.";
            }
        }

        return null;
    }

    private static function valueProblem(mixed $value, int $firstFrame, int $lastFrame): ?string
    {
        if (! is_array($value) || ! is_int($value['step'] ?? null) || $value['step'] < 1) {
            return 'value.step is not a whole number above 0.';
        }
        if ($lastFrame < $firstFrame) {
            return 'lastFrame is before firstFrame.';
        }
        $samples = intdiv($lastFrame - $firstFrame, $value['step']) + 1;
        foreach (['classes' => 'is_string', 'teams' => 'is_int'] as $key => $is) {
            if (! is_array($value[$key] ?? null) || ! array_is_list($value[$key]) || count(array_filter($value[$key], $is)) !== count($value[$key])) {
                return "value.{$key} is not a list of ".($key === 'classes' ? 'text.' : 'whole numbers.');
            }
        }
        $teams = count($value['teams']);
        $classes = count($value['classes']);
        foreach (['alive', 'production'] as $key) {
            foreach (['metal', 'energy'] as $resource) {
                $perTeam = $value[$key][$resource] ?? null;
                if (! is_array($perTeam) || ! array_is_list($perTeam) || count($perTeam) !== $teams) {
                    return "value.{$key}.{$resource} does not have one entry per team.";
                }
                foreach ($perTeam as $entry) {
                    $lists = $key === 'alive' ? $entry : [$entry];
                    if (! is_array($lists) || ($key === 'alive' && count($lists) !== $classes)) {
                        return "value.alive.{$resource} does not have one entry per class for each team.";
                    }
                    foreach ($lists as $list) {
                        if (! is_array($list) || ! array_is_list($list) || count(array_filter($list, 'is_int')) !== count($list)) {
                            return "value.{$key}.{$resource} holds something other than lists of whole numbers.";
                        }
                        if (count($list) !== $samples) {
                            return "value.{$key}.{$resource} has ".count($list)." samples where the frames give {$samples}.";
                        }
                    }
                }
            }
        }

        return null;
    }
}
