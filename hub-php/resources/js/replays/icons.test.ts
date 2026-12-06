import { expect, test } from "vitest";
import { growth, IconSprites, MOST_GROWTH, marksOf, unitClass, type Tint } from "./icons";
import type { UnitType } from "./track";

const type = (iconType: string, mobile: boolean, builder: boolean) => ({ iconType, mobile, builder }) as UnitType;

test("a unit whose icon type has a picture draws that icon, and one without draws its class's shape", () => {
  const types = [type("tank", true, false), type("factory", false, true), type("default", true, true)];
  const marks = marksOf(["tank1", "factory1", "builder1"], types, null, new Set(["tank"]));
  expect(marks).toEqual([
    { kind: "icon", type: "tank" },
    { kind: "shape", class: "building" },
    { kind: "shape", class: "builder" },
  ]);
});

test("a track without unit type facts takes icon types from the game's units, and keeps footprints otherwise", () => {
  const icons = { types: { tank: { size: 1, url: "t.webp" } }, units: { tank1: "tank" } };
  expect(marksOf(["tank1", "other"], null, icons, new Set(["tank"]))).toEqual([{ kind: "icon", type: "tank" }, { kind: "footprint" }]);
});

test("classes come from whether a unit type moves and builds", () => {
  expect(unitClass(type("x", false, false))).toBe("building");
  expect(unitClass(type("x", false, true))).toBe("building");
  expect(unitClass(type("x", true, true))).toBe("builder");
  expect(unitClass(type("x", true, false))).toBe("mobile");
});

test("icons grow more slowly than the map and stop growing", () => {
  expect(growth(1)).toBe(1);
  expect(growth(4)).toBe(2);
  expect(growth(16)).toBe(MOST_GROWTH);
});

test("each picture is tinted once for each colour and reused at every zoom", () => {
  const picture = {} as CanvasImageSource;
  const edges: number[] = [];
  const tint: Tint = (_p, edge, fill) => {
    edges.push(edge);
    return { fill } as unknown as CanvasImageSource;
  };
  const sprites = new IconSprites({ tank: 1.5 }, new Map([["tank", picture]]), tint);
  const red = sprites.sprite("tank", "#f00", 2);
  for (let i = 0; i < 5; i++) sprites.sprite("tank", "#f00", 2);
  sprites.sprite("tank", "#00f", 2);
  expect(sprites.sprite("tank", "#f00", 2)).toBe(red);
  expect(sprites.tinted).toBe(2);
  // Tinted at the largest it is drawn, so a zoomed in icon is never stretched.
  expect(edges[0]).toBe(Math.ceil(sprites.edge("tank", 100, 2)));
  expect(sprites.sprite("missing", "#f00", 2)).toBeNull();
});
