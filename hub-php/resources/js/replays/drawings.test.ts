import { expect, test, vi } from "vitest";
import { type Drawing, drawingsAt, paintDrawings } from "./drawings";

const point: Drawing = { frame: 300, until: null, colour: "#ff0000", kind: "point", x1: 1000, z1: 1000, x2: null, z2: null, label: "Push here" };
const line: Drawing = { frame: 600, until: 900, colour: "#00ff00", kind: "line", x1: 3000, z1: 3000, x2: 4000, z2: 4000, label: null };

test("a drawing shows from its frame until the frame an erase took it off", () => {
  expect(drawingsAt([point, line], 299)).toEqual([]);
  expect(drawingsAt([point, line], 300)).toEqual([point]);
  expect(drawingsAt([point, line], 600)).toEqual([point, line]);
  expect(drawingsAt([point, line], 899)).toEqual([point, line]);
  expect(drawingsAt([point, line], 900)).toEqual([point]);
});

function fakeContext() {
  return {
    save: vi.fn(), restore: vi.fn(), beginPath: vi.fn(), moveTo: vi.fn(), lineTo: vi.fn(), stroke: vi.fn(),
    arc: vi.fn(), fill: vi.fn(), strokeText: vi.fn(), fillText: vi.fn(),
  };
}

test("drawings are placed by the map's scale and offset, as the units are", () => {
  const ctx = fakeContext();
  paintDrawings(ctx as unknown as CanvasRenderingContext2D, [point, line], 700, { sx: 0.1, sz: 0.2, ox: 50, oz: 20, pixelRatio: 2 });

  // The line twice, its dark edge then its colour.
  expect(ctx.moveTo.mock.calls).toEqual([[250, 580], [250, 580]]);
  expect(ctx.lineTo.mock.calls).toEqual([[350, 780], [350, 780]]);
  expect(ctx.arc.mock.calls).toEqual([[50, 180, 8, 0, Math.PI * 2]]);
  expect(ctx.fillText.mock.calls).toEqual([["Push here", 64, 180]]);
});

test("a point with no label draws no text, and nothing is drawn before the first drawing", () => {
  const ctx = fakeContext();
  paintDrawings(ctx as unknown as CanvasRenderingContext2D, [{ ...point, label: null }], 300, { sx: 1, sz: 1, ox: 0, oz: 0, pixelRatio: 1 });
  expect(ctx.arc).toHaveBeenCalledTimes(1);
  expect(ctx.fillText).not.toHaveBeenCalled();

  const before = fakeContext();
  paintDrawings(before as unknown as CanvasRenderingContext2D, [point], 10, { sx: 1, sz: 1, ox: 0, oz: 0, pixelRatio: 1 });
  expect(before.save).not.toHaveBeenCalled();
});
