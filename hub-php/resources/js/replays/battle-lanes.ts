/**
 * The battles part of a match stats file in the browser (#914), and where
 * each battle's bar goes under the unit map's scrubber. Battles can overlap
 * in time, one long fight holding shorter ones, so each bar takes the first
 * lane where it overlaps no other bar.
 */

export type BattlesPart = {
  start: number[];
  end: number[];
  minX: number[];
  minZ: number[];
  maxX: number[];
  maxZ: number[];
};

/** The lane of each battle, 0 for the one nearest the scrubber, given in the order of `start` as the file keeps them. */
export function lanesOf(battles: BattlesPart): number[] {
  const ends: number[] = [];
  return battles.start.map((start, i) => {
    let lane = ends.findIndex((end) => end < start);
    if (lane < 0) lane = ends.length;
    ends[lane] = battles.end[i];
    return lane;
  });
}

/** The battles going on at `frame`, by row. */
export function activeAt(battles: BattlesPart, frame: number): number[] {
  const rows: number[] = [];
  battles.start.forEach((start, i) => {
    if (start <= frame && frame <= battles.end[i]) rows.push(i);
  });
  return rows;
}
