/**
 * The replay page's playback clock (#905). The unit map's player (`units.ts`)
 * tells the page each frame it shows, and panels that follow the match, such
 * as the stats grid, listen with `onClock`. A panel draws its figures for the
 * server's chosen minute first, and redraws when the clock moves.
 */

const EVENT = "replay-clock";

/** Says the map now shows `frame`. */
export function tellClock(frame: number): void {
  document.dispatchEvent(new CustomEvent<number>(EVENT, { detail: frame }));
}

/** Calls `listen` with each frame the map shows. */
export function onClock(listen: (frame: number) => void): void {
  document.addEventListener(EVENT, (event) => listen((event as CustomEvent<number>).detail));
}

/** m:ss, or h:mm:ss from an hour, as the rest of the page writes times. */
export function clockTime(seconds: number): string {
  const s = Math.max(0, Math.floor(seconds));
  const pad = (n: number) => String(n).padStart(2, "0");
  return s >= 3600 ? `${Math.floor(s / 3600)}:${pad(Math.floor(s / 60) % 60)}:${pad(s % 60)}` : `${Math.floor(s / 60)}:${pad(s % 60)}`;
}

const SEEK = "replay-seek";

/** Where a link asks the map to go: a frame, and a box of the map in elmos from its north west corner to zoom to, or none. `side` shows the map as that ally team saw it (#968). */
export interface Seek {
  frame: number;
  box: [minX: number, minZ: number, maxX: number, maxZ: number] | null;
  side?: number;
}

/** Asks the unit map to show `seek`. The map plays from there and tells the clock as it does. */
export function askSeek(seek: Seek): void {
  document.dispatchEvent(new CustomEvent<Seek>(SEEK, { detail: seek }));
}

/** Calls `listen` with each place a link asks the map to go. */
export function onSeek(listen: (seek: Seek) => void): void {
  document.addEventListener(SEEK, (event) => listen((event as CustomEvent<Seek>).detail));
}
