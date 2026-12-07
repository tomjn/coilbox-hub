import { expect, test } from "vitest";
import { chunkOf } from "./test-chunks";
import { readWindow, type TrackHeader } from "./track";
import { seenAs, sidesOf } from "./view-as";

const header: TrackHeader = { recorderVersion: 11, framesPerSecond: 30, firstFrame: 0, lastFrame: 1800, windowLength: 900, windowCount: 2, positionShift: 3, velocityShift: 6, rotationBits: 13, headerSize: 96, infoBlock: 0, infoLength: 0, featuresBlock: 0, featuresLength: 0 };

/**
 * Window 1 with three units. Unit 0 is team 0's, on side 0. Unit 1 is team 1's,
 * on side 1: side 0 has it on radar from frame 910, in sight from 920, and
 * loses it on 930. Unit 2, team 2's on side 1, side 0 never sees.
 */
const window = (recorderVersion = 11) =>
  readWindow(
    chunkOf({
      2: Uint32Array.of(7, 8, 9),
      4: Uint8Array.of(0, 1, 2),
      6: Uint16Array.of(0, 0, 0),
      7: Uint16Array.of(900, 900, 900),
      9: Uint16Array.of(1, 4, 1),
      32: Uint16Array.of(0, 0, 10, 10, 10, 0),
      52: Uint8Array.of(1, 1, 1, 1, 1, 1),
      53: Uint8Array.of(0, 1, 0, 0, 0, 1),
      54: Uint8Array.of(3, 3, 2, 3, 0, 3),
    }),
    { ...header, recorderVersion },
    1,
  );
const allyOf = new Map([
  [0, 0],
  [1, 1],
  [2, 1],
]);

test("a unit the chosen side cannot see is not drawn, and one it has on radar only is a dot", () => {
  const w = window();
  expect([900, 910, 920, 930].map((frame) => seenAs(w, 1, frame, 0, allyOf))).toEqual(["hidden", "radar", "unit", "hidden"]);
  expect(seenAs(w, 2, 1000, 0, allyOf)).toBe("hidden");
  // A side sees its own units, and everyone sees every unit.
  expect(seenAs(w, 0, 1000, 0, allyOf)).toBe("unit");
  expect([seenAs(w, 1, 900, 1, allyOf), seenAs(w, 2, 900, 1, allyOf)]).toEqual(["unit", "unit"]);
  expect([0, 1, 2].map((unit) => seenAs(w, unit, 900, null, allyOf))).toEqual(["unit", "unit", "unit"]);
});

test("a track with no sight shows every unit to every side", () => {
  const w = window(10);
  expect([0, 1, 2].map((unit) => seenAs(w, unit, 900, 0, allyOf))).toEqual(["unit", "unit", "unit"]);
});

test("the sides to view as are named by team number and players, leaving out a team with no owner", () => {
  const colour: [number, number, number] = [0, 0, 0];
  const teams = [
    { id: 0, allyTeam: 1, colour },
    { id: 1, allyTeam: 0, colour },
    { id: 2, allyTeam: 1, colour },
    { id: 3, allyTeam: 2, colour },
  ];
  expect(sidesOf(teams, { 0: "Ann", 1: "Bo", 2: "Cy" })).toEqual([
    { side: 0, label: "Team 1: Bo" },
    { side: 1, label: "Team 2: Ann, Cy" },
  ]);
});
