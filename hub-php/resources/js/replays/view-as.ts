/**
 * The unit map's "View as" choice (#968): the match as one side saw it, from
 * the sight a recorder 11 track holds for each unit. A side is an ally team.
 */
import { Sight, sightAt, teamAt, type TrackTeam, type TrackWindow } from "./track";

/** How a unit shows: drawn as it is, as a plain radar dot, or not at all. */
export type Seen = "unit" | "radar" | "hidden";

/**
 * How unit `unit` shows at `frame` to side `side`, or to everyone when `side`
 * is null. A side always sees its own units. A track with no sight shows
 * every unit.
 */
export function seenAs(w: TrackWindow, unit: number, frame: number, side: number | null, allyOf: ReadonlyMap<number, number>): Seen {
  if (side === null || allyOf.get(teamAt(w, unit, frame)) === side) return "unit";
  const bits = sightAt(w, unit, frame, side);
  if (bits === null || (bits & Sight.Los) !== 0) return "unit";
  return (bits & Sight.Radar) !== 0 ? "radar" : "hidden";
}

/** The sides a viewer can choose, in order, each named "Team 1" and so on with its players. Teams with no owner, such as Gaia, are left out. */
export function sidesOf(teams: readonly TrackTeam[], owners: Readonly<Record<string, string>>): { side: number; label: string }[] {
  const names = new Map<number, string[]>();
  for (const team of teams) {
    const owner = owners[team.id];
    if (owner === undefined) continue;
    names.set(team.allyTeam, [...(names.get(team.allyTeam) ?? []), owner]);
  }
  return [...names.keys()].sort((a, b) => a - b).map((side) => ({ side, label: `Team ${side + 1}: ${names.get(side)!.join(", ")}` }));
}
