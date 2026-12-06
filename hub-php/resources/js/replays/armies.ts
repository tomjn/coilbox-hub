/**
 * The replay page's Armies tab (#906) following the unit map's clock. The
 * server draws every tile a player has at any time in the match and hides
 * the ones not yet had. This only shows, hides and counts them for each new
 * second of match time, so no build picture loads again. From
 * `data-reveal-frame` on it sets `data-ending`, as the stats grid does.
 */
import { barsAt, SEGMENTS, tilesAt, type ArmyFile } from "./army-counts";
import { clockTime, onClock } from "./clock";
import { shares } from "./side-shares";
import { formatTotal, loadStats } from "./stats";

function mount(block: HTMLElement): void {
  const url = block.dataset.url;
  if (!url) return;
  const reveal = Number(block.dataset.revealFrame);
  const time = block.querySelector<HTMLElement>("[data-armies-time]");
  const minutes = block.querySelector<HTMLInputElement>("input[name=minutes]");
  const players = [...block.querySelectorAll<HTMLElement>("article[data-team]")];
  const teams = players.map((player) => Number(player.dataset.team));

  let second = -1;
  onClock((frame) => {
    void loadStats(url).then((file) => {
      const stats = file as ArmyFile;
      const at = Math.floor((frame - stats.firstFrame) / stats.framesPerSecond);
      // Once for each second of match time, however often the map draws.
      if (at === second) return;
      second = at;
      const tiles = tilesAt(stats, Math.round(frame), teams);
      const bars = barsAt(stats, Math.round(frame), teams);
      players.forEach((player, p) => {
        const team = teams[p];
        const bar = bars.get(team);
        if (bar) {
          const amounts = SEGMENTS.map((segment) => bar[segment]);
          const share = shares(amounts);
          const total = player.querySelector<HTMLElement>("[data-total]");
          if (total) total.textContent = formatTotal(amounts.reduce((a, b) => a + b, 0));
          SEGMENTS.forEach((segment, i) => {
            const width = player.querySelector<HTMLElement>(`[data-share="${segment}"]`);
            if (width) width.style.width = `${share[i]}%`;
            const amount = player.querySelector<HTMLElement>(`[data-amount="${segment}"]`);
            if (amount) amount.textContent = formatTotal(amounts[i]);
          });
        }
        const counts = tiles.get(team);
        for (const item of player.querySelectorAll<HTMLElement>("li[data-type]")) {
          const tile = counts?.get(Number(item.dataset.type));
          item.hidden = tile === undefined;
          if (!tile) continue;
          for (const key of ["alive", "building", "lost"] as const) {
            const count = item.querySelector<HTMLElement>(`[data-count="${key}"]`);
            if (count) count.textContent = String(tile[key]);
            const wrap = item.querySelector<HTMLElement>(`[data-show="${key}"]`);
            if (wrap) wrap.hidden = tile[key] === 0;
          }
        }
      });
      if (time) time.textContent = clockTime(at);
      // So Apply, and a link made from it, keep the time the tab shows.
      if (minutes) minutes.value = String(Math.round((at / 60) * 100) / 100);
      block.dataset.ending = String(frame >= reveal);
    }, () => {
      // The tab keeps the server's minute when the file cannot be read.
    });
  });
}

for (const block of document.querySelectorAll<HTMLElement>("[data-armies]")) mount(block);
