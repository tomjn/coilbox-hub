/**
 * The unit map's selected unit (#913): which unit a click lands on, and what
 * its card says from the match stats file's kills.
 *
 * The engine gives a dead unit's id to a later unit, so the stats file names a
 * unit by its engine id and the frames it was alive, as Coilbox's
 * `docs/reference/match-stats-format.md` says.
 */
import type { Kills } from "./stats";

/** A mark as it was drawn, in canvas pixels: its centre and how far from it the mark reaches. */
export interface DrawnMark {
  unit: number;
  x: number;
  z: number;
  reach: number;
}

/**
 * The unit whose mark holds the point, or the nearest within `slop` of one.
 * When marks overlap, the one whose centre is nearest wins, so a small unit
 * on top of a large building can still be picked.
 */
export function pickUnit(marks: Iterable<DrawnMark>, x: number, z: number, slop: number): number | null {
  let best: number | null = null;
  let nearest = Infinity;
  for (const mark of marks) {
    const distance = Math.hypot(mark.x - x, mark.z - z);
    if (distance > mark.reach + slop || distance >= nearest) continue;
    nearest = distance;
    best = mark.unit;
  }
  return best;
}

/**
 * The kills of the unit with engine id `id`, alive from frame `born`, up to
 * and including `frame`, and the metal value of what it killed. A kill of a
 * unit of the killer's own team is a loss and not a kill.
 */
export function killsAt(kills: Kills, id: number, born: number, frame: number): { count: number; metal: number } {
  let count = 0;
  let metal = 0;
  for (let r = 0; r < kills.frame.length && kills.frame[r] <= frame; r++) {
    if (kills.killer[r] !== id || kills.frame[r] < born || kills.killerTeam[r] === kills.team[r]) continue;
    count++;
    metal += kills.metal[r];
  }
  return { count, metal };
}

/** The row of the unit's own death: the first loss of a unit with its id from the frame it was born. Null when it never died. */
export function deathOf(kills: Kills, id: number, born: number): number | null {
  for (let r = 0; r < kills.frame.length; r++) {
    if (kills.unit[r] === id && kills.frame[r] >= born) return r;
  }
  return null;
}
