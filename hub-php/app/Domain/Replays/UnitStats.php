<?php

namespace App\Domain\Replays;

/**
 * How each unit type did over the whole match, for the replay page's Units
 * tab (#911). A row for each unit type of one team from the stats file's
 * `teamUnitTypes` part, with value lost from `kills`, and for one row what
 * it killed and what killed it from the `matchups` part.
 */
final class UnitStats
{
    /**
     * The logger wrote `unit_damage` lines from version 5, so `damageDealt`
     * and `damageTaken` are 0 in a file made from an older log.
     */
    public const UNIT_DAMAGE_LOGGER_VERSION = 5;

    /** The columns the table sorts by, and their headings. Names sort A to Z, the rest most first. */
    public const SORTS = [
        'name' => 'Unit', 'built' => 'Built', 'lost' => 'Lost', 'kills' => 'Kills', 'killed' => 'Value killed',
        'lostValue' => 'Value lost', 'dealt' => 'Damage dealt', 'taken' => 'Damage taken', 'return' => 'Killed for each metal',
    ];

    public const DEFAULT_SORT = 'killed';

    private const SORT_KEYS = [
        'built' => 'built', 'lost' => 'lost', 'kills' => 'kills', 'killed' => 'killedMetal',
        'lostValue' => 'lostMetal', 'dealt' => 'damageDealt', 'taken' => 'damageTaken', 'return' => 'return',
    ];

    /**
     * @param  list<array{team: int, side: ?int, name: string, colour: ?string}>  $teams  the page's teams, as `ReplayPage` lists them for build orders
     */
    public function __construct(private readonly MatchStats $stats, private readonly array $teams) {}

    /** Whether the file has the team unit types part. A version 1 file has none. */
    public function analysed(): bool
    {
        return $this->stats->teamUnitTypes() !== null;
    }

    /** Whether the file's damage dealt and taken were recorded. */
    public function damageRecorded(): bool
    {
        return $this->stats->loggerVersion() >= self::UNIT_DAMAGE_LOGGER_VERSION;
    }

    /** Whether the file has the matchups part. A file before version 7 has none. */
    public function hasMatchups(): bool
    {
        return $this->stats->matchups() !== null;
    }

    /** Whether the matchups have damage. A file made from a log before logger version 10 has none. */
    public function matchupDamage(): bool
    {
        return isset($this->stats->matchups()['damage']);
    }

    /** The sort the address asks for, or the default. */
    public static function sort(string $asked): string
    {
        return isset(self::SORTS[$asked]) ? $asked : self::DEFAULT_SORT;
    }

    /**
     * The page's teams that have a row, in the page's order, then any team
     * the page does not know.
     *
     * @return list<array{team: int, name: string, colour: ?string}>
     */
    public function teams(): array
    {
        $have = array_flip($this->stats->teamUnitTypes()['team'] ?? []);
        $out = [];
        foreach ($this->teams as $team) {
            if (isset($have[$team['team']])) {
                $out[] = ['team' => $team['team'], 'name' => $team['name'], 'colour' => $team['colour']];
                unset($have[$team['team']]);
            }
        }
        $rest = array_keys($have);
        sort($rest);
        foreach ($rest as $team) {
            $out[] = ['team' => $team, 'name' => 'Team '.($team + 1), 'colour' => null];
        }

        return $out;
    }

    /** The team the address asks for when it has rows, else the first that has. */
    public function team(mixed $asked): ?int
    {
        $teams = array_column($this->teams(), 'team');
        $asked = is_numeric($asked) ? (int) $asked : null;

        return in_array($asked, $teams, true) ? $asked : ($teams[0] ?? null);
    }

    /**
     * A row for each unit type the team had, sorted. `return` is value killed
     * for each metal spent on the units built, null when none were built or
     * the type cost no metal.
     *
     * @return list<array{type: int, name: string, cost: int|float|null, built: int, lost: int, kills: int, killedMetal: int, lostMetal: int, damageDealt: int, damageTaken: int, return: ?float}>
     */
    public function rows(int $team, string $sort = self::DEFAULT_SORT): array
    {
        $table = $this->stats->teamUnitTypes();
        if ($table === null) {
            return [];
        }
        $names = $this->stats->unitTypes()['name'] ?? [];
        $costs = $this->stats->unitTypes()['metal'] ?? [];
        $lostMetal = [];
        $kills = $this->stats->kills();
        foreach ($kills['team'] ?? [] as $i => $lostBy) {
            if ($lostBy === $team) {
                $type = $kills['type'][$i];
                $lostMetal[$type] = ($lostMetal[$type] ?? 0) + $kills['metal'][$i];
            }
        }

        $rows = [];
        foreach ($table['team'] as $i => $rowTeam) {
            if ($rowTeam !== $team) {
                continue;
            }
            $type = $table['type'][$i];
            $cost = $costs[$type] ?? null;
            $spent = $cost === null ? 0 : $table['built'][$i] * $cost;
            $rows[] = [
                'type' => $type, 'name' => $names[$type] ?? (string) $type, 'cost' => $cost,
                'built' => $table['built'][$i], 'lost' => $table['lost'][$i], 'kills' => $table['kills'][$i],
                'killedMetal' => $table['killedMetal'][$i], 'lostMetal' => $lostMetal[$type] ?? 0,
                'damageDealt' => $table['damageDealt'][$i], 'damageTaken' => $table['damageTaken'][$i],
                'return' => $spent > 0 ? $table['killedMetal'][$i] / $spent : null,
            ];
        }

        $key = self::SORT_KEYS[self::sort($sort)] ?? null;
        usort($rows, fn (array $a, array $b) => $key === null
            ? [$a['name'], $a['type']] <=> [$b['name'], $b['type']]
            // Most first, a type with no figure last, then by name.
            : [$b[$key] !== null, $b[$key], $a['name']] <=> [$a[$key] !== null, $a[$key], $b['name']]);

        return $rows;
    }

    /**
     * What the team's units of one type killed, by the type killed, and what
     * killed them, by the killer's type. Each adds up over every other team.
     * `damage` is null when the file has none. Most value killed first, then
     * most kills, then most damage, then by name. Null when the file has no
     * matchups.
     *
     * @return array{killed: list<array{type: int, name: string, kills: int, killedMetal: int, damage: ?int}>, killedBy: list<array{type: int, name: string, kills: int, killedMetal: int, damage: ?int}>}|null
     */
    public function matchups(int $team, int $type): ?array
    {
        $table = $this->stats->matchups();
        if ($table === null) {
            return null;
        }
        $names = $this->stats->unitTypes()['name'] ?? [];
        $damage = $table['damage'] ?? null;
        $out = ['killed' => [], 'killedBy' => []];
        foreach ($table['team'] as $i => $attacker) {
            [$side, $other] = match (true) {
                $attacker === $team && $table['type'][$i] === $type => ['killed', $table['targetType'][$i]],
                $table['targetTeam'][$i] === $team && $table['targetType'][$i] === $type => ['killedBy', $table['type'][$i]],
                default => [null, null],
            };
            if ($side === null) {
                continue;
            }
            $entry = &$out[$side][$other];
            $entry ??= ['type' => $other, 'name' => $names[$other] ?? (string) $other, 'kills' => 0, 'killedMetal' => 0, 'damage' => $damage === null ? null : 0];
            $entry['kills'] += $table['kills'][$i];
            $entry['killedMetal'] += $table['killedMetal'][$i];
            if ($damage !== null) {
                $entry['damage'] += $damage[$i];
            }
            unset($entry);
        }
        foreach ($out as $side => $list) {
            usort($list, fn (array $a, array $b) => [$b['killedMetal'], $b['kills'], $b['damage'] ?? 0, $a['name']] <=> [$a['killedMetal'], $a['kills'], $a['damage'] ?? 0, $b['name']]);
            $out[$side] = $list;
        }

        return $out;
    }

    /**
     * The unit type names a team's table and its chosen row name, for their
     * build pictures and catalogue names.
     *
     * @return list<string>
     */
    public function typeNames(int $team, ?int $type): array
    {
        $names = array_column($this->rows($team), 'name');
        if ($type !== null) {
            foreach ($this->matchups($team, $type) ?? [] as $list) {
                array_push($names, ...array_column($list, 'name'));
            }
        }

        return array_values(array_unique($names));
    }
}
