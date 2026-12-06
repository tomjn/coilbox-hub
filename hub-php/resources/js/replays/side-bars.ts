/**
 * The replay page's side bars (#910) following the unit map's clock. The
 * server draws them for the address's `minutes`. Once the map's clock moves,
 * this reads the stats file for the values, works production out from the
 * history the page holds in `data-history`, and redraws for each new second of
 * match time. From `data-reveal-frame` on it sets `data-ending`, as the stats
 * grid does.
 */
import { clockTime, onClock } from "./clock";
import { rate, type Series, shares, sumBySide } from "./side-shares";
import { figuresAt, formatTotal, loadStats } from "./stats";

type Row = "total" | "army" | "metal" | "energy" | "value_killed";

/** `SideBars::PRODUCTION`. */
const PRODUCTION: Partial<Record<Row, string>> = { metal: "metal_produced", energy: "energy_produced" };

function mount(block: HTMLElement): void {
  const url = block.dataset.url;
  if (!url) return;
  const reveal = Number(block.dataset.revealFrame);
  const time = block.querySelector<HTMLElement>("[data-side-bars-time]");
  const sideOf = new Map(Object.entries(JSON.parse(block.dataset.sides ?? "{}") as Record<string, number>).map(([team, side]) => [Number(team), side]));
  const history = new Map(Object.entries(JSON.parse(block.dataset.history ?? "{}") as Record<string, Record<string, Series>>).map(([team, series]) => [Number(team), series]));
  const teams = [...sideOf.keys()];
  const rows = [...block.querySelectorAll<HTMLElement>("[data-row]")];

  let second = -1;
  onClock((frame) => {
    void loadStats(url).then((stats) => {
      const at = Math.floor((frame - stats.firstFrame) / stats.framesPerSecond);
      // Once for each second of match time, however often the map draws.
      if (at === second) return;
      second = at;
      const figures = figuresAt(stats, Math.round(frame), teams);
      for (const row of rows) {
        const name = row.dataset.row as Row;
        const column = PRODUCTION[name];
        const byTeam = new Map(teams.map((team) => {
          if (column === undefined) return [team, figures.get(team)?.[name as "total" | "army" | "value_killed"] ?? null];
          const series = history.get(team)?.[column];
          return [team, series ? rate(series, frame, stats.framesPerSecond) : null];
        }));
        const sums = sumBySide(byTeam, sideOf);
        const sides = [...row.querySelectorAll<HTMLElement>("[data-share]")].map((bar) => Number(bar.dataset.share));
        const amounts = sides.map((side) => sums.get(side) ?? 0);
        const share = shares(amounts);
        sides.forEach((side, i) => {
          const amount = row.querySelector<HTMLElement>(`[data-amount="${side}"]`);
          if (amount) amount.textContent = formatTotal(amounts[i]);
          const bar = row.querySelector<HTMLElement>(`[data-share="${side}"]`);
          if (bar) bar.style.width = `${share[i]}%`;
        });
      }
      if (time) time.textContent = clockTime(at);
      block.dataset.ending = String(frame >= reveal);
    }, () => {
      // The bars keep the server's minute when the file cannot be read.
    });
  });
}

for (const block of document.querySelectorAll<HTMLElement>("[data-side-bars]")) mount(block);
