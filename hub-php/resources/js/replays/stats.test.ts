import { expect, test, vi } from "vitest";
import { clockTime, onClock, tellClock } from "./clock";
import { figuresAt, formatTotal, type MatchStatsFile, onStatsSecond, shadeColour, shades } from "./stats";

/** Two teams with a commander each. Team 0's tank kills team 1's at frame 60, and team 0's other tank blows itself up at 90. */
const file: MatchStatsFile = {
  statsVersion: 2,
  firstFrame: 0,
  lastFrame: 120,
  framesPerSecond: 30,
  composition: {
    frame: [0, 0, 0, 0, 30, 30, 30, 30, 60, 90],
    team: [0, 0, 1, 1, 0, 0, 1, 1, 1, 0],
    built: [0, 1, 0, 1, 0, 1, 0, 1, -1, -1],
    building: [1, -1, 1, -1, 1, -1, 1, -1, 0, 0],
  },
  value: {
    step: 30,
    classes: ["economy", "defence", "offence", "builder"],
    teams: [0, 1],
    alive: {
      metal: [
        [[0, 0, 0, 0, 0], [0, 0, 0, 0, 0], [0, 200, 200, 100, 100], [1000, 1000, 1000, 1000, 1000]],
        [[0, 0, 0, 0, 0], [0, 0, 0, 0, 0], [0, 100, 0, 0, 0], [1000, 1000, 1000, 1000, 1000]],
      ],
    },
  },
  kills: { frame: [60, 90], team: [1, 0], killerTeam: [0, 0], metal: [100, 100] },
};

test("the figures at a frame are a running sum of the file", () => {
  const at = figuresAt(file, 60, [0, 1]);
  expect(at.get(0)).toEqual({ total: 1200, army: 200, economy: 0, other: 1000, units: 2, lost: 0, value_lost: 0, killed: 1, value_killed: 100 });
  expect(at.get(1)).toEqual({ total: 1000, army: 0, economy: 0, other: 1000, units: 1, lost: 1, value_lost: 100, killed: 0, value_killed: 0 });
});

test("a team's own unit is its loss and nobody's kill", () => {
  const at = figuresAt(file, 120, [0, 1]);
  expect(at.get(0)).toMatchObject({ units: 1, lost: 1, value_lost: 100, killed: 1, value_killed: 100 });
});

test("a frame past the samples reads the last one, and a version 1 file has no losses or kills", () => {
  const old: MatchStatsFile = { ...file, statsVersion: 1, kills: undefined };
  expect(figuresAt(old, 10_000, [0]).get(0)).toEqual({ total: 1100, army: 100, economy: 0, other: 1000, units: 1, lost: null, value_lost: null, killed: null, value_killed: null });
});

test("shading runs from the worst team to the best, and fewer losses are better", () => {
  expect(shades([2, 4, 6], false)).toEqual([0, 0.5, 1]);
  expect(shades([0, 3], true)).toEqual([1, 0]);
  expect(shades([5, 5], false)).toEqual([0, 0]);
  expect(shades([null, null], false)).toEqual([0, 0]);
  expect(shadeColour(0)).toBe("");
  expect(shadeColour(1)).toBe("rgb(16 185 129 / 0.35)");
});

test("totals are written as the server writes them", () => {
  expect([formatTotal(0), formatTotal(9999), formatTotal(12_345), formatTotal(1_200_000), formatTotal(1e15)]).toEqual(["0", "9,999", "12.3K", "1.2M", "1000T"]);
  expect([999_949, 999_950, 999_949_999, 999_950_000, 999_949_999_999, 999_950_000_000].map(formatTotal)).toEqual(["999.9K", "1M", "999.9M", "1B", "999.9B", "1T"]);
});

test("the clock reaches every listener with the frame", () => {
  // The tests run without a page, so the clock tells a stand in for it.
  vi.stubGlobal("document", new EventTarget());
  const listen = vi.fn();
  onClock(listen);
  tellClock(450);
  expect(listen).toHaveBeenCalledWith(450);
  expect(clockTime(75)).toBe("1:15");
  vi.unstubAllGlobals();
});

/** Lets the stats file arrive. */
const settle = () => new Promise((done) => setTimeout(done, 0));

test("a panel draws once for each second of match time, and each panel counts its own", async () => {
  vi.stubGlobal("document", new EventTarget());
  vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify(file))));
  const first = vi.fn();
  const second = vi.fn();
  onStatsSecond("/seconds", first);
  onStatsSecond("/seconds", second);
  tellClock(30);
  tellClock(45.5);
  await settle();
  expect(first).toHaveBeenCalledTimes(1);
  expect(second).toHaveBeenCalledTimes(1);
  expect(first).toHaveBeenLastCalledWith(file, 30, 1);
  tellClock(61.5);
  await settle();
  expect(first).toHaveBeenCalledTimes(2);
  expect(first).toHaveBeenLastCalledWith(file, 61.5, 2);
  vi.unstubAllGlobals();
});

test("a stats file that cannot be read never draws", async () => {
  vi.stubGlobal("document", new EventTarget());
  vi.stubGlobal("fetch", vi.fn(async () => new Response("", { status: 404 })));
  const draw = vi.fn();
  onStatsSecond("/missing", draw);
  tellClock(30);
  await settle();
  expect(draw).not.toHaveBeenCalled();
  vi.unstubAllGlobals();
});
