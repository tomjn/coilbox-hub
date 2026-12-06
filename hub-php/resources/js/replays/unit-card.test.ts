import { expect, test } from "vitest";
import type { Kills } from "./stats";
import { deathOf, killsAt, pickUnit } from "./unit-card";

/** Unit 7 of team 0 kills at 100 and 200, loses its own team's unit at 150, and dies at 300. A later unit 7 kills at 400. */
const kills: Kills = {
  frame: [100, 150, 200, 300, 400],
  unit: [20, 21, 22, 7, 23],
  type: [0, 0, 1, 2, 0],
  team: [1, 0, 1, 0, 1],
  killer: [7, 7, 7, 30, 7],
  killerType: [2, 2, 2, 3, 2],
  killerTeam: [0, 0, 0, 1, 0],
  metal: [50, 60, 120, 400, 80],
};

test("a unit's kills at a frame count only kills at or before it", () => {
  expect(killsAt(kills, 7, 0, 99)).toEqual({ count: 0, metal: 0 });
  expect(killsAt(kills, 7, 0, 100)).toEqual({ count: 1, metal: 50 });
  expect(killsAt(kills, 7, 0, 199)).toEqual({ count: 1, metal: 50 });
  expect(killsAt(kills, 7, 0, 200)).toEqual({ count: 2, metal: 170 });
});

test("a kill of the killer's own team's unit is not counted", () => {
  expect(killsAt(kills, 7, 0, 160)).toEqual({ count: 1, metal: 50 });
});

test("kills before a unit was born belong to an earlier unit with its id", () => {
  expect(killsAt(kills, 7, 350, 500)).toEqual({ count: 1, metal: 80 });
});

test("a unit's death is the first loss of its id from when it was born", () => {
  expect(deathOf(kills, 7, 0)).toBe(3);
  expect(deathOf(kills, 7, 350)).toBeNull();
  expect(deathOf(kills, 20, 0)).toBe(0);
});

test("a click picks the mark it lands in, and the nearest centre where marks overlap", () => {
  const marks = [
    { unit: 1, x: 100, z: 100, reach: 20 },
    { unit: 2, x: 110, z: 100, reach: 3 },
  ];
  expect(pickUnit(marks, 111, 100, 2)).toBe(2);
  expect(pickUnit(marks, 90, 100, 2)).toBe(1);
  // Just past a small mark, within the slop.
  expect(pickUnit([{ unit: 3, x: 0, z: 0, reach: 3 }], 4.5, 0, 2)).toBe(3);
  expect(pickUnit([{ unit: 3, x: 0, z: 0, reach: 3 }], 6, 0, 2)).toBeNull();
  expect(pickUnit([], 0, 0, 2)).toBeNull();
});
