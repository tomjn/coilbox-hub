/**
 * Side against side at one frame (#910), by the rules of
 * `App\Domain\Replays\SideBars`, so the bars the server draws and the ones the
 * clock redraws agree.
 */

/** A statistics history series: frame and running total. */
export type Series = [number, number][];

/** `SideBars::sum`: each side's sum of its teams' amounts, null when any is unknown. */
export function sumBySide(byTeam: ReadonlyMap<number, number | null>, sideOf: ReadonlyMap<number, number>): Map<number, number | null> {
  const out = new Map<number, number | null>();
  for (const [team, side] of sideOf) {
    const amount = byTeam.get(team) ?? null;
    const sum = out.has(side) ? out.get(side) ?? null : 0;
    out.set(side, amount === null || sum === null ? null : sum + amount);
  }
  return out;
}

/** `SideBars::shares`: percentages adding to exactly 100, or all 0 when the whole is 0. */
export function shares(amounts: readonly number[]): number[] {
  const whole = amounts.reduce((a, b) => a + b, 0);
  const out = amounts.map(() => 0);
  if (whole <= 0) return out;
  let last = -1;
  amounts.forEach((amount, i) => {
    if (amount > 0) {
      out[i] = Math.round((amount / whole) * 10000) / 100;
      last = i;
    }
  });
  // The last side with a share takes what rounding left over.
  const others = out.reduce((a, b, i) => (i === last ? a : a + b), 0);
  out[last] = Math.round((100 - others) * 100) / 100;
  return out;
}

/** `SideBars::rate`: how much was made a minute over the minute of history up to `frame`. */
export function rate(series: Series, frame: number, framesPerSecond: number): number {
  const minute = 60 * framesPerSecond;
  let now = -1;
  for (let i = 0; i < series.length && series[i][0] <= frame; i++) now = i;
  if (now < 0) return 0;
  let before = 0;
  for (let i = 0; i < series.length && series[i][0] <= series[now][0] - minute; i++) before = i;
  const frames = series[now][0] - series[before][0];
  return frames <= 0 ? 0 : (series[now][1] - series[before][1]) / (frames / minute);
}
