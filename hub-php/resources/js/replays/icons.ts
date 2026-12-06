/**
 * The unit map's icons (#904), as Coilbox's `replayMapView/icons.ts`: each unit
 * as its game's icon in its team's colour. A unit whose icon has no picture on
 * the hub is drawn as a shape for its class, worked out from the unit type's
 * facts in the track. A unit of a track with no facts keeps its footprint.
 *
 * Tinting a picture for every unit on every frame is slow, so each picture is
 * tinted once for each colour, at the largest size it is ever drawn, and drawn
 * smaller from there.
 */
import type { UnitType } from "./track";

/** The game's icons as the replay page gives them: each icon type with a picture, and each unit's icon type. */
export interface GameIcons {
  types: Record<string, { size: number; url: string }>;
  units: Record<string, string>;
}

/** How wide an icon of type size 1 is, in CSS pixels, and the least any icon is. Coilbox's `ICON_EDGE` and `LEAST_ICON_EDGE`. */
export const ICON_EDGE = 10;
export const LEAST_ICON_EDGE = 8;
/**
 * Icons grow as the square root of the zoom, slower than the map, and stop at
 * `MOST_GROWTH` times their size, reached at a zoom of 9. So a zoomed out army
 * stays readable and a zoomed in one does not hide the map. Chosen by eye.
 */
export const MOST_GROWTH = 3;
/** A class shape's edge in CSS pixels before it grows. A building is the larger, as it is in the game. Chosen by eye. */
export const SHAPE_EDGE = { building: 9, builder: 8, aircraft: 8, mobile: 6 } as const;

export type UnitClass = keyof typeof SHAPE_EDGE;

/** The parts of a canvas path a class shape is drawn with. */
export type ShapePath = Pick<CanvasPath, "moveTo" | "lineTo" | "arc" | "rect" | "closePath">;

/** How far a class shape reaches from its centre, in canvas pixels, at `grown` canvas pixels a CSS pixel. */
export function shapeReach(cls: UnitClass, grown: number): number {
  const h = (SHAPE_EDGE[cls] / 2) * grown;
  return cls === "builder" || cls === "aircraft" ? h * Math.SQRT2 : h;
}

/**
 * Adds a class shape at (x, z) to `path`. A building is a square, a builder a
 * diamond, an aircraft a triangle pointing the way it faces, along (fx, fz) of
 * length 1, and any other mobile unit a circle. Only the triangle turns.
 */
export function traceShape(path: ShapePath, cls: UnitClass, x: number, z: number, grown: number, fx: number, fz: number): void {
  const h = (SHAPE_EDGE[cls] / 2) * grown;
  const d = shapeReach(cls, grown);
  if (cls === "building") path.rect(x - h, z - h, h * 2, h * 2);
  else if (cls === "builder") {
    path.moveTo(x, z - d);
    path.lineTo(x + d, z);
    path.lineTo(x, z + d);
    path.lineTo(x - d, z);
    path.closePath();
  } else if (cls === "aircraft") {
    // Long and narrow, so the way it points reads at the map's smallest sizes. Chosen by eye.
    const back = d * 0.6;
    const side = d * 0.5;
    path.moveTo(x + fx * d, z + fz * d);
    path.lineTo(x - fx * back - fz * side, z - fz * back + fx * side);
    path.lineTo(x - fx * back + fz * side, z - fz * back - fx * side);
    path.closePath();
  } else {
    path.moveTo(x + h, z);
    path.arc(x, z, h, 0, Math.PI * 2);
  }
}

/** What a unit is drawn as: its icon, the shape for its class, or its footprint when the track says nothing of it. */
export type Mark = { kind: "icon"; type: string } | { kind: "shape"; class: UnitClass } | { kind: "footprint" };

/** How much an icon grows at `zoom`. */
export function growth(zoom: number): number {
  return Math.min(Math.sqrt(Math.max(zoom, 1)), MOST_GROWTH);
}

/** An icon's edge in CSS pixels for an icon type of this `size`, before it grows. */
export function iconEdge(size: number): number {
  return Math.max(LEAST_ICON_EDGE, ICON_EDGE * (size > 0 ? size : 1));
}

/**
 * A unit type's class. A factory builds without moving, and is a building. A
 * flying builder is an aircraft, as it moves like one. A track from before
 * recorder version 9 does not say what flies, so its aircraft are mobile units.
 */
export function unitClass(type: UnitType): UnitClass {
  if (!type.mobile) return "building";
  if (type.canFly) return "aircraft";
  return type.builder ? "builder" : "mobile";
}

/**
 * Each unit definition's mark, in the order of the track's `unitDefs`. The
 * icon type comes from the track's facts, or from the game's list of units
 * for a track without them. `loaded` holds the icon types whose picture is
 * ready to draw.
 */
export function marksOf(unitDefs: readonly string[], unitTypes: readonly UnitType[] | null, icons: GameIcons | null, loaded: ReadonlySet<string>): Mark[] {
  return unitDefs.map((name, def) => {
    const fact = unitTypes?.[def];
    const type = fact?.iconType ?? icons?.units[name];
    if (type !== undefined && loaded.has(type)) return { kind: "icon", type };
    return fact ? { kind: "shape", class: unitClass(fact) } : { kind: "footprint" };
  });
}

/** Makes one picture in one colour, `edge` pixels across. */
export type Tint = (picture: CanvasImageSource, edge: number, fill: string) => CanvasImageSource | null;

/** The picture multiplied by `fill`, which is how the engine tints an icon, then cut back to the picture's shape. Coilbox's `tintOnCanvas` without the halo. */
export const tintOnCanvas: Tint = (picture, edge, fill) => {
  const out = document.createElement("canvas");
  out.width = edge;
  out.height = edge;
  const g = out.getContext("2d");
  if (!g) return null;
  g.fillStyle = fill;
  g.fillRect(0, 0, edge, edge);
  g.globalCompositeOperation = "multiply";
  g.drawImage(picture, 0, 0, edge, edge);
  g.globalCompositeOperation = "destination-in";
  g.drawImage(picture, 0, 0, edge, edge);
  return out;
};

/**
 * The tinted pictures. `sprite` tints a picture the first time it is asked
 * for in a colour, at its largest edge for `pixelRatio`, and gives the same
 * one after. `tinted` counts the tints, for the tests.
 */
export class IconSprites {
  private readonly cache = new Map<string, CanvasImageSource | null>();
  tinted = 0;

  constructor(
    private readonly sizes: Readonly<Record<string, number>>,
    private readonly pictures: ReadonlyMap<string, CanvasImageSource>,
    private readonly tint: Tint = tintOnCanvas,
  ) {}

  /** The edge in canvas pixels to draw an icon of `type` at, at `zoom`. */
  edge(type: string, zoom: number, pixelRatio: number): number {
    return iconEdge(this.sizes[type] ?? 1) * growth(zoom) * pixelRatio;
  }

  sprite(type: string, fill: string, pixelRatio: number): CanvasImageSource | null {
    const picture = this.pictures.get(type);
    if (!picture) return null;
    const key = `${type}|${fill}|${pixelRatio}`;
    let sprite = this.cache.get(key);
    if (sprite === undefined) {
      sprite = this.tint(picture, Math.ceil(iconEdge(this.sizes[type] ?? 1) * MOST_GROWTH * pixelRatio), fill);
      this.tinted++;
      this.cache.set(key, sprite);
    }
    return sprite;
  }
}
