<?php

namespace App\Domain\Replays;

use App\Domain\Replays\Stream\Event;
use App\Domain\Replays\Stream\MapDrawing;
use App\Support\Values;
use Illuminate\Support\Facades\DB;

/**
 * What players drew on the map during a replay (#899), kept in
 * `replay_drawing` for the unit map and the event list.
 *
 * An erase follows the engine's `CInMapDrawModel::EraseNear`: it takes off
 * every point, and every line whose first end, is less than 100 elmos from
 * the spot, when the drawing's player was a spectator exactly when the
 * eraser is one. Positions are kept in the map as the engine clamps them,
 * when the map's size is known.
 */
final class MapDrawings
{
    /** The engine's erase radius in elmos. */
    public const ERASE_RADIUS = 100.0;

    /** A spectator has no team colour. */
    public const SPECTATOR = '#e5e5e5';

    /**
     * The rows for one replay, in match order, without their game id.
     *
     * @param  array{0: int, 1: int}|null  $mapSize  width and height in elmos
     * @return list<array{seq: int, frame: int, player: int, team: ?int, spectator: bool, kind: string, x1: int, z1: int, x2: ?int, z2: ?int, label: ?string, erased_frame: ?int}>
     */
    public static function of(Replay $replay, ?array $mapSize): array
    {
        $spectator = $team = [];
        foreach ($replay->script->players as $id => $p) {
            $spectator[$id] = $p->spectator;
            $team[$id] = $p->team;
        }
        $clamp = fn (int $v, int $size) => $mapSize === null ? $v : max(0, min($v, $size - 1));
        $x = fn (int $v) => $clamp($v, $mapSize[0] ?? 0);
        $z = fn (int $v) => $clamp($v, $mapSize[1] ?? 0);

        // Events change who is spectating, so both are walked in file order.
        $steps = [];
        foreach ($replay->stream->events as $e) {
            $steps[] = [$e->at, $e];
        }
        foreach ($replay->stream->mapDrawings as $d) {
            $steps[] = [$d->at, $d];
        }
        usort($steps, fn ($a, $b) => $a[0] <=> $b[0]);

        $rows = [];
        $r2 = self::ERASE_RADIUS * self::ERASE_RADIUS;
        foreach ($steps as [, $step]) {
            if ($step instanceof Event) {
                match ($step->type) {
                    Event::NEW_PLAYER => [$spectator[$step->player], $team[$step->player]] = [(bool) $step->data['spectator'], (int) $step->data['team']],
                    Event::RESIGN => $spectator[$step->player] = true,
                    Event::JOIN_TEAM => [$spectator[$step->player], $team[$step->player]] = [false, (int) $step->data['team']],
                    Event::TEAM_DIED => $spectator = self::demote($spectator, $team, (int) $step->data['team']),
                    default => null,
                };

                continue;
            }
            /** @var MapDrawing $step */
            $isSpectator = $spectator[$step->player] ?? true;
            if ($step->type === MapDrawing::ERASE) {
                $ex = $x($step->x1);
                $ez = $z($step->z1);
                foreach ($rows as &$row) {
                    if ($row['erased_frame'] === null && $row['spectator'] === $isSpectator
                        && ($row['x1'] - $ex) ** 2 + ($row['z1'] - $ez) ** 2 < $r2) {
                        $row['erased_frame'] = $step->frame;
                    }
                }
                unset($row);

                continue;
            }
            $line = $step->type === MapDrawing::LINE;
            $rows[] = [
                'seq' => count($rows), 'frame' => $step->frame, 'player' => $step->player, 'team' => $team[$step->player] ?? null, 'spectator' => $isSpectator,
                'kind' => $step->type, 'x1' => $x($step->x1), 'z1' => $z($step->z1),
                'x2' => $line ? $x($step->x2) : null, 'z2' => $line ? $z($step->z2) : null,
                'label' => $line ? null : mb_substr(mb_scrub((string) $step->label, 'UTF-8'), 0, 255),
                'erased_frame' => null,
            ];
        }

        return $rows;
    }

    /**
     * Keeps a replay's drawings, replacing any it had. A label a moderator
     * hid stays hidden, since the same file gives the same drawings.
     *
     * @param  array{0: int, 1: int}|null  $mapSize
     */
    public static function write(string $gameId, Replay $replay, ?array $mapSize): int
    {
        $rows = self::of($replay, $mapSize);

        return DB::transaction(function () use ($gameId, $rows) {
            $hidden = DB::table('replay_drawing')->where('game_id', $gameId)->whereNotNull('hidden_at')->get()->keyBy('seq');
            DB::table('replay_drawing')->where('game_id', $gameId)->delete();
            $insert = array_map(fn ($r) => ['game_id' => $gameId] + $r + [
                'hidden_at' => $hidden[$r['seq']]->hidden_at ?? null, 'hidden_by' => $hidden[$r['seq']]->hidden_by ?? null,
            ], $rows);
            foreach (array_chunk($insert, 500) as $chunk) {
                DB::table('replay_drawing')->insert($chunk);
            }
            DB::table('replay')->where('game_id', $gameId)->update(['drawings_at' => Values::now()]);

            return count($rows);
        });
    }

    /**
     * What the unit map draws: each drawing in the colour of the team its
     * player was on, with the frames it is on the map. A hidden label is left
     * out, and its point kept.
     *
     * @param  array<int, string>  $colours  by team number
     * @return list<array{frame: int, until: ?int, colour: string, kind: string, x1: int, z1: int, x2: ?int, z2: ?int, label: ?string}>
     */
    public static function forMap(string $gameId, array $colours): array
    {
        return DB::table('replay_drawing')->where('game_id', $gameId)->orderBy('seq')->get()
            ->map(fn ($d) => [
                'frame' => (int) $d->frame, 'until' => $d->erased_frame === null ? null : (int) $d->erased_frame,
                'colour' => $d->spectator || $d->team === null ? self::SPECTATOR : ($colours[(int) $d->team] ?? self::SPECTATOR),
                'kind' => $d->kind, 'x1' => (int) $d->x1, 'z1' => (int) $d->z1,
                'x2' => $d->x2 === null ? null : (int) $d->x2, 'z2' => $d->z2 === null ? null : (int) $d->z2,
                'label' => $d->hidden_at === null && $d->label !== null && $d->label !== '' ? $d->label : null,
            ])->all();
    }

    /**
     * Every player on a dead team starts spectating, as `CTeam::Died` does.
     *
     * @param  array<int, bool>  $spectator
     * @param  array<int, ?int>  $team
     * @return array<int, bool>
     */
    private static function demote(array $spectator, array $team, int $dead): array
    {
        foreach ($team as $player => $t) {
            if ($t === $dead) {
                $spectator[$player] = true;
            }
        }

        return $spectator;
    }
}
