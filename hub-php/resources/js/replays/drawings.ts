/**
 * What players drew on the map (#899), as `MapDrawings::forMap` gives it: each
 * point or line in its player's colour, on the map from its frame until an
 * erase took it off. Positions are in elmos.
 */
export interface Drawing {
  frame: number;
  /** The frame an erase took it off, or null when nothing did. */
  until: number | null;
  colour: string;
  kind: "point" | "line";
  x1: number;
  z1: number;
  x2: number | null;
  z2: number | null;
  /** A point's label. Null for a line, an empty label or one a moderator hid. */
  label: string | null;
}

/** The map's scale and offset in canvas pixels, as the units are drawn. */
export interface Placing {
  sx: number;
  sz: number;
  ox: number;
  oz: number;
  pixelRatio: number;
}

const EDGE = "rgba(9, 13, 22, 0.9)";
/** Sizes in CSS pixels, chosen by eye. */
const LINE_WIDTH = 2;
const POINT_RADIUS = 4;
const LABEL_SIZE = 11;

/** The drawings on the map at `frame`, in the order they were drawn. */
export function drawingsAt(drawings: readonly Drawing[], frame: number): Drawing[] {
  return drawings.filter((d) => d.frame <= frame && (d.until === null || frame < d.until));
}

/** Draws the drawings on the map at `frame` over the units. */
export function paintDrawings(ctx: CanvasRenderingContext2D, drawings: readonly Drawing[], frame: number, at: Placing): void {
  const shown = drawingsAt(drawings, frame);
  if (shown.length === 0) return;
  const r = at.pixelRatio;
  const x = (elmos: number) => elmos * at.sx - at.ox;
  const z = (elmos: number) => elmos * at.sz - at.oz;
  ctx.save();
  ctx.globalAlpha = 1;
  ctx.lineCap = "round";
  ctx.lineJoin = "round";

  // A dark edge under each line, so a line shows on any part of the map.
  for (const pass of [EDGE, null]) {
    for (const d of shown) {
      if (d.kind !== "line" || d.x2 === null || d.z2 === null) continue;
      ctx.beginPath();
      ctx.moveTo(x(d.x1), z(d.z1));
      ctx.lineTo(x(d.x2), z(d.z2));
      ctx.strokeStyle = pass ?? d.colour;
      ctx.lineWidth = (pass ? LINE_WIDTH + 2 : LINE_WIDTH) * r;
      ctx.stroke();
    }
  }

  ctx.font = `600 ${LABEL_SIZE * r}px system-ui, sans-serif`;
  ctx.textBaseline = "middle";
  for (const d of shown) {
    if (d.kind !== "point") continue;
    const px = x(d.x1);
    const pz = z(d.z1);
    ctx.beginPath();
    ctx.arc(px, pz, POINT_RADIUS * r, 0, Math.PI * 2);
    ctx.fillStyle = d.colour;
    ctx.fill();
    ctx.lineWidth = 1.5 * r;
    ctx.strokeStyle = EDGE;
    ctx.stroke();
    if (d.label) {
      const lx = px + (POINT_RADIUS + 3) * r;
      ctx.lineWidth = 3 * r;
      ctx.strokeStyle = EDGE;
      ctx.strokeText(d.label, lx, pz);
      ctx.fillStyle = d.colour;
      ctx.fillText(d.label, lx, pz);
    }
  }
  ctx.restore();
}
