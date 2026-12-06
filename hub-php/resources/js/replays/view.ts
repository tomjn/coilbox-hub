/**
 * The unit map's zoom and pan (#909). Places are fractions of the map, 0 at
 * the top left corner and 1 at the bottom right, on the map and in its box
 * alike. `zoom` is how many times larger than the whole map the view draws,
 * and `x`, `y` is the map point at the box's top left corner.
 */
export interface View {
  zoom: number;
  x: number;
  y: number;
}

/** The largest zoom. At 16 times a 16 elmo footprint on a 16384 elmo wide map in a 576 pixel box is 9 pixels across. */
export const MAX_ZOOM = 16;

export const WHOLE: View = { zoom: 1, x: 0, y: 0 };

const within = (value: number, zoom: number) => Math.min(Math.max(value, 0), 1 - 1 / zoom);

/** Keeps the zoom between the whole map and `MAX_ZOOM`, and the view inside the map's edge. */
export function clampView(view: View): View {
  const zoom = Math.min(Math.max(view.zoom, 1), MAX_ZOOM);
  return { zoom, x: within(view.x, zoom), y: within(view.y, zoom) };
}

/** Zooms by `factor` about the box point `sx`, `sy`, so the map point under it stays under it unless the edge stops it. */
export function zoomAbout(view: View, sx: number, sy: number, factor: number): View {
  const zoom = Math.min(Math.max(view.zoom * factor, 1), MAX_ZOOM);
  const px = view.x + sx / view.zoom;
  const py = view.y + sy / view.zoom;
  return clampView({ zoom, x: px - sx / zoom, y: py - sy / zoom });
}

/** Moves the map by `dx`, `dy` of the box, as a drag does. */
export function panBy(view: View, dx: number, dy: number): View {
  return clampView({ zoom: view.zoom, x: view.x - dx / view.zoom, y: view.y - dy / view.zoom });
}

/** Where the map point `px`, `py` is in the box. */
export function toBox(view: View, px: number, py: number): { x: number; y: number } {
  return { x: (px - view.x) * view.zoom, y: (py - view.y) * view.zoom };
}

/**
 * The view that fits a box of the map, given as fractions of the map like
 * every other place here. The box fills the shorter way of the view, centred,
 * up to `MAX_ZOOM`, and the view stays inside the map's edge.
 */
export function viewOfBox(left: number, top: number, right: number, bottom: number): View {
  const span = Math.max(right - left, bottom - top);
  const zoom = Math.min(Math.max(span > 0 ? 1 / span : MAX_ZOOM, 1), MAX_ZOOM);
  return clampView({ zoom, x: (left + right) / 2 - 0.5 / zoom, y: (top + bottom) / 2 - 0.5 / zoom });
}
