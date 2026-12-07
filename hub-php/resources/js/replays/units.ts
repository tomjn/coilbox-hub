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
 * players drew on the map (#899), with `drawings.ts`. Clicking a unit selects
 * it (#913): a ring marks it, rings show its weapon range, sight and radar,
 * and a card beside the map says what it is, with `unit-card.ts`. Each unit's
 * health, build progress, cloak, stun and shield are drawn with
 * `unit-states.ts` (#912), and a carried unit is left to its transport.
 * With a track that holds sight, "View as" shows the match as one side saw
 * it (#968), with `view-as.ts`.
 */
import { clockTime, onSeek, tellClock } from "./clock";
import { formatTotal, type Kills, loadStats } from "./stats";
import { deathOf, type DrawnMark, killsAt, pickUnit } from "./unit-card";
import { type Drawing, paintDrawings } from "./drawings";
import { type GameIcons, growth, IconSprites, type Mark, marksOf, shapeReach, traceShape } from "./icons";
import { browserInflate, buildAt, SIGHT_RECORDER_VERSION, entryOf, flagsAt, healthAt, forEachAliveProjectile, forEachAliveUnit, forEachExplosion, httpFetcher, projectileAt, shieldAt, type ShotPlace, teamAt, Track, type TrackFeatures, type TrackWindow, transformAt, type UnitPlace, UnitState, type UnitType, windowOfFrame } from "./track";
import { barOf, barPlace, decloakOf, healthBand, LEAST_REACH_FOR_BARS, shieldBand, shieldOf } from "./unit-states";
import { panBy, type View, viewOfBox, WHOLE, zoomAbout } from "./view";
import { seenAs, sidesOf } from "./view-as";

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
/** How far the pointer may move, in CSS pixels, and still be a click that selects rather than a drag. Chosen by eye. */
const CLICK_MOVE = 4;
/** How far past a unit's mark a click still picks it, in CSS pixels. Chosen by eye. */
const PICK_SLOP = 4;
/** The ring round the selected unit's mark: how far outside the mark, in CSS pixels. */
const SELECTED_GAP = 3;
const SELECTED = "rgb(251, 191, 36)";

/** The selected unit's rings, each told apart by colour and dash, with their key in the card. Chosen by eye. */
const RINGS = [
  { key: "maxWeaponRange", label: "Weapon range", colour: "rgb(248, 113, 113)", dash: [] },
  { key: "sightDistance", label: "Sight", colour: "rgb(226, 232, 240)", dash: [6, 4] },
  { key: "radarDistance", label: "Radar", colour: "rgb(74, 222, 128)", dash: [1, 4] },
] as const;

/** One ring to draw round the selected unit: its radius in elmos, and how it looks. */
interface Ring {
  elmos: number;
  colour: string;
  dash: readonly number[];
}

/*
 * Each unit's state (#912), with `unit-states.ts`. Colours chosen by eye, to
 * read on the dimmed minimap and stay apart from the team colours' usual hues.
 */
/** How much of a cloaked unit shows. */
const CLOAKED_ALPHA = 0.45;
const CLOAK_EDGE = "rgba(226, 232, 240, 0.9)";
const CLOAK_DASH = [2, 2];
/** A bar's track, the build bar, and the health bar from low to high. */
const BAR_BACK = "rgba(9, 13, 22, 0.85)";
const BUILD_BAR = "rgb(96, 165, 250)";
const HEALTH_BARS = ["rgb(248, 113, 113)", "rgb(251, 191, 36)", "rgb(74, 222, 128)"] as const;
/** The stun mark, a small diamond at the mark's top right, and its half size in CSS pixels. */
const STUN = "rgb(196, 181, 253)";
const HALF_STUN = 3.5;
/** Shield circles from nearly empty to full, red through to blue, one stroke a band. */
const SHIELD_BANDS = ["rgba(248, 113, 113, 0.8)", "rgba(251, 191, 36, 0.8)", "rgba(125, 211, 252, 0.8)", "rgba(96, 165, 250, 0.9)"] as const;
const DECLOAK = "rgba(226, 232, 240, 0.5)";
const DECLOAK_DASH = [4, 4];
/** A unit the chosen side had on radar only (#968): a plain dot in its team's colour, this many CSS pixels across. Chosen by eye. */
const RADAR_DOT = 5;

/** Whose eyes the map shows: one side, by its ally team, or everyone. */
interface Viewer {
  side: number | null;
  allyOf: ReadonlyMap<number, number>;
}

/** Which of the state marks the map's switches have on. */
interface StateSwitches {
  bars: boolean;
  shields: boolean;
  cloak: boolean;
}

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

/** What `paintStates` reads of each drawn unit. */
interface StatedUnit {
  x: number;
  z: number;
  reach: number;
  build: number;
  health: number | null;
  flags: number | null;
}

/**
 * `paintStates`: a dashed outline round each cloaked unit, then, with `bars`
 * on, a bar under each unit being built or damaged and a mark beside each
 * stunned one, for units drawn large enough to read them. Each colour is one
 * path, so a frame costs the same few fills however many units it has.
 */
function paintStates(ctx: CanvasRenderingContext2D, units: Map<number, StatedUnit>, bars: boolean, pixelRatio: number): void {
  const cloaks = new Path2D();
  const backs = new Path2D();
  const build = new Path2D();
  const health = HEALTH_BARS.map(() => new Path2D());
  const stuns = new Path2D();
  let anyCloak = false;
  let anyBar = false;
  let anyStun = false;
  const least = LEAST_REACH_FOR_BARS * pixelRatio;
  const halfStun = HALF_STUN * pixelRatio;
  for (const u of units.values()) {
    if (u.flags !== null && (u.flags & UnitState.Cloaked) !== 0) {
      const r = u.reach + pixelRatio;
      cloaks.moveTo(u.x + r, u.z);
      cloaks.arc(u.x, u.z, r, 0, Math.PI * 2);
      anyCloak = true;
    }
    if (!bars || u.reach < least) continue;
    const bar = barOf(u.health, u.build);
    if (bar) {
      const p = barPlace(u.x, u.z, u.reach, bar.part, pixelRatio);
      backs.rect(p.x - pixelRatio / 2, p.z - pixelRatio / 2, p.width + pixelRatio, p.height + pixelRatio);
      (bar.kind === "build" ? build : health[healthBand(bar.part)]).rect(p.x, p.z, p.filled, p.height);
      anyBar = true;
    }
    if (u.flags !== null && (u.flags & UnitState.Stunned) !== 0) {
      const cx = u.x + u.reach + halfStun;
      const cz = u.z - u.reach;
      stuns.moveTo(cx, cz - halfStun);
      stuns.lineTo(cx + halfStun, cz);
      stuns.lineTo(cx, cz + halfStun);
      stuns.lineTo(cx - halfStun, cz);
      stuns.closePath();
      anyStun = true;
    }
  }
  if (anyCloak) {
    ctx.lineWidth = pixelRatio;
    ctx.setLineDash(CLOAK_DASH.map((d) => d * pixelRatio));
    ctx.strokeStyle = CLOAK_EDGE;
    ctx.stroke(cloaks);
    ctx.setLineDash([]);
  }
  if (anyBar) {
    ctx.fillStyle = BAR_BACK;
    ctx.fill(backs);
    ctx.fillStyle = BUILD_BAR;
    ctx.fill(build);
    HEALTH_BARS.forEach((colour, band) => {
      ctx.fillStyle = colour;
      ctx.fill(health[band]);
    });
  }
  if (anyStun) {
    ctx.lineWidth = pixelRatio;
    ctx.strokeStyle = DARK_EDGE;
    ctx.stroke(stuns);
    ctx.fillStyle = STUN;
    ctx.fill(stuns);
  }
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
function paint(ctx: CanvasRenderingContext2D, track: Track, w: TrackWindow, frame: number, styles: Map<number, TeamStyle>, pixelRatio: number, view: View, effects: boolean, states: StateSwitches, drawings: readonly Drawing[], { marks, sprites }: Marks, drawn: DrawnMark[], selected: number, rings: readonly Ring[], viewer: Viewer): number {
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
  // `faint` holds the footprints and shapes drawn with less than full opacity, each on its own: those under construction and those cloaked.
  const byTeam = new Map<number, { units: number[]; faint: number[]; icons: number[] }>();
  const at = new Map<number, { x: number; z: number; fx: number; fz: number; along: number; across: number; build: number; mark: Mark; alpha: number; reach: number; health: number | null; flags: number | null; type: UnitType | undefined }>();
  const iconEdges = new Map<string, number>();
  // Units the chosen side had on radar only, by team, as dots that cannot be picked.
  const blips = new Map<number, Path2D>();
  const halfDot = (RADAR_DOT / 2) * pixelRatio;
  forEachAliveUnit(w, frame, (unit) => {
    // A carried unit is drawn as its transport, so it is not drawn or picked on its own.
    const flags = flagsAt(w, unit, frame);
    if (flags !== null && (flags & UnitState.Carried) !== 0) return;
    const seen = seenAs(w, unit, frame, viewer.side, viewer.allyOf);
    if (seen === "hidden" || !transformAt(w, unit, frame, place)) return;
    if (seen === "radar") {
      const team = teamAt(w, unit, frame);
      const dots = blips.get(team) ?? new Path2D();
      const x = place.x * sx - ox;
      const z = place.z * sz - oz;
      dots.moveTo(x + halfDot, z);
      dots.arc(x, z, halfDot, 0, Math.PI * 2);
      blips.set(team, dots);
      return;
    }
    const def = w.unitDef[unit];
    const length = Math.hypot(place.fx, place.fz);
    const build = buildAt(w, unit, frame);
    const mark = marks?.[def] ?? FOOTPRINT;
    const across = Math.max(((info.footprintAcross?.[def] ?? 0) / 2) * sx, least);
    const along = Math.max(((info.footprintAlong?.[def] ?? 0) / 2) * sz, least);
    let reach: number;
    if (mark.kind === "shape") reach = shapeReach(mark.class, grown);
    else if (mark.kind === "icon") {
      let edge = iconEdges.get(mark.type);
      if (edge === undefined) {
        edge = sprites.edge(mark.type, view.zoom, pixelRatio);
        iconEdges.set(mark.type, edge);
      }
      reach = edge / 2;
    } else reach = Math.max(along, across);
    const cloaked = flags !== null && (flags & UnitState.Cloaked) !== 0;
    const alpha = buildAlpha(build) * (cloaked ? CLOAKED_ALPHA : 1);
    at.set(unit, {
      x: place.x * sx - ox,
      z: place.z * sz - oz,
      fx: length < 1e-6 ? 0 : place.fx / length,
      fz: length < 1e-6 ? 1 : place.fz / length,
      across,
      along,
      build,
      mark,
      alpha,
      reach,
      health: states.bars ? healthAt(w, unit, frame) : null,
      flags,
      type: info.unitTypes?.[def],
    });
    const team = teamAt(w, unit, frame);
    const group = byTeam.get(team) ?? { units: [], faint: [], icons: [] };
    (mark.kind === "icon" ? group.icons : alpha >= 1 ? group.units : group.faint).push(unit);
    byTeam.set(team, group);
  });

  // Shield and decloak circles go under the units, so a unit inside one still shows.
  if (states.shields || states.cloak) {
    const shields = SHIELD_BANDS.map(() => new Path2D());
    const used = SHIELD_BANDS.map(() => false);
    const decloaks = new Path2D();
    let anyDecloak = false;
    for (const [unit, u] of at) {
      if (u.type === undefined) continue;
      if (states.shields) {
        const shield = shieldOf(u.type, u.build, shieldAt(w, unit, frame));
        if (shield) {
          const band = shieldBand(shield.charge, SHIELD_BANDS.length);
          shields[band].moveTo(u.x + shield.elmos * sx, u.z);
          shields[band].ellipse(u.x, u.z, shield.elmos * sx, shield.elmos * sz, 0, 0, Math.PI * 2);
          used[band] = true;
        }
      }
      const decloak = states.cloak ? decloakOf(u.type, u.flags) : null;
      if (decloak !== null) {
        decloaks.moveTo(u.x + decloak * sx, u.z);
        decloaks.ellipse(u.x, u.z, decloak * sx, decloak * sz, 0, 0, Math.PI * 2);
        anyDecloak = true;
      }
    }
    ctx.lineWidth = 1.5 * pixelRatio;
    SHIELD_BANDS.forEach((colour, band) => {
      if (!used[band]) return;
      ctx.strokeStyle = colour;
      ctx.stroke(shields[band]);
    });
    if (anyDecloak) {
      ctx.lineWidth = pixelRatio;
      ctx.setLineDash(DECLOAK_DASH.map((d) => d * pixelRatio));
      ctx.strokeStyle = DECLOAK;
      ctx.stroke(decloaks);
      ctx.setLineDash([]);
    }
  }

  const outline = (unit: number) => {
    const u = at.get(unit)!;
    if (u.mark.kind === "shape") {
      traceShape(ctx, u.mark.class, u.x, u.z, grown, u.fx, u.fz);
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
    const { units, faint, icons } = byTeam.get(team)!;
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
    for (const unit of faint) {
      ctx.globalAlpha = at.get(unit)!.alpha;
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
      ctx.globalAlpha = u.alpha;
      ctx.drawImage(sprite, u.x - edge / 2, u.z - edge / 2, edge, edge);
    }
  }
  ctx.globalAlpha = 1;
  ctx.lineWidth = pixelRatio;
  for (const team of [...blips.keys()].sort((a, b) => a - b)) {
    const style = styles.get(team) ?? { fill: "rgb(148, 156, 170)", edge: DARK_EDGE };
    ctx.strokeStyle = style.edge;
    ctx.stroke(blips.get(team)!);
    ctx.fillStyle = style.fill;
    ctx.fill(blips.get(team)!);
  }
  paintStates(ctx, at, states.bars, pixelRatio);
  if (effects) {
    paintShots(ctx, w, frame, screen);
    paintExplosions(ctx, w, track.peek(w.index - 1), frame, track.header.framesPerSecond, screen);
  }
  paintDrawings(ctx, drawings, frame, { sx, sz, ox, oz, pixelRatio });

  // Where each mark reaches, for the click that selects a unit.
  drawn.length = 0;
  for (const [unit, u] of at) drawn.push({ unit, x: u.x, z: u.z, reach: u.reach });
  const chosen = at.get(selected);
  if (chosen) {
    const reach = drawn.find((d) => d.unit === selected)!.reach;
    // Each ring over a dark one a little wider, so it shows on a light map too.
    const ring = (radiusX: number, radiusZ: number, colour: string, dash: readonly number[]) => {
      ctx.beginPath();
      ctx.ellipse(chosen.x, chosen.z, radiusX, radiusZ, 0, 0, Math.PI * 2);
      ctx.setLineDash(dash.map((d) => d * pixelRatio));
      ctx.lineCap = dash.length > 0 && dash[0] <= 1 ? "round" : "butt";
      ctx.lineWidth = 3 * pixelRatio;
      ctx.strokeStyle = DARK_EDGE;
      ctx.stroke();
      ctx.lineWidth = 1.5 * pixelRatio;
      ctx.strokeStyle = colour;
      ctx.stroke();
    };
    for (const r of rings) if (r.elmos > 0) ring(r.elmos * sx, r.elmos * sz, r.colour, r.dash);
    const around = reach + SELECTED_GAP * pixelRatio;
    ring(around, around, SELECTED, []);
    ctx.setLineDash([]);
    ctx.lineCap = "butt";
  }
  return at.size;
}

function mount(root: HTMLElement): void {
  const url = root.dataset.track;
  if (!url) return;
  const colours = JSON.parse(root.dataset.colours ?? "{}") as Record<string, string>;
  const drawings = JSON.parse(root.dataset.drawings ?? "[]") as Drawing[];
  const icons = JSON.parse(root.dataset.icons ?? "null") as GameIcons | null;
  const owners = JSON.parse(root.dataset.owners ?? "{}") as Record<string, string>;
  const unitNames = JSON.parse(root.dataset.unitNames ?? "{}") as Record<string, { label: string; picture: string | null }>;
  const statsUrl = root.dataset.stats;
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
  const barsSwitch = pick<HTMLInputElement>("[data-bars-switch]");
  const shieldsSwitch = pick<HTMLInputElement>("[data-shields-switch]");
  const cloakSwitch = pick<HTMLInputElement>("[data-cloak-switch]");
  const viewAs = pick<HTMLSelectElement>("[data-view-as]");
  const layers = pick<HTMLElement>("[data-map-layers]");
  const card = pick<HTMLElement>("[data-unit-card]");
  const ctx = canvas?.getContext("2d");
  if (!modes || !canvas || !layers || !controls || !status || !failed || !play || !scrub || !time || !speed || !effects || !iconSwitch || !barsSwitch || !shieldsSwitch || !cloakSwitch || !viewAs || !card || !ctx) return;
  const heatViews = [...root.querySelectorAll<HTMLElement>("[data-heat-view]")];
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
  const viewer: { side: number | null; allyOf: Map<number, number> } = { side: null, allyOf: new Map() };
  let view = WHOLE;
  const pictures = new Map<string, HTMLImageElement>();
  const sprites = new IconSprites(Object.fromEntries(Object.entries(icons?.types ?? {}).map(([name, t]) => [name, t.size])), pictures);
  let marks: Mark[] = [];
  const remark = () => {
    if (!track) return;
    marks = marksOf(track.info.unitDefs, track.info.unitTypes, icons, new Set(pictures.keys()));
    // A track with no unit facts draws footprints with game icons on too, so the key shows the footprint entry (#952).
    root.toggleAttribute("data-footprints", !track.info.unitTypes);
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
        // The map's size in elmos, for marks placed over the map in elmos, such as a battle's area (#914).
        root.dataset.mapSize = `${opened.info.mapWidth} ${opened.info.mapHeight}`;
        // "View as" needs the sight a recorder 11 track holds. Kept in the address as `as=1` for the first side.
        for (const team of opened.info.teams) viewer.allyOf.set(team.id, team.allyTeam);
        const sides = opened.header.recorderVersion >= SIGHT_RECORDER_VERSION ? sidesOf(opened.info.teams, owners) : [];
        if (sides.length > 0) {
          for (const { side, label } of sides) viewAs.add(new Option(label, String(side)));
          viewAs.closest<HTMLElement>("[data-view-as-label]")!.hidden = false;
          const asked = Number(new URL(window.location.href).searchParams.get("as")) - 1;
          if (sides.some(({ side }) => side === asked)) viewSide(asked);
        }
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

  /** Shows the map as side `side` saw it, or as everyone did. The key's radar entry follows it. */
  const viewSide = (side: number | null) => {
    viewer.side = side;
    viewAs.value = side === null ? "" : String(side);
    const address = new URL(window.location.href);
    if (side === null) address.searchParams.delete("as");
    else address.searchParams.set("as", String(side + 1));
    history.replaceState(history.state, "", address);
    root.toggleAttribute("data-viewing-side", side !== null);
    drawn = -1;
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

  /*
   * The selected unit, by its serial number, which no other unit of the match
   * has. Its first frame is looked up through the windows before, and its last
   * once the match has passed it.
   */
  interface Selection {
    serial: number;
    id: number;
    def: number;
    born: number | null;
    died: number | null;
    /** True while the last frame is being looked up, so it is asked for once. */
    seeking: boolean;
  }
  let selected: Selection | null = null;
  const drawnMarks: DrawnMark[] = [];
  let kills: Kills | null = null;
  let killTypes: string[] = [];
  let statsAsked = false;
  const cardPart = <T extends HTMLElement>(selector: string) => card.querySelector<T>(selector)!;
  const cardName = cardPart<HTMLElement>("[data-card-name]");
  const cardPicture = cardPart<HTMLImageElement>("[data-card-picture]");
  const cardColour = cardPart<HTMLElement>("[data-card-colour]");
  const cardOwner = cardPart<HTMLElement>("[data-card-owner]");
  const cardHealth = cardPart<HTMLElement>("[data-card-health]");
  const cardAge = cardPart<HTMLElement>("[data-card-age]");
  const cardKills = cardPart<HTMLElement>("[data-card-kills]");
  const cardKillRows = [...card.querySelectorAll<HTMLElement>("[data-card-kills-row]")];
  const cardDeath = cardPart<HTMLElement>("[data-card-death]");
  const cardRings = cardPart<HTMLElement>("[data-card-rings]");
  const unitLabel = (def: number) => {
    const name = track?.info.unitDefs[def] ?? `Unit type ${def}`;
    return unitNames[name]?.label ?? name;
  };
  const ownerOf = (team: number) => owners[team] ?? `Team ${team + 1}`;
  const timeOf = (f: number) => clockTime((f - (track?.header.firstFrame ?? 0)) / (track?.header.framesPerSecond || 30));

  const select = (next: Selection | null) => {
    selected = next;
    drawn = -1;
    card.hidden = next === null || shown !== "units";
    if (!next || !track) {
      draw();
      return;
    }
    const name = track.info.unitDefs[next.def] ?? "";
    cardName.textContent = unitLabel(next.def);
    const picture = unitNames[name]?.picture ?? null;
    cardPicture.hidden = picture === null;
    if (picture === null) cardPicture.removeAttribute("src");
    else cardPicture.src = picture;
    // The rings it has, and a key to each beside a copy of its line. A track before recorder 6 has none.
    const type = track.info.unitTypes?.[next.def];
    cardRings.replaceChildren(
      ...RINGS.filter((r) => (type?.[r.key] ?? 0) > 0).map((r) => {
        const item = document.createElement("li");
        item.className = "flex items-center gap-2";
        const line = document.createElement("span");
        line.className = "w-5 shrink-0 border-t-2";
        line.style.borderColor = r.colour;
        line.style.borderStyle = r.dash.length === 0 ? "solid" : r.dash[0] <= 1 ? "dotted" : "dashed";
        line.setAttribute("aria-hidden", "true");
        item.append(line, `${r.label}, ${Math.round(type![r.key]).toLocaleString("en-GB")} elmos`);
        return item;
      }),
    );
    if (statsUrl && !statsAsked) {
      statsAsked = true;
      void loadStats(statsUrl).then(
        (file) => {
          kills = file.kills ?? null;
          killTypes = file.unitTypes?.name ?? [];
          drawn = -1;
          draw();
        },
        () => undefined,
      );
    }
    const serial = next.serial;
    void track.firstFrameOf(serial, windowOfFrame(track.header, frame)).then(
      (born) => {
        if (selected?.serial !== serial) return;
        selected.born = born;
        drawn = -1;
        draw();
      },
      () => undefined,
    );
    draw();
  };

  /** Fills the card for `frame`, and gives the selected unit's entry in the window, or -1 when it is not alive. */
  const fillCard = (w: TrackWindow, at: number): number => {
    if (!selected || !track) return -1;
    const { header } = track;
    const i = entryOf(w, selected.serial);
    if (i >= 0 && (w.unitFlags[i] & 2) === 0 && w.unitLast[i] < header.lastFrame) selected.died ??= w.unitLast[i];
    const born = selected.born;
    // The stats file's own row for the death, from the unit's first frame, when there is one.
    const deathRow = kills && born !== null ? deathOf(kills, selected.id, born) : null;
    const died = deathRow !== null && kills ? kills.frame[deathRow] : selected.died;
    const alive = i >= 0 && at >= w.unitFirst[i] && at <= w.unitLast[i];
    if (i < 0 && died === null && born !== null && at > born && !selected.seeking) {
      // Passed its death without playing through it, so look back for its last frame.
      selected.seeking = true;
      const serial = selected.serial;
      void track.lastFrameBefore(serial, w.index).then((last) => {
        if (selected?.serial !== serial) return;
        selected.seeking = false;
        if (last !== null && last < header.lastFrame) selected.died = last;
        drawn = -1;
        draw();
      }, () => undefined);
    }
    const team = i >= 0 ? teamAt(w, i, Math.min(Math.max(at, w.unitFirst[i]), w.unitLast[i])) : null;
    if (team !== null) {
      cardOwner.textContent = ownerOf(team);
      cardColour.style.background = styles.get(team)?.fill ?? "";
    }
    const notYet = born !== null && at < born;
    const dead = !alive && !notYet && died !== null && at >= died;
    const most = track.info.unitTypes?.[selected.def]?.health ?? 0;
    const health = alive ? healthAt(w, i, at) : null;
    cardHealth.textContent = notYet ? "Not made yet" : dead ? "Destroyed" : health === null ? "Not known" : most > 0 ? `${formatTotal(health * most)} of ${formatTotal(most)}` : `${Math.round(health * 100)}%`;
    const end = dead ? died! : at;
    cardAge.textContent = notYet ? `Made at ${timeOf(born!)}` : born === null ? "Working it out…" : clockTime(Math.max(end - born, 0) / header.framesPerSecond);
    const counted = kills !== null && born !== null;
    for (const el of cardKillRows) el.hidden = kills === null;
    if (counted) {
      const { count, metal } = killsAt(kills!, selected.id, born!, Math.min(at, died ?? at));
      cardKills.textContent = count === 0 ? "None" : `${count}, worth ${formatTotal(metal)} metal`;
    }
    cardDeath.hidden = !dead;
    if (dead) {
      const killer = deathRow !== null ? kills!.killerType[deathRow] : null;
      const killerTeam = deathRow !== null ? kills!.killerTeam[deathRow] : null;
      const killerName = killer === null ? null : (unitNames[killTypes[killer]]?.label ?? killTypes[killer] ?? null);
      cardDeath.textContent = `Died at ${timeOf(died!)}${killerName === null ? "." : `, killed by ${killerName}${killerTeam === null ? "" : ` of ${ownerOf(killerTeam)}`}.`}`;
    }
    return alive ? i : -1;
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
    const chosen = fillCard(w, drawn);
    const type = selected ? track.info.unitTypes?.[selected.def] : undefined;
    const rings = type ? RINGS.map((r) => ({ elmos: type[r.key], colour: r.colour, dash: r.dash })) : [];
    paint(ctx, track, w, drawn, styles, window.devicePixelRatio || 1, view, effects.checked, { bars: barsSwitch.checked, shields: shieldsSwitch.checked, cloak: cloakSwitch.checked }, drawings, { marks: iconSwitch.checked ? marks : null, sprites }, drawnMarks, chosen, rings, viewer);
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
    failed.hidden = mode !== "units" || !broken;
    card.hidden = mode !== "units" || selected === null;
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
  // The state switches (#912) are kept in the address too: `bars=off`, `shields=off`, and `cloak=on`, since cloak circles start off.
  for (const [input, key, off, on] of [[barsSwitch, "bars", "off", null], [shieldsSwitch, "shields", "off", null], [cloakSwitch, "cloak", null, "on"]] as const) {
    input.addEventListener("change", () => {
      const address = new URL(window.location.href);
      const value = input.checked ? on : off;
      if (value === null) address.searchParams.delete(key);
      else address.searchParams.set(key, value);
      history.replaceState(history.state, "", address);
      drawn = -1;
      draw();
    });
  }
  viewAs.addEventListener("change", () => {
    viewSide(viewAs.value === "" ? null : Number(viewAs.value));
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
  // A press that lifts where it went down, with no other finger, is a click that selects.
  let press: { id: number; x: number; y: number } | null = null;
  let still = false;
  canvas.addEventListener("pointerdown", (event) => {
    armed = true;
    press = pointers.size === 0 ? { id: event.pointerId, x: event.clientX, y: event.clientY } : null;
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
    still = event.type === "pointerup" && press?.id === event.pointerId && Math.hypot(event.clientX - press.x, event.clientY - press.y) <= CLICK_MOVE;
    press = null;
    if (pointers.size === 0) canvas.style.cursor = view.zoom > 1 ? "grab" : "";
  };
  canvas.addEventListener("pointermove", (event) => {
    if (press && (event.pointerId !== press.id || Math.hypot(event.clientX - press.x, event.clientY - press.y) > CLICK_MOVE)) press = null;
  });
  /** Selects the unit under a point of the page, or clears the selection over empty map. */
  const pickAt = (clientX: number, clientY: number) => {
    if (!track || shown !== "units") return;
    const w = track.peek(windowOfFrame(track.header, frame));
    if (!w) return;
    const box = canvas.getBoundingClientRect();
    const x = ((clientX - box.left) / (box.width || 1)) * canvas.width;
    const z = ((clientY - box.top) / (box.height || 1)) * canvas.height;
    const unit = pickUnit(drawnMarks, x, z, PICK_SLOP * (window.devicePixelRatio || 1));
    if (unit === null) {
      select(null);
      return;
    }
    if (selected?.serial === w.unitSerial[unit]) return;
    select({ serial: w.unitSerial[unit], id: w.unitId[unit], def: w.unitDef[unit], born: null, died: null, seeking: false });
  };
  // The second click of a double click leaves the selection as it is, since the double click resets the view.
  canvas.addEventListener("click", (event) => {
    if (still && event.detail <= 1) pickAt(event.clientX, event.clientY);
    still = false;
  });
  pick<HTMLButtonElement>("[data-card-close]")?.addEventListener("click", () => select(null));
  canvas.addEventListener("pointerup", lift);
  canvas.addEventListener("pointercancel", lift);
  canvas.addEventListener("dblclick", () => setView(WHOLE));

  // A link, such as a battle's on the Battles tab (#914), moves the clock and zooms to a box of the map.
  onSeek((seek) => {
    showMode("units");
    void open().then((opened) => {
      if (!opened) return;
      const { firstFrame, lastFrame } = opened.header;
      setPlaying(false);
      frame = Math.min(Math.max(seek.frame, firstFrame), lastFrame);
      // A scouting time shows the map as the side that scouted saw it.
      if (seek.side !== undefined && [...viewAs.options].some((o) => o.value === String(seek.side))) viewSide(seek.side);
      scrub.value = String(Math.round(frame));
      const { mapWidth, mapHeight } = opened.info;
      if (seek.box && mapWidth > 0 && mapHeight > 0) {
        const [minX, minZ, maxX, maxZ] = seek.box;
        setView(viewOfBox(minX / mapWidth, minZ / mapHeight, maxX / mapWidth, maxZ / mapHeight));
      }
      drawn = -1;
      draw();
    });
  });

  new ResizeObserver(() => {
    if (shown === "units") draw();
  }).observe(canvas);
}

for (const root of document.querySelectorAll<HTMLElement>("[data-replay-units]")) mount(root);
