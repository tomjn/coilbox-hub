/**
 * A replay's match stats file in the browser (#905), read from
 * `/api/v1/replays/{gameId}/stats/{sha256}`, and each team's figures at one
 * frame. The rules are `App\Domain\Replays\MatchFigures`', so the grid the
 * server draws and the one the clock redraws agree.
 */
import { onClock } from "./clock";

export type MatchStatsFile = {
  statsVersion: number;
  firstFrame: number;
  lastFrame: number;
  framesPerSecond: number;
  composition?: { frame: number[]; team: number[]; built: number[]; building: number[] };
  value?: { step: number; classes: string[]; teams: number[]; alive: { metal: number[][][] } };
  kills?: Kills;
  unitTypes?: { name: string[] };
};

/** The kills part: one row for each unit lost, in frame order. `unit` and `killer` are engine ids, and `type` and `killerType` rows of `unitTypes`. */
export type Kills = {
  frame: number[];
  unit: number[];
  type: number[];
  team: number[];
  killer: (number | null)[];
  killerType: (number | null)[];
  killerTeam: (number | null)[];
  metal: number[];
};

export const COLUMNS = ["total", "army", "economy", "other", "units", "lost", "value_lost", "killed", "value_killed"] as const;
export type Column = (typeof COLUMNS)[number];
export type Figures = Record<Column, number | null>;

/** `MatchFigures::GROUPS`. */
const GROUPS: Record<string, "army" | "economy" | "other"> = { offence: "army", defence: "army", economy: "economy" };

/** `MatchFigures::LOW_IS_GOOD`. */
export const LOW_IS_GOOD: readonly Column[] = ["lost", "value_lost"];

const files = new Map<string, Promise<MatchStatsFile>>();

/** Reads the file once a page, however many panels ask for it. */
export function loadStats(url: string): Promise<MatchStatsFile> {
  let file = files.get(url);
  if (!file) {
    file = fetch(url).then((response) => {
      if (!response.ok) throw new Error(`The stats file answered ${response.status}.`);
      return response.json() as Promise<MatchStatsFile>;
    });
    files.set(url, file);
  }
  return file;
}

/**
 * Calls `draw` once for each new second of match time the map's clock shows.
 * When the file cannot be read it never calls, so the server's figures stay.
 */
export function onStatsSecond(url: string, draw: (stats: MatchStatsFile, frame: number, second: number) => void): void {
  let second = -1;
  onClock((frame) => {
    void loadStats(url).then((stats) => {
      const at = Math.floor((frame - stats.firstFrame) / stats.framesPerSecond);
      // Once for each second of match time, however often the map draws.
      if (at === second) return;
      second = at;
      draw(stats, frame, at);
    }, () => {
      // The panel keeps the server's minute.
    });
  });
}

/** `MatchFigures::at`: each team's figures at `frame`. */
export function figuresAt(stats: MatchStatsFile, frame: number, teams: readonly number[]): Map<number, Figures> {
  const out = new Map<number, Figures>();
  const hasKills = stats.kills !== undefined;
  for (const team of teams) {
    const zero = Object.fromEntries(COLUMNS.map((c) => [c, 0])) as Figures;
    if (!hasKills) Object.assign(zero, { lost: null, value_lost: null, killed: null, value_killed: null });
    out.set(team, zero);
  }
  const add = (team: number | null, column: Column, by: number) => {
    const row = team === null ? undefined : out.get(team);
    if (row && row[column] !== null) row[column] = (row[column] as number) + by;
  };

  const value = stats.value;
  if (value) {
    const samples = value.alive.metal[0]?.[0]?.length ?? 0;
    const i = Math.max(0, Math.min(samples - 1, Math.floor((frame - stats.firstFrame) / value.step)));
    value.teams.forEach((team, t) => {
      if (samples === 0) return;
      value.classes.forEach((klass, c) => {
        const worth = value.alive.metal[t][c][i];
        add(team, GROUPS[klass] ?? "other", worth);
        add(team, "total", worth);
      });
    });
  }

  const composition = stats.composition;
  if (composition) {
    for (let r = 0; r < composition.frame.length && composition.frame[r] <= frame; r++) add(composition.team[r], "units", composition.built[r]);
  }

  const kills = stats.kills;
  if (kills) {
    for (let r = 0; r < kills.frame.length && kills.frame[r] <= frame; r++) {
      const team = kills.team[r];
      const killer = kills.killerTeam[r];
      add(team, "lost", 1);
      add(team, "value_lost", kills.metal[r]);
      // A kill of the killer's own team's unit is a loss and not a kill.
      if (killer !== null && killer !== team) {
        add(killer, "killed", 1);
        add(killer, "value_killed", kills.metal[r]);
      }
    }
  }
  return out;
}

/** `MatchFigures::shades`: 0 to 1, where 1 is the best of the teams. */
export function shades(values: readonly (number | null)[], lowIsGood: boolean): number[] {
  const known = values.filter((v): v is number => v !== null);
  if (known.length === 0) return values.map(() => 0);
  const low = Math.min(...known);
  const high = Math.max(...known);
  return values.map((v) => {
    if (v === null || high === low) return 0;
    const share = (v - low) / (high - low);
    return lowIsGood ? 1 - share : share;
  });
}

/** `MatchFigures::shadeColour`: the cell's green, stronger for the better teams. */
export function shadeColour(shade: number): string {
  return shade <= 0 ? "" : `rgb(16 185 129 / ${Math.round(shade * MOST_SHADE * 1000) / 1000})`;
}

/** `MatchFigures::MOST_SHADE`. */
const MOST_SHADE = 0.35;

/** `ReplayPage::total`: whole numbers with separators below 10,000, then 12.3K and 1.2M. */
export function formatTotal(value: number): string {
  const v = Math.round(value);
  if (Math.abs(v) < 10_000) return v.toLocaleString("en-GB");
  const suffixes = ["K", "M", "B", "T"];
  let size = 1e3;
  let at = 0;
  let short = Math.round((v / size) * 10) / 10;
  // 999,950 rounds to 1000K, so it moves up a unit.
  while (Math.abs(short) >= 1000 && at < suffixes.length - 1) {
    size *= 1000;
    at++;
    short = Math.round((v / size) * 10) / 10;
  }
  return `${String(short)}${suffixes[at]}`;
}
