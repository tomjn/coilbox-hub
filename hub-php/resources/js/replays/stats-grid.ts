/**
 * The replay page's stats grid (#905) following the unit map's clock. The
 * server draws it for the address's `minutes`. Once the map's clock moves,
 * this reads the stats file and redraws the grid for each new second of match
 * time. From `data-reveal-frame` on, the grid shows who lost, so it sets
 * `data-ending` and the page's style hides it until "Show who won" is ticked.
 */
import { clockTime, onClock } from "./clock";
import { COLUMNS, figuresAt, formatTotal, LOW_IS_GOOD, loadStats, shadeColour, shades } from "./stats";

function mount(grid: HTMLElement): void {
  const url = grid.dataset.url;
  if (!url) return;
  const reveal = Number(grid.dataset.revealFrame);
  const time = grid.querySelector<HTMLElement>("[data-stats-time]");
  const minutes = grid.querySelector<HTMLInputElement>("input[name=minutes]");
  const teams = [...grid.querySelectorAll<HTMLElement>("tr[data-team]")].map((row) => Number(row.dataset.team));
  const cells = new Map<string, HTMLElement>();
  for (const cell of grid.querySelectorAll<HTMLElement>("td[data-column]")) cells.set(`${cell.closest<HTMLElement>("tr")?.dataset.team}:${cell.dataset.column}`, cell);

  let second = -1;
  onClock((frame) => {
    void loadStats(url).then((stats) => {
      const at = Math.floor((frame - stats.firstFrame) / stats.framesPerSecond);
      // Once for each second of match time, however often the map draws.
      if (at === second) return;
      second = at;
      const figures = figuresAt(stats, Math.round(frame), teams);
      for (const column of COLUMNS) {
        const values = teams.map((team) => figures.get(team)?.[column] ?? null);
        const shade = shades(values, LOW_IS_GOOD.includes(column));
        teams.forEach((team, i) => {
          const cell = cells.get(`${team}:${column}`);
          if (!cell) return;
          const v = values[i];
          cell.textContent = v === null ? "-" : formatTotal(v);
          cell.style.backgroundColor = shadeColour(shade[i]);
        });
      }
      if (time) time.textContent = clockTime(at);
      // So Apply, and a link made from it, keep the time the grid shows.
      if (minutes) minutes.value = String(Math.round((at / 60) * 100) / 100);
      grid.dataset.ending = String(frame >= reveal);
    }, () => {
      // The grid keeps the server's minute when the file cannot be read.
    });
  });
}

for (const grid of document.querySelectorAll<HTMLElement>("[data-stats-grid]")) mount(grid);
