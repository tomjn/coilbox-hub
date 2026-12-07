/**
 * The battles of a match on the unit map (#914). Once the map plays, this
 * reads the match stats file, draws a bar under the scrubber for each battle,
 * and outlines the area of each battle going on at the clock's frame. A
 * battle's link on the Battles tab asks the map to go to the battle's start
 * and zoom to its area. It also ticks the scrubber at each key moment (#915),
 * and a key moment's link on the Economy tab moves the map to its time.
 */
import { activeAt, type BattlesPart, lanesOf } from "./battle-lanes";
import { askSeek, onClock } from "./clock";
import { loadStats } from "./stats";

type BattlesFile = { battles?: BattlesPart; battleRules?: { margin?: number }; keyMoments?: { frame: number[] } };

const SVG = "http://www.w3.org/2000/svg";

function scrollToMap(): void {
  const reduce = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  document.getElementById("replay-map")?.scrollIntoView({ behavior: reduce ? "auto" : "smooth", block: "start" });
}

function mount(root: HTMLElement): void {
  const url = root.dataset.stats;
  const bars = root.querySelector<HTMLElement>("[data-battle-bars]");
  const outlines = root.querySelector<SVGSVGElement>("[data-battle-outlines]");
  const key = root.querySelector<HTMLElement>("[data-battle-key]");
  const moments = root.querySelector<HTMLElement>("[data-moment-marks]");
  const momentKey = root.querySelector<HTMLElement>("[data-moment-key]");
  const scrub = root.querySelector<HTMLInputElement>("[data-scrub]");
  if (!url || !bars || !outlines || !scrub) return;

  let battles: BattlesPart | null = null;
  let asked = false;
  let shown = "";

  const drawBars = (part: BattlesPart) => {
    const min = Number(scrub.min);
    const span = Math.max(1, Number(scrub.max) - min);
    const lanes = lanesOf(part);
    bars.style.height = `${(Math.max(...lanes) + 1) * 4}px`;
    bars.replaceChildren(...part.start.map((start, i) => {
      const bar = document.createElement("span");
      bar.className = "absolute h-[3px] min-w-[3px] rounded-full bg-pink-400";
      bar.style.left = `${((start - min) / span) * 100}%`;
      bar.style.width = `${((part.end[i] - start) / span) * 100}%`;
      bar.style.top = `${lanes[i] * 4}px`;
      return bar;
    }));
  };

  // The page's CSS hides the ticks and their key until the reader ticks "Show who won".
  const drawMoments = (frames: number[]) => {
    if (!moments) return;
    const min = Number(scrub.min);
    const span = Math.max(1, Number(scrub.max) - min);
    moments.replaceChildren(...frames.map((frame) => {
      const tick = document.createElement("span");
      tick.className = "absolute h-full w-0.5 -translate-x-1/2 bg-sky-300";
      tick.style.left = `${((frame - min) / span) * 100}%`;
      return tick;
    }));
    if (momentKey) momentKey.hidden = false;
  };

  const drawOutlines = (frame: number) => {
    if (!battles) return;
    const rows = activeAt(battles, frame);
    const size = (root.dataset.mapSize ?? "").split(" ").map(Number);
    const ids = rows.join(",");
    if (ids === shown || size.length !== 2 || !(size[0] > 0 && size[1] > 0)) return;
    shown = ids;
    const [width, height] = size;
    outlines.replaceChildren(...rows.flatMap((i) => {
      const x = (battles!.minX[i] / width) * 100;
      const y = (battles!.minZ[i] / height) * 100;
      const w = ((battles!.maxX[i] - battles!.minX[i]) / width) * 100;
      const h = ((battles!.maxZ[i] - battles!.minZ[i]) / height) * 100;
      // A dark line under a pink one, as the start boxes are drawn, so it shows on any minimap.
      return [["rgba(0,0,0,.6)", 4], ["rgb(244,114,182)", 2]].map(([stroke, px]) => {
        const rect = document.createElementNS(SVG, "rect");
        for (const [name, value] of Object.entries({ x, y, width: w, height: h, fill: "none", stroke, "vector-effect": "non-scaling-stroke", "stroke-dasharray": "6 3" })) {
          rect.setAttribute(name, String(value));
        }
        rect.style.strokeWidth = `calc(${px}px / var(--map-zoom, 1))`;
        return rect;
      });
    }));
  };

  onClock((frame) => {
    if (!asked) {
      asked = true;
      void loadStats(url).then((file) => {
        const frames = (file as BattlesFile).keyMoments?.frame ?? [];
        if (frames.length > 0) drawMoments(frames);
        const part = (file as BattlesFile).battles;
        if (!part || part.start.length === 0) return;
        battles = part;
        drawBars(part);
        if (key) key.hidden = false;
        drawOutlines(Number(scrub.value));
      }, () => {
        // The map plays on without its battles when the file cannot be read.
      });
    }
    drawOutlines(frame);
  });

  // The Battles tab's links. Without this script they open the tab at the battle's minute.
  document.addEventListener("click", (event) => {
    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    // A key moment outside a battle. Without this script it opens the tab at the moment's minute.
    const moment = (event.target as Element).closest<HTMLAnchorElement>("a[data-moment-seek]");
    if (moment && Number.isFinite(Number(moment.dataset.frame))) {
      event.preventDefault();
      const side = moment.dataset.side === undefined ? undefined : Number(moment.dataset.side);
      askSeek({ frame: Number(moment.dataset.frame), box: null, ...(Number.isInteger(side) ? { side } : {}) });
      scrollToMap();
      return;
    }
    const link = (event.target as Element).closest<HTMLAnchorElement>("a[data-battle-seek]");
    if (!link) return;
    const box = (link.dataset.box ?? "").split(",").map(Number);
    const frame = Number(link.dataset.frame);
    if (box.length !== 4 || box.some((n) => !Number.isFinite(n)) || !Number.isFinite(frame)) return;
    event.preventDefault();
    // Zoomed out by the battle's margin, the distance at which a unit still counted as there.
    const margin = Number(link.dataset.margin) || 0;
    askSeek({ frame, box: [box[0] - margin, box[1] - margin, box[2] + margin, box[3] + margin] });
    scrollToMap();
  });
}

for (const root of document.querySelectorAll<HTMLElement>("[data-replay-units]")) mount(root);
