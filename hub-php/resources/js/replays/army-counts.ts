/**
 * What each player owned at one frame (#906), for the Armies tab as it
 * follows the unit map's clock. The rules are `App\Domain\Replays\Armies`',
 * so the tiles the server draws and the ones the clock redraws agree.
 */
import { figuresAt, type MatchStatsFile } from "./stats";

export type ArmyFile = MatchStatsFile & {
  composition?: { type: number[]; why: number[] };
  value?: { production: { metal: number[][] } };
};

export type Tile = { alive: number; building: number; lost: number };

/** `MatchStats::LOST`. */
const LOST = 2;

/** `Armies::SEGMENTS`. */
export const SEGMENTS = ["army", "economy", "other", "production"] as const;
export type Segment = (typeof SEGMENTS)[number];

/** `Armies::tiles`: each team's counts for every unit type it had at `frame` or before. */
export function tilesAt(stats: ArmyFile, frame: number, teams: readonly number[]): Map<number, Map<number, Tile>> {
  const out = new Map<number, Map<number, Tile>>(teams.map((team) => [team, new Map()]));
  const composition = stats.composition;
  if (!composition) return out;
  for (let r = 0; r < composition.frame.length && composition.frame[r] <= frame; r++) {
    const tiles = out.get(composition.team[r]);
    if (!tiles) continue;
    const type = composition.type[r];
    let tile = tiles.get(type);
    if (!tile) {
      tile = { alive: 0, building: 0, lost: 0 };
      tiles.set(type, tile);
    }
    tile.alive += composition.built[r];
    tile.building += composition.building[r];
    if (composition.why[r] === LOST) tile.lost++;
  }
  return out;
}

/** `Armies::bars`: each team's value split as the bar draws it, in metal. */
export function barsAt(stats: ArmyFile, frame: number, teams: readonly number[]): Map<number, Record<Segment, number>> {
  const figures = figuresAt(stats, frame, teams);
  const out = new Map<number, Record<Segment, number>>();
  for (const team of teams) {
    const f = figures.get(team);
    out.set(team, { army: f?.army ?? 0, economy: f?.economy ?? 0, other: f?.other ?? 0, production: 0 });
  }
  const value = stats.value;
  const samples = value?.production?.metal[0]?.length ?? 0;
  if (value && samples > 0) {
    const i = Math.max(0, Math.min(samples - 1, Math.floor((frame - stats.firstFrame) / value.step)));
    value.teams.forEach((team, t) => {
      const bar = out.get(team);
      if (bar) bar.production = value.production.metal[t][i];
    });
  }
  return out;
}
