import { expect, test } from "vitest";
import { clampView, MAX_ZOOM, panBy, toBox, WHOLE, zoomAbout } from "./view";

test("the map point under the pointer stays under it after a zoom", () => {
  const pointer = { x: 0.3, y: 0.7 };
  let view = WHOLE;
  for (const factor of [2, 1.5, 3, 0.5]) {
    const under = { x: view.x + pointer.x / view.zoom, y: view.y + pointer.y / view.zoom };
    view = zoomAbout(view, pointer.x, pointer.y, factor);
    const at = toBox(view, under.x, under.y);
    expect(at.x).toBeCloseTo(pointer.x, 10);
    expect(at.y).toBeCloseTo(pointer.y, 10);
  }
});

test("zoom stays between the whole map and the largest zoom", () => {
  expect(zoomAbout(WHOLE, 0.5, 0.5, 0.25)).toEqual(WHOLE);
  expect(zoomAbout(WHOLE, 0.5, 0.5, 1000).zoom).toBe(MAX_ZOOM);
});

test("a zoom near the edge keeps the view inside the map", () => {
  const view = zoomAbout({ zoom: 4, x: 0, y: 0 }, 0, 0, 0.5);
  expect(view).toEqual({ zoom: 2, x: 0, y: 0 });
});

test("the view cannot be panned past the map's edge", () => {
  const view = { zoom: 2, x: 0.25, y: 0.25 };
  expect(panBy(view, 10, -10)).toEqual({ zoom: 2, x: 0, y: 0.5 });
  expect(panBy(view, 0.2, 0.1)).toEqual({ zoom: 2, x: 0.15, y: 0.2 });
  expect(panBy(WHOLE, 0.3, 0.3)).toEqual(WHOLE);
});

test("clampView pulls a view back inside the map", () => {
  expect(clampView({ zoom: 0.5, x: 0.4, y: -1 })).toEqual(WHOLE);
  expect(clampView({ zoom: 4, x: 0.9, y: 0.1 })).toEqual({ zoom: 4, x: 0.75, y: 0.1 });
});
