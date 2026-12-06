import { expect, test } from "vitest";
import { type ArmyFile, barsAt, tilesAt } from "./army-counts";

/**
 * Team 0 starts a commander (type 0) and builds two tanks (type 1). One tank
 * is lost at 60 and the other given to team 1 at 90. A third tank is still
 * being built from 60.
 */
const file: ArmyFile = {
  statsVersion: 2,
  firstFrame: 0,
  lastFrame: 120,
  framesPerSecond: 30,
  composition: {
    frame: [0, 0, 0, 0, 30, 30, 30, 30, 60, 60, 90, 90],
    team: [0, 0, 1, 1, 0, 0, 0, 0, 0, 0, 0, 1],
    type: [0, 0, 0, 0, 1, 1, 1, 1, 1, 1, 1, 1],
    why: [0, 1, 0, 1, 0, 1, 0, 1, 2, 0, 3, 4],
    built: [0, 1, 0, 1, 0, 1, 0, 1, -1, 0, -1, 1],
    building: [1, -1, 1, -1, 1, -1, 1, -1, 0, 1, 0, 0],
  },
  value: {
    step: 30,
    classes: ["economy", "offence", "builder"],
    teams: [0, 1],
    alive: {
      metal: [
        [[0, 0, 0, 0, 0], [0, 200, 100, 0, 0], [1000, 1000, 1000, 1000, 1000]],
        [[0, 0, 0, 0, 0], [0, 0, 0, 100, 100], [1000, 1000, 1000, 1000, 1000]],
      ],
    },
    production: { metal: [[0, 0, 50, 75, 100], [0, 0, 0, 0, 0]] },
  },
};

test("the tiles at a frame are a running sum of the composition", () => {
  const at60 = tilesAt(file, 60, [0, 1]);
  expect([...at60.get(0)!]).toEqual([[0, { alive: 1, building: 0, lost: 0 }], [1, { alive: 1, building: 1, lost: 1 }]]);
  expect([...at60.get(1)!]).toEqual([[0, { alive: 1, building: 0, lost: 0 }]]);
});

test("a unit given away moves to the other team's tiles on the frame it was given, and is no loss", () => {
  const at90 = tilesAt(file, 90, [0, 1]);
  expect(at90.get(0)!.get(1)).toEqual({ alive: 0, building: 1, lost: 1 });
  expect(at90.get(1)!.get(1)).toEqual({ alive: 1, building: 0, lost: 0 });
});

test("a team with no rows yet has no tiles", () => {
  expect(tilesAt(file, 0, [0, 1, 2]).get(2)!.size).toBe(0);
});

test("the bar splits value by class group, with production on its own", () => {
  expect(barsAt(file, 60, [0, 1]).get(0)).toEqual({ army: 100, economy: 0, other: 1000, production: 50 });
  expect(barsAt(file, 95, [0, 1]).get(1)).toEqual({ army: 100, economy: 0, other: 1000, production: 0 });
});
