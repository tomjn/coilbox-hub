<?php

namespace App\Domain\Replays;

use Illuminate\Support\Facades\DB;

/**
 * A match stats file, as Coilbox's `docs/reference/match-stats-format.md`
 * describes it (#900). It is one gzip JSON object with tables written as
 * columns. This reader knows versions 1 to 4: the header, `unitTypes`,
 * `composition` and `value`, version 2's `kills` and `teamUnitTypes`,
 * version 3's `mobile` column on `unitTypes`, and version 4's `battles` with
 * its `battleRules`. An older file has none of the
 * parts a later version added. A newer file is read the same way, and the parts
 * this reader does not know are left out, never refused. Pages read a kept
 * file only through here.
 */
final class MatchStats
{
    /** The newest `statsVersion` this reader knows the parts of. */
    public const VERSION = 4;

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

    /** From version 4. `wreckMetal` may hold null, and `teams` and `types` are tables of their own. */
    private const BATTLE_COLUMNS = ['start', 'end', 'minX', 'minZ', 'maxX', 'maxZ', 'wreckMetal'];

    private const BATTLE_TEAM_COLUMNS = ['battle', 'team', 'lost', 'lostMetal', 'lostEnergy', 'damageDealt', 'damageTaken', 'present', 'presentMetal', 'presentEnergy'];

    private const BATTLE_TYPE_COLUMNS = ['battle', 'team', 'type', 'lost', 'present'];

    /** Whole number tables: their columns, the columns that may hold null, and the columns that are rows of unitTypes. */
    private const WHOLE_NUMBER_TABLES = [
        'composition' => [self::COMPOSITION_COLUMNS, [], ['type']],
        'kills' => [self::KILL_COLUMNS, ['killer', 'killerType', 'killerTeam'], ['type', 'killerType']],
        'teamUnitTypes' => [self::TEAM_UNIT_TYPE_COLUMNS, [], ['type']],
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
        if (array_key_exists('battles', $this->file)) {
            $problem = self::battlesProblem($this->file['battles'], $types);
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
