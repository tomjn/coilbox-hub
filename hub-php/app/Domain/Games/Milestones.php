<?php

namespace App\Domain\Games;

use App\Domain\Account\Caller;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The builds whose times the hub tracks for each game (#803). `of()` answers
 * "what are the milestones for game X at release Y", and is the one place to
 * ask.
 *
 * Every game has the general milestones, one for each kind of unit in
 * `GENERAL`. A unit's kind comes from its catalogue facts at that release, by
 * `kind()`. The game's owner or a moderator can add milestones of their own,
 * one unit each with a short label, kept in `game_milestone_unit`.
 *
 * A milestone is reached when a team first finishes any of its units. A unit
 * the release does not have is left out, and so is a milestone left with no
 * units.
 */
final class Milestones
{
    /** The general milestones, in the order pages list them. */
    public const GENERAL = [
        'factory' => 'First factory',
        'constructor' => 'First constructor',
        'fighter' => 'First fighting unit',
        'defence' => 'First defence',
        'economy' => 'First economy building',
        'transport' => 'First transport',
    ];

    /** The prefix of an owner's milestone key, followed by the unit's name. */
    public const UNIT_KEY = 'unit:';

    public const LABEL_MAX = 40;

    public const MESSAGES = [
        'added' => 'Milestone added.',
        'renamed' => 'Milestone renamed.',
        'removed' => 'Milestone removed.',
        'noLabel' => 'Give the milestone a label of up to '.self::LABEL_MAX.' characters.',
        'unknownUnit' => 'That unit is not in this game\'s catalogue. Pick one from the list.',
        'already' => 'That unit is already a milestone. Rename it instead.',
        'missing' => 'That milestone was already removed. Reload the page to see the current list.',
        'signedOut' => 'You are signed out. Sign in, then try again.',
        'notAllowed' => 'Only this game\'s owner or a moderator can change its milestones.',
        'notSaved' => 'The milestones could not be saved. Try again in a few minutes.',
        'notSent' => 'The form did not reach the hub. Reload the page and try again.',
    ];

    /** Catalogue keys that say a unit earns metal or energy, when above zero. */
    private const INCOME = ['energyMake', 'metalMake', 'makesMetal', 'extractsMetal', 'windGenerator', 'tidalGenerator', 'incomeEnergy', 'incomeMetal', 'metalExtractorMult'];

    /**
     * The milestones for one release of a game, general ones first in `GENERAL`
     * order, then the owner's by label. `units()` says which units a release
     * has. A null release means the catalogue as it is now.
     *
     * @return list<array{key: string, label: string, units: list<string>}>
     */
    public static function of(string $gameId, ?string $version): array
    {
        $game = DB::table('game')->where('id', $gameId)->first(['start_units']);
        if ($game === null) {
            return [];
        }
        $starts = array_map('strtolower', array_filter(json_decode((string) $game->start_units, true) ?? [], 'is_string'));

        $units = self::units($gameId, $version);
        $general = array_fill_keys(array_keys(self::GENERAL), []);
        foreach ($units as $name => $unit) {
            $kind = self::kind($unit['stats'], $unit['build_options'], in_array(strtolower($name), $starts, true));
            if ($kind !== null) {
                $general[$kind][] = $name;
            }
        }

        $out = [];
        foreach ($general as $kind => $names) {
            if ($names !== []) {
                sort($names, SORT_STRING);
                $out[] = ['key' => $kind, 'label' => self::GENERAL[$kind], 'units' => $names];
            }
        }
        foreach (self::chosen($gameId) as $pick) {
            if (isset($units[$pick['unit_name']])) {
                $out[] = ['key' => self::UNIT_KEY.$pick['unit_name'], 'label' => $pick['label'], 'units' => [$pick['unit_name']]];
            }
        }

        return $out;
    }

    /**
     * Which general milestone a unit counts towards, from its catalogue facts,
     * or null for none. Read in this order, so a unit counts once:
     *
     * - It has build options. One that moves is a constructor, one that stands
     *   is a factory. A start unit, such as a commander, is neither.
     * - It has a weapon. One that moves is a fighting unit, one that stands is
     *   a defence.
     * - It moves and carries other units: a transport.
     * - It earns metal or energy: economy.
     *
     * A unit moves when the catalogue gives it a speed above zero or says it
     * flies. Buildings declare no speed.
     *
     * @param  array<string, mixed>  $stats
     * @param  list<mixed>  $buildOptions
     */
    public static function kind(array $stats, array $buildOptions, bool $startUnit = false): ?string
    {
        $number = fn (string $key): float => is_int($stats[$key] ?? null) || is_float($stats[$key] ?? null) ? (float) $stats[$key] : 0.0;
        $moves = $number('maxVelocity') > 0 || ($stats['canFly'] ?? null) === true;

        if ($buildOptions !== []) {
            return $startUnit ? null : ($moves ? 'constructor' : 'factory');
        }
        if (is_array($stats['weapons'] ?? null) && $stats['weapons'] !== []) {
            return $moves ? 'fighter' : 'defence';
        }
        if ($moves && $number('transportCapacity') > 0) {
            return 'transport';
        }
        foreach (self::INCOME as $key) {
            if ($number($key) > 0) {
                return 'economy';
            }
        }

        return $number('energyUpkeep') < 0 ? 'economy' : null;
    }

    /**
     * The owner's milestones, by label.
     *
     * @return list<array{unit_name: string, label: string}>
     */
    public static function chosen(string $gameId): array
    {
        return DB::table('game_milestone_unit')->where('game_id', $gameId)->orderBy('label')->orderBy('unit_name')
            ->get(['unit_name', 'label'])
            ->map(fn ($row) => ['unit_name' => (string) $row->unit_name, 'label' => (string) $row->label])->all();
    }

    /**
     * Every unit the game's catalogue has now, for the edit page's list, by
     * name shown.
     *
     * @return list<array{unit_name: string, full_name: ?string}>
     */
    public static function pickable(string $gameId): array
    {
        $rows = DB::table('game_unit')->where('game_id', $gameId)->whereNull('removed_at')->get(['unit_name', 'full_name'])
            ->map(fn ($row) => ['unit_name' => (string) $row->unit_name, 'full_name' => $row->full_name !== null ? (string) $row->full_name : null])->all();
        usort($rows, fn ($a, $b) => strcasecmp($a['full_name'] ?? $a['unit_name'], $b['full_name'] ?? $b['unit_name']) ?: strcmp($a['unit_name'], $b['unit_name']));

        return $rows;
    }

    /** @return array{ok: bool, message: string} */
    public static function add(?Caller $session, ?string $userId, string $shortname, string $unitName, string $label): array
    {
        return self::write($session, $userId, $shortname, $unitName, $label, function (string $gameId, string $unitName, string $label) {
            if (! DB::table('game_unit')->where('game_id', $gameId)->where('unit_name', $unitName)->whereNull('removed_at')->exists()) {
                return self::no('unknownUnit');
            }
            if (DB::table('game_milestone_unit')->where('game_id', $gameId)->where('unit_name', $unitName)->exists()) {
                return self::no('already');
            }
            $now = now();
            DB::table('game_milestone_unit')->insert([
                'game_id' => $gameId, 'unit_name' => $unitName, 'label' => $label, 'created_at' => $now, 'updated_at' => $now,
            ]);

            return ['ok' => true, 'message' => self::MESSAGES['added']];
        });
    }

    /** @return array{ok: bool, message: string} */
    public static function rename(?Caller $session, ?string $userId, string $shortname, string $unitName, string $label): array
    {
        return self::write($session, $userId, $shortname, $unitName, $label, function (string $gameId, string $unitName, string $label) {
            $changed = DB::table('game_milestone_unit')->where('game_id', $gameId)->where('unit_name', $unitName)->exists();
            if (! $changed) {
                return self::no('missing');
            }
            DB::table('game_milestone_unit')->where('game_id', $gameId)->where('unit_name', $unitName)
                ->update(['label' => $label, 'updated_at' => now()]);

            return ['ok' => true, 'message' => self::MESSAGES['renamed']];
        });
    }

    /** @return array{ok: bool, message: string} */
    public static function remove(?Caller $session, ?string $userId, string $shortname, string $unitName): array
    {
        return self::write($session, $userId, $shortname, $unitName, null, function (string $gameId, string $unitName) {
            $removed = DB::table('game_milestone_unit')->where('game_id', $gameId)->where('unit_name', $unitName)->delete();

            return $removed > 0 ? ['ok' => true, 'message' => self::MESSAGES['removed']] : self::no('missing');
        });
    }

    /**
     * Checks the form and who is asking, then runs `$change` with the game's
     * id, the unit and the tidied label. The owner check reads the game the
     * way the rest of the edit page does.
     *
     * @param  callable(string, string, string): array{ok: bool, message: string}  $change
     * @return array{ok: bool, message: string}
     */
    private static function write(?Caller $session, ?string $userId, string $shortname, string $unitName, ?string $label, callable $change): array
    {
        if ($shortname === '' || $unitName === '') {
            return self::no('notSent');
        }
        if ($label !== null) {
            $label = trim(preg_replace('/\s+/u', ' ', $label) ?? '');
            if ($label === '' || mb_strlen($label) > self::LABEL_MAX) {
                return self::no('noLabel');
            }
        }
        if ($session === null || $userId === null) {
            return self::no('signedOut');
        }
        $game = Editor::editableGame($session, $userId, $shortname);
        if ($game === null) {
            return self::no('notAllowed');
        }
        try {
            return $change($game['id'], $unitName, $label ?? '');
        } catch (QueryException $e) {
            Log::error("Milestones: {$shortname}/{$unitName} was not saved", ['error' => $e->getMessage()]);

            return self::no('notSaved');
        }
    }

    /**
     * The units of one release, by name. A release reported in full has
     * exactly the units it reported. Any other release, or a null one, has the
     * catalogue's current units, with the facts the release reported for any
     * of them, since a partial report does not say which units it lacks.
     *
     * @return array<string, array{stats: array<string, mixed>, build_options: list<mixed>}>
     */
    private static function units(string $gameId, ?string $version): array
    {
        $reported = collect();
        $full = false;
        if ($version !== null) {
            $reported = DB::table('game_unit_revision as r')->join('game_unit as u', 'u.id', '=', 'r.unit_id')
                ->where('u.game_id', $gameId)->where('r.version', $version)
                ->get(['u.unit_name', 'r.stats', 'r.build_options']);
            $full = (bool) DB::table('game_version')->where('game_id', $gameId)->where('version', $version)->value('reported_in_full');
        }
        $rows = $full ? $reported : DB::table('game_unit')->where('game_id', $gameId)->whereNull('removed_at')
            ->get(['unit_name', 'stats', 'build_options'])
            ->keyBy('unit_name')->merge($reported->keyBy('unit_name'));
        $out = [];
        foreach ($rows as $row) {
            $stats = json_decode((string) $row->stats, true);
            $options = json_decode((string) $row->build_options, true);
            $out[(string) $row->unit_name] = [
                'stats' => is_array($stats) ? $stats : [],
                'build_options' => is_array($options) ? array_values($options) : [],
            ];
        }

        return $out;
    }

    /** @return array{ok: false, message: string} */
    private static function no(string $key): array
    {
        return ['ok' => false, 'message' => self::MESSAGES[$key]];
    }
}
