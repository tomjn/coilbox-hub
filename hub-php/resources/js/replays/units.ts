/**
 * The replay map card's units mode (#668), as Coilbox's `ReplayMapUnits` and
 * `replayMapView/`: each unit as its footprint in its team's colour, moving
 * over the minimap, with a timeline to play, pause and scrub.
 *
 * The track is read from its mirror a window at a time (`track.ts`). Like
 * Coilbox it draws wrecks under the units, and shots in flight and explosions
 * over them (#897), which a switch turns off. Each unit is its game's icon,
 * or a shape for its class where the hub has no picture, with `icons.ts`
 * (#904). A switch draws footprints instead. Over everything it draws what
 * players drew on the map (#899), with `drawings.ts`.
 */
import { clockTime, tellClock } from "./clock";
import { type Drawing, paintDrawings } from "./drawings";
import { type GameIcons, growth, IconSprites, type Mark, marksOf, SHAPE_EDGE } from "./icons";
import { browserInflate, buildAt, forEachAliveProjectile, forEachAliveUnit, forEachExplosion, httpFetcher, projectileAt, type ShotPlace, teamAt, Track, type TrackFeatures, type TrackWindow, transformAt, type UnitPlace, windowOfFrame } from "./track";
import { panBy, type View, WHOLE, zoomAbout } from "./view";

/** `LEAST_HALF_MARK`: half the smallest mark in CSS pixels, so a small unit still shows. */
const LEAST_HALF_MARK = 1.5;
/** `FACING_REACH`: how far a facing line runs past the front of its mark, at the least. */
const FACING_REACH = 2.5;
/** `FAINTEST`: how much of a unit shows when its construction has just started. */
const FAINTEST = 0.25;
const DARK_EDGE = "rgba(9, 13, 22, 0.9)";
const PALE_EDGE = "rgba(226, 232, 240, 0.85)";
/** How much the minimap is dimmed under the units, so they stand out. Chosen by eye. */
const DIM = "rgba(0, 0, 0, 0.35)";
/** How much one pixel of wheel turns the zoom, and one pixel of a trackpad pinch, which sends smaller steps. Chosen by eye. */
const WHEEL_ZOOM = 0.002;
const PINCH_ZOOM = 0.01;
/** A wheel that counts in lines or pages, as Firefox's can, turned into pixels. */
const LINE_PIXELS = 16;

/*
 * Shots, wrecks and explosions are Coilbox's `replayMapView/paint.ts`, with its
 * sizes in CSS pixels and elmos and its colours, so the two maps look alike.
 */
/** A shot's line, shortest and longest, and how many frames of its travel the line stands for between the two. */
const SHOT_SHORTEST = 2;
const SHOT_LONGEST = 9;
const SHOT_FRAMES = 3;
const SHOT = "rgba(255, 236, 170, 0.95)";
/** Half a wreck's square. */
const HALF_WRECK = 1;
const WRECK = "rgba(148, 156, 170, 0.85)";
/** An explosion's circle at its fullest, in elmos, and at the least in CSS pixels. A unit's death is the larger. */
const SHOT_BLAST_ELMOS = 20;
const SHOT_BLAST_LEAST = 5;
const DEATH_BLAST_ELMOS = 44;
const DEATH_BLAST_LEAST = 11;
/** How big a circle is when it begins, as a part of its full size. */
const BLAST_START = 0.3;
/** Circles are drawn in this many bands of opacity, so a frame costs this many fills however many circles it holds. */
const BLAST_BANDS = 4;
const BLAST_OPACITY = 0.9;
const BLAST_FILL = "rgb(255, 196, 0)";
/** How long a circle takes to fade, in seconds of match time. */
const EXPLOSION_SECONDS = 0.4;

/** How the map's elmos land on the canvas: pixels an elmo across and down, the view's offset, and the screen's pixel ratio. */
interface Screen {
  sx: number;
  sz: number;
  ox: number;
  oz: number;
  u: number;
}

interface TeamStyle {
  fill: string;
  edge: string;
}

/** `styleOfColour`: a colour too dark to see on the dimmed map gets a pale edge. */
function styleOfColour(css: string): TeamStyle {
  const hex = /^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(css);
  const rgb = hex ? hex.slice(1).map((h) => parseInt(h, 16)) : /^rgb\((\d+), (\d+), (\d+)\)$/.exec(css)?.slice(1).map(Number);
  if (!rgb) return { fill: css, edge: DARK_EDGE };
  const luminance = (0.2126 * rgb[0] + 0.7152 * rgb[1] + 0.0722 * rgb[2]) / 255;
  return { fill: css, edge: luminance < 0.25 ? PALE_EDGE : DARK_EDGE };
}

/** `buildAlpha`: never as solid as a finished unit, so the two are told apart. */
function buildAlpha(build: number): number {
  return build >= 1 ? 1 : FAINTEST + (0.85 - FAINTEST) * Math.max(build, 0);
}

const place: UnitPlace = { x: 0, z: 0, fx: 0, fz: 0 };
const shot: ShotPlace = { x: 0, z: 0, vx: 0, vz: 0 };

/**
 * `paintWrecks`: a grey square for each feature that appeared after the track's
 * first frame and is there at `frame`. A feature there from the start is the
 * map's own rock or tree, which the minimap already shows.
 */
function paintWrecks(ctx: CanvasRenderingContext2D, features: TrackFeatures, firstFrame: number, frame: number, { sx, sz, ox, oz, u }: Screen): void {
  const half = HALF_WRECK * u;
  let any = false;
  ctx.beginPath();
  for (let i = 0; i < features.count; i++) {
    if (features.first[i] <= firstFrame || features.first[i] > frame || features.last[i] < frame) continue;
    ctx.rect(features.x[i] * sx - ox - half, features.z[i] * sz - oz - half, half * 2, half * 2);
    any = true;
  }
  if (!any) return;
  ctx.fillStyle = WRECK;
  ctx.fill();
}

/** `paintProjectiles`: each shot in flight as a short line behind it, longer the faster it goes. */
function paintShots(ctx: CanvasRenderingContext2D, w: TrackWindow, frame: number, { sx, sz, ox, oz, u }: Screen): void {
  let any = false;
  ctx.beginPath();
  forEachAliveProjectile(w, frame, (i) => {
    if (!projectileAt(w, i, frame, shot)) return;
    const x = shot.x * sx - ox;
    const z = shot.z * sz - oz;
    const vx = shot.vx * sx;
    const vz = shot.vz * sz;
    const speed = Math.hypot(vx, vz);
    const length = Math.min(Math.max(speed * SHOT_FRAMES, SHOT_SHORTEST * u), SHOT_LONGEST * u);
    // One falling straight down has no direction on the map, and is drawn as the shortest line across.
    const dx = speed < 1e-6 ? 1 : vx / speed;
    const dz = speed < 1e-6 ? 0 : vz / speed;
    ctx.moveTo(x - dx * length, z - dz * length);
    ctx.lineTo(x, z);
    any = true;
  });
  if (!any) return;
  ctx.lineWidth = u;
  ctx.strokeStyle = SHOT;
  ctx.stroke();
}

/**
 * `paintExplosions`: a yellow circle where a shot landed or a unit died, growing
 * and fading over `EXPLOSION_SECONDS`. It depends on the frame alone, so a
 * frame looks the same however it was reached. `earlier` is the window before,
 * so a circle does not vanish where a window begins.
 */
function paintExplosions(ctx: CanvasRenderingContext2D, w: TrackWindow, earlier: TrackWindow | undefined, frame: number, framesPerSecond: number, { sx, sz, ox, oz, u }: Screen): void {
  const within = Math.max(Math.round(EXPLOSION_SECONDS * framesPerSecond), 1);
  const scale = (sx + sz) / 2;
  const shotFull = Math.max(SHOT_BLAST_ELMOS * scale, SHOT_BLAST_LEAST * u);
  const deathFull = Math.max(DEATH_BLAST_ELMOS * scale, DEATH_BLAST_LEAST * u);
  const bands = Array.from({ length: BLAST_BANDS }, () => new Path2D());
  const used = new Array<boolean>(BLAST_BANDS).fill(false);
  forEachExplosion(w, earlier, frame, within, (e) => {
    const progress = e.age / (within + 1);
    const band = Math.min(Math.floor(progress * BLAST_BANDS), BLAST_BANDS - 1);
    // Quick at first and slower after, as a burst spreads.
    const radius = (e.death ? deathFull : shotFull) * (BLAST_START + (1 - BLAST_START) * Math.sqrt(progress));
    const x = e.x * sx - ox;
    const z = e.z * sz - oz;
    bands[band].moveTo(x + radius, z);
    bands[band].arc(x, z, radius, 0, Math.PI * 2);
    used[band] = true;
  });
  ctx.fillStyle = BLAST_FILL;
  for (let band = 0; band < BLAST_BANDS; band++) {
    if (!used[band]) continue;
    ctx.globalAlpha = BLAST_OPACITY * (1 - (band + 0.5) / BLAST_BANDS);
    ctx.fill(bands[band]);
  }
  ctx.globalAlpha = 1;
}

const FOOTPRINT: Mark = { kind: "footprint" };

/** How each unit is drawn: `marks` by unit definition, or null for footprints only, and the tinted icons. */
interface Marks {
  marks: readonly Mark[] | null;
  sprites: IconSprites;
}

/**
 * `paintUnits`: one path a team for its finished footprints and shapes, filled
 * once, then each one under construction on its own with its own opacity, then
 * the team's icons.
 */
function paint(ctx: CanvasRenderingContext2D, track: Track, w: TrackWindow, frame: number, styles: Map<number, TeamStyle>, pixelRatio: number, view: View, effects: boolean, drawings: readonly Drawing[], { marks, sprites }: Marks): number {
  const { width, height } = ctx.canvas;
  ctx.setTransform(1, 0, 0, 1, 0, 0);
  ctx.globalAlpha = 1;
  ctx.clearRect(0, 0, width, height);
  ctx.fillStyle = DIM;
  ctx.fillRect(0, 0, width, height);
  const { info } = track;
  // Footprints are drawn at the map's scale, so they grow with the zoom. Icons
  // and shapes grow more slowly and stop at a largest size, by `growth`.
  const sx = (width * view.zoom) / (info.mapWidth || 1);
  const sz = (height * view.zoom) / (info.mapHeight || 1);
  const ox = view.x * view.zoom * width;
  const oz = view.y * view.zoom * height;
  const least = LEAST_HALF_MARK * pixelRatio;
  const screen: Screen = { sx, sz, ox, oz, u: pixelRatio };
  paintWrecks(ctx, track.features, track.header.firstFrame, frame, screen);

  const grown = growth(view.zoom) * pixelRatio;
  const byTeam = new Map<number, { units: number[]; building: number[]; icons: number[] }>();
  const at = new Map<number, { x: number; z: number; fx: number; fz: number; along: number; across: number; build: number; mark: Mark }>();
  forEachAliveUnit(w, frame, (unit) => {
    if (!transformAt(w, unit, frame, place)) return;
    const def = w.unitDef[unit];
    const length = Math.hypot(place.fx, place.fz);
    const build = buildAt(w, unit, frame);
    at.set(unit, {
      x: place.x * sx - ox,
      z: place.z * sz - oz,
      fx: length < 1e-6 ? 0 : place.fx / length,
      fz: length < 1e-6 ? 1 : place.fz / length,
      across: Math.max(((info.footprintAcross?.[def] ?? 0) / 2) * sx, least),
      along: Math.max(((info.footprintAlong?.[def] ?? 0) / 2) * sz, least),
      build,
      mark: marks?.[def] ?? FOOTPRINT,
    });
    const team = teamAt(w, unit, frame);
    const group = byTeam.get(team) ?? { units: [], building: [], icons: [] };
    (at.get(unit)!.mark.kind === "icon" ? group.icons : build >= 1 ? group.units : group.building).push(unit);
    byTeam.set(team, group);
  });

  const outline = (unit: number) => {
    const u = at.get(unit)!;
    if (u.mark.kind === "shape") {
      // A building is a square, a builder a diamond and any other mobile unit a circle. None turns with its unit.
      const h = (SHAPE_EDGE[u.mark.class] / 2) * grown;
      if (u.mark.class === "building") ctx.rect(u.x - h, u.z - h, h * 2, h * 2);
      else if (u.mark.class === "builder") {
        const d = h * Math.SQRT2;
        ctx.moveTo(u.x, u.z - d);
        ctx.lineTo(u.x + d, u.z);
        ctx.lineTo(u.x, u.z + d);
        ctx.lineTo(u.x - d, u.z);
        ctx.closePath();
      } else {
        ctx.moveTo(u.x + h, u.z);
        ctx.arc(u.x, u.z, h, 0, Math.PI * 2);
      }
      return;
    }
    const ax = u.fx * u.along;
    const az = u.fz * u.along;
    const bx = -u.fz * u.across;
    const bz = u.fx * u.across;
    ctx.moveTo(u.x + ax + bx, u.z + az + bz);
    ctx.lineTo(u.x + ax - bx, u.z + az - bz);
    ctx.lineTo(u.x - ax - bx, u.z - az - bz);
    ctx.lineTo(u.x - ax + bx, u.z - az + bz);
    ctx.closePath();
  };
  const facing = (unit: number) => {
    const u = at.get(unit)!;
    if (u.mark.kind !== "footprint") return;
    const reach = u.along + Math.max(FACING_REACH * pixelRatio, u.along * 0.6);
    ctx.moveTo(u.x, u.z);
    ctx.lineTo(u.x + u.fx * reach, u.z + u.fz * reach);
  };

  // Teams in rising order, so the order of drawing does not change from frame to frame.
  for (const team of [...byTeam.keys()].sort((a, b) => a - b)) {
    const style = styles.get(team) ?? { fill: "rgb(148, 156, 170)", edge: DARK_EDGE };
    const { units, building, icons } = byTeam.get(team)!;
    ctx.lineWidth = pixelRatio;
    if (units.length > 0) {
      ctx.globalAlpha = 1;
      ctx.beginPath();
      units.forEach(outline);
      ctx.strokeStyle = style.edge;
      ctx.stroke();
      ctx.fillStyle = style.fill;
      ctx.fill();
      ctx.beginPath();
      units.forEach(facing);
      ctx.strokeStyle = style.fill;
      ctx.stroke();
    }
    for (const unit of building) {
      ctx.globalAlpha = buildAlpha(at.get(unit)!.build);
      ctx.beginPath();
      outline(unit);
      ctx.strokeStyle = style.edge;
      ctx.stroke();
      ctx.fillStyle = style.fill;
      ctx.fill();
    }
    // Looked up once a type for the team, so a frame builds no cache keys for each unit.
    const ofType = new Map<string, { sprite: CanvasImageSource | null; edge: number }>();
    for (const unit of icons) {
      const u = at.get(unit)!;
      if (u.mark.kind !== "icon") continue;
      let drawn = ofType.get(u.mark.type);
      if (!drawn) {
        drawn = { sprite: sprites.sprite(u.mark.type, style.fill, pixelRatio), edge: sprites.edge(u.mark.type, view.zoom, pixelRatio) };
        ofType.set(u.mark.type, drawn);
      }
      const { sprite, edge } = drawn;
      if (!sprite) continue;
      ctx.globalAlpha = buildAlpha(u.build);
      ctx.drawImage(sprite, u.x - edge / 2, u.z - edge / 2, edge, edge);
    }
  }
  ctx.globalAlpha = 1;
  if (effects) {
    paintShots(ctx, w, frame, screen);
    paintExplosions(ctx, w, track.peek(w.index - 1), frame, track.header.framesPerSecond, screen);
  }
  paintDrawings(ctx, drawings, frame, { sx, sz, ox, oz, pixelRatio });
  return at.size;
}

function mount(root: HTMLElement): void {
  const url = root.dataset.track;
  if (!url) return;
  const colours = JSON.parse(root.dataset.colours ?? "{}") as Record<string, string>;
  const drawings = JSON.parse(root.dataset.drawings ?? "[]") as Drawing[];
  const icons = JSON.parse(root.dataset.icons ?? "null") as GameIcons | null;
  const pick = <T extends Element>(selector: string) => root.querySelector<T>(selector);
  const modes = pick<HTMLElement>("[data-units-modes]");
  const canvas = pick<HTMLCanvasElement>("[data-units-canvas]");
  const controls = pick<HTMLElement>("[data-units-controls]");
  const status = pick<HTMLElement>("[data-units-status]");
  const failed = pick<HTMLElement>("[data-units-failed]");
  const play = pick<HTMLButtonElement>("[data-play]");
  const scrub = pick<HTMLInputElement>("[data-scrub]");
  const time = pick<HTMLOutputElement>("[data-time]");
  const speed = pick<HTMLSelectElement>("[data-speed]");
  const effects = pick<HTMLInputElement>("[data-effects]");
  const iconSwitch = pick<HTMLInputElement>("[data-icons-switch]");
  const layers = pick<HTMLElement>("[data-map-layers]");
  const ctx = canvas?.getContext("2d");
  if (!modes || !canvas || !layers || !controls || !status || !failed || !play || !scrub || !time || !speed || !effects || !iconSwitch || !ctx) return;
  const heatViews = [...root.querySelectorAll<HTMLElement>("[data-heat-view]")];
  const unitViews = [...root.querySelectorAll<HTMLElement>("[data-units-view]")];
  modes.hidden = false;

  let track: Track | null = null;
  let opening: Promise<Track | null> | null = null;
  let frame = 0;
  let playing = false;
  let last = 0;
  let drawn = -1;
  let shown: "heat" | "units" = "heat";
  let broken = false;
  const styles = new Map<number, TeamStyle>();
  let view = WHOLE;
  const pictures = new Map<string, HTMLImageElement>();
  const sprites = new IconSprites(Object.fromEntries(Object.entries(icons?.types ?? {}).map(([name, t]) => [name, t.size])), pictures);
  let marks: Mark[] = [];
  const remark = () => {
    if (!track) return;
    marks = marksOf(track.info.unitDefs, track.info.unitTypes, icons, new Set(pictures.keys()));
    drawn = -1;
    draw();
  };
  /** Each icon type's picture. A unit shows its class's shape until its picture loads, and keeps it if the picture fails. */
  const loadPictures = () => {
    for (const [name, type] of Object.entries(icons?.types ?? {})) {
      const image = new Image();
      image.decoding = "async";
      image.onload = () => {
        pictures.set(name, image);
        remark();
      };
      image.src = type.url;
    }
  };

  const say = (text: string) => {
    status.textContent = text;
    status.hidden = text === "";
  };

  const open = () => {
    opening ??= Track.open(httpFetcher(url), browserInflate).then(
      (opened) => {
        track = opened;
        for (const team of opened.info.teams) {
          styles.set(team.id, styleOfColour(colours[team.id] ?? `rgb(${team.colour.join(", ")})`));
        }
        const { firstFrame, lastFrame } = opened.header;
        frame = firstFrame;
        scrub.min = String(firstFrame);
        scrub.max = String(lastFrame);
        scrub.value = String(firstFrame);
        say("");
        controls.hidden = shown !== "units";
        remark();
        loadPictures();
        return opened;
      },
      () => {
        // Today's mirrors send no CORS headers, so the browser refuses the track (tomjn/coilbox-mirror#9).
        broken = true;
        say("");
        canvas.hidden = true;
        controls.hidden = true;
        failed.hidden = shown !== "units";
        return null;
      },
    );
    return opening;
  };

  const resize = () => {
    const ratio = window.devicePixelRatio || 1;
    const width = Math.round(canvas.clientWidth * ratio);
    const height = Math.round(canvas.clientHeight * ratio);
    if (canvas.width !== width || canvas.height !== height) {
      canvas.width = width;
      canvas.height = height;
      drawn = -1;
    }
  };

  /** Draws the frame if its window is decoded, and asks for it and the next one if not. */
  const draw = () => {
    if (!track) return;
    const { header } = track;
    const k = windowOfFrame(header, frame);
    const w = track.peek(k);
    if (k + 1 < header.windowCount && frame > header.firstFrame + (k + 0.5) * header.windowLength) void track.window(k + 1);
    time.textContent = `${clockTime((frame - header.firstFrame) / header.framesPerSecond)} / ${clockTime((header.lastFrame - header.firstFrame) / header.framesPerSecond)}`;
    tellClock(frame);
    if (!w) {
      void track.window(k).then(draw, () => say("A part of the track could not be read."));
      return;
    }
    resize();
    if (Math.round(frame) === drawn) return;
    drawn = Math.round(frame);
    paint(ctx, track, w, drawn, styles, window.devicePixelRatio || 1, view, effects.checked, drawings, { marks: iconSwitch.checked ? marks : null, sprites });
  };

  const setPlaying = (on: boolean) => {
    playing = on;
    play.textContent = on ? "Pause" : "Play";
    if (on) {
      last = performance.now();
      requestAnimationFrame(tick);
    }
  };

  const tick = (now: number) => {
    if (!playing || !track) return;
    const { header } = track;
    const w = track.peek(windowOfFrame(header, frame));
    // While a window loads the clock waits, so the picture never skips a stretch of the match.
    if (w) frame += ((now - last) / 1000) * header.framesPerSecond * Number(speed.value);
    last = now;
    if (frame >= header.lastFrame) {
      frame = header.lastFrame;
      setPlaying(false);
    }
    scrub.value = String(Math.round(frame));
    draw();
    if (playing) requestAnimationFrame(tick);
  };

  const showMode = (mode: "heat" | "units") => {
    shown = mode;
    for (const button of modes.querySelectorAll<HTMLButtonElement>("[data-mode]")) button.setAttribute("aria-pressed", String(button.dataset.mode === mode));
    for (const el of heatViews) el.hidden = mode === "units";
    for (const el of unitViews) el.hidden = mode !== "units";
    failed.hidden = mode !== "units" || !broken;
    if (mode === "heat") {
      setPlaying(false);
      setView(WHOLE);
      canvas.hidden = true;
      controls.hidden = true;
      status.hidden = true;
      return;
    }
    if (broken) return;
    canvas.hidden = false;
    if (track) {
      controls.hidden = false;
      draw();
    } else {
      say("Reading the track…");
      void open();
    }
  };

  modes.addEventListener("click", (event) => {
    const mode = (event.target as HTMLElement).closest<HTMLButtonElement>("[data-mode]")?.dataset.mode;
    if (mode === "heat" || mode === "units") showMode(mode);
  });
  play.addEventListener("click", () => {
    if (!track) return;
    if (!playing && frame >= track.header.lastFrame) frame = track.header.firstFrame;
    setPlaying(!playing);
  });
  scrub.addEventListener("input", () => {
    frame = Number(scrub.value);
    draw();
  });
  // The switch is kept in the address as `shots=off`, as the page's heat layer is, so a link keeps it.
  effects.addEventListener("change", () => {
    const address = new URL(window.location.href);
    if (effects.checked) address.searchParams.delete("shots");
    else address.searchParams.set("shots", "off");
    history.replaceState(history.state, "", address);
    drawn = -1;
    draw();
  });
  // Kept in the address as `marks=footprints`, so a link keeps it.
  iconSwitch.addEventListener("change", () => {
    const address = new URL(window.location.href);
    if (iconSwitch.checked) address.searchParams.delete("marks");
    else address.searchParams.set("marks", "footprints");
    history.replaceState(history.state, "", address);
    drawn = -1;
    draw();
  });
  /** Moves the units and everything under them to `next`. */
  const setView = (next: View) => {
    if (next.zoom === view.zoom && next.x === view.x && next.y === view.y) return;
    view = next;
    const zoomed = view.zoom > 1;
    layers.style.transform = zoomed ? `scale(${view.zoom}) translate(${-view.x * 100}%, ${-view.y * 100}%)` : "";
    layers.style.setProperty("--map-zoom", String(view.zoom));
    // Whole, a finger on the map scrolls the page and two pinch it. Zoomed in, one finger pans it.
    canvas.style.touchAction = zoomed ? "none" : "pan-x pan-y";
    canvas.style.cursor = zoomed ? "grab" : "";
    drawn = -1;
    draw();
  };
  canvas.style.touchAction = "pan-x pan-y";

  /** A point of the page as a fraction of the map's box. */
  const inBox = (clientX: number, clientY: number) => {
    const box = canvas.getBoundingClientRect();
    return { x: (clientX - box.left) / (box.width || 1), y: (clientY - box.top) / (box.height || 1) };
  };

  // The wheel zooms only once the map has been clicked, so scrolling the page past it still scrolls the page.
  // A trackpad pinch comes as a wheel with the control key, and always zooms.
  let armed = false;
  canvas.addEventListener("wheel", (event) => {
    if (!track || (!armed && !event.ctrlKey)) return;
    event.preventDefault();
    const pixels = event.deltaY * (event.deltaMode === WheelEvent.DOM_DELTA_PIXEL ? 1 : LINE_PIXELS);
    const at = inBox(event.clientX, event.clientY);
    setView(zoomAbout(view, at.x, at.y, Math.exp(-pixels * (event.ctrlKey ? PINCH_ZOOM : WHEEL_ZOOM))));
  }, { passive: false });
  canvas.addEventListener("pointerleave", () => {
    armed = false;
  });

  // Drags pan, and two fingers pinch, by the pointers that are down.
  const pointers = new Map<number, { x: number; y: number }>();
  const spread = () => {
    const [a, b] = [...pointers.values()];
    return { mid: { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 }, gap: Math.hypot(a.x - b.x, a.y - b.y) };
  };
  canvas.addEventListener("pointerdown", (event) => {
    armed = true;
    if (!track || pointers.size >= 2) return;
    canvas.setPointerCapture(event.pointerId);
    pointers.set(event.pointerId, inBox(event.clientX, event.clientY));
    if (view.zoom > 1) canvas.style.cursor = "grabbing";
  });
  canvas.addEventListener("pointermove", (event) => {
    const was = pointers.get(event.pointerId);
    if (!was) return;
    const now = inBox(event.clientX, event.clientY);
    if (pointers.size === 1) {
      pointers.set(event.pointerId, now);
      setView(panBy(view, now.x - was.x, now.y - was.y));
      return;
    }
    const before = spread();
    pointers.set(event.pointerId, now);
    const after = spread();
    const panned = panBy(view, after.mid.x - before.mid.x, after.mid.y - before.mid.y);
    setView(before.gap > 0 ? zoomAbout(panned, after.mid.x, after.mid.y, after.gap / before.gap) : panned);
  });
  const lift = (event: PointerEvent) => {
    pointers.delete(event.pointerId);
    if (pointers.size === 0) canvas.style.cursor = view.zoom > 1 ? "grab" : "";
  };
  canvas.addEventListener("pointerup", lift);
  canvas.addEventListener("pointercancel", lift);
  canvas.addEventListener("dblclick", () => setView(WHOLE));

  new ResizeObserver(() => {
    if (shown === "units") draw();
  }).observe(canvas);
}

for (const root of document.querySelectorAll<HTMLElement>("[data-replay-units]")) mount(root);
