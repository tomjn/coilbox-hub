import { expect, test } from "vitest";
import { activeAt, type BattlesPart, lanesOf } from "./battle-lanes";

const part = (spans: [number, number][]): BattlesPart => ({
  start: spans.map(([s]) => s),
  end: spans.map(([, e]) => e),
  minX: spans.map(() => 0),
  minZ: spans.map(() => 0),
  maxX: spans.map(() => 1),
  maxZ: spans.map(() => 1),
});

test("battles apart in time share the top lane", () => {
  expect(lanesOf(part([[0, 100], [200, 300], [301, 400]]))).toEqual([0, 0, 0]);
});

test("a battle inside a longer one goes in the next lane, and a lane is reused once it is free", () => {
  // The Beyond All Reason benchmark's long battle from frame 48600 to 81899, with shorter ones inside it.
  const battles = part([[42750, 48599], [48600, 81899], [51300, 51749], [58050, 71582], [67500, 69299], [71882, 72449]]);
  expect(lanesOf(battles)).toEqual([0, 0, 1, 1, 2, 1]);
});

test("the battles going on at a frame include their first and last frames", () => {
  const battles = part([[100, 200], [150, 300]]);
  expect(activeAt(battles, 99)).toEqual([]);
  expect(activeAt(battles, 100)).toEqual([0]);
  expect(activeAt(battles, 200)).toEqual([0, 1]);
  expect(activeAt(battles, 301)).toEqual([]);
});
