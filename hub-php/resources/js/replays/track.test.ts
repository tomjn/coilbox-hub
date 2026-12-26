import { expect, test } from "vitest";
import { readFileSync } from "node:fs";
import { inflateSync } from "node:zlib";
import { chunkOf, type Written } from "./test-chunks";
import { buildAt, entryOf, flagsAt, healthAt, shieldAt, Sight, sightAt, stockpileAt, UnitState, type ExplosionMark, type Fetcher, forEachAliveProjectile, forEachAliveUnit, forEachExplosion, httpFetcher, projectileAt, readColumns, readHeader, readInfo, readWindow, type ShotPlace, TargetKind, type TargetMark, targetAt, teamAt, Track, TrackError, type TrackHeader, transformAt, type UnitPlace, windowOfFrame } from "./track";

// `sf-tumult.cbtrack` is the track Coilbox recorded of `sf-tumult.sdfz`, and
// `sf-tumult.events.jsonl` the log its analysis wrote of the same match, so
// the two say where the same units were.
const bytes = readFileSync(new URL("../../../tests/Fixtures/replays/sf-tumult.cbtrack", import.meta.url));
const file = bytes.buffer.slice(bytes.byteOffset, bytes.byteOffset + bytes.byteLength) as ArrayBuffer;
const inflate = async (chunk: Uint8Array) => {
  const out = inflateSync(chunk);
  return out.buffer.slice(out.byteOffset, out.byteOffset + out.byteLength) as ArrayBuffer;
};

/** Serves the file and records each range asked for. */
function served(): { fetcher: Fetcher; ranges: [number, number][] } {
  const ranges: [number, number][] = [];
  return {
    ranges,
    fetcher: async (start, end) => {
      ranges.push([start, end]);
      return file.slice(start, end + 1);
    },
  };
}

test("the header, teams and map are read from the real track", async () => {
  const track = await Track.open(served().fetcher, inflate);

  expect(track.header).toMatchObject({ recorderVersion: 5, framesPerSecond: 30, firstFrame: 0, lastFrame: 15054, windowLength: 900, windowCount: 17, positionShift: 3, rotationBits: 13 });
  // Team 2 is Gaia, the log's `gaiaTeam`, on an ally team of its own.
  expect(track.info.teams.map((t) => [t.id, t.allyTeam])).toEqual([[0, 0], [1, 1], [2, 2]]);
  expect([track.info.mapWidth, track.info.mapHeight]).toEqual([7168, 7168]);
  expect(track.info.footprintAcross?.length).toBe(track.info.unitDefs.length);
});

test("opening reads the header, index, info and features, and a window is one more range", async () => {
  const { fetcher, ranges } = served();
  const track = await Track.open(fetcher, inflate);
  expect(ranges.length).toBe(3);
  expect(track.features.count).toBe(36);

  await track.window(4);
  await track.window(4);
  expect(ranges.length).toBe(4);
  // Nothing read is past the window asked for.
  expect(Math.max(...ranges.map(([, end]) => end))).toBeLessThan(file.byteLength - 1);
});

test("a unit is where the analysis log says it was", async () => {
  const track = await Track.open(served().fetcher, inflate);
  // `start_unit_position` at frame 3120: team 0's start unit at (588.0, 5954.7).
  const frame = 3120;
  const w = await track.window(windowOfFrame(track.header, frame));
  const place: UnitPlace = { x: 0, z: 0, fx: 0, fz: 0 };
  let nearest = Infinity;
  forEachAliveUnit(w, frame, (unit) => {
    if (teamAt(w, unit, frame) !== 0 || !transformAt(w, unit, frame, place)) return;
    nearest = Math.min(nearest, Math.hypot(place.x - 588.0, place.z - 5954.7));
  });
  // The log rounds to a tenth of an elmo and the track keeps within half an elmo.
  expect(nearest).toBeLessThan(0.7);
});

test("every unit alive in every window has a place on the map and a build progress", async () => {
  const track = await Track.open(served().fetcher, inflate);
  const place: UnitPlace = { x: 0, z: 0, fx: 0, fz: 0 };
  let seen = 0;
  for (let k = 0; k < track.header.windowCount; k++) {
    const w = await track.window(k);
    const frame = Math.floor((w.startFrame + w.endFrame) / 2);
    forEachAliveUnit(w, frame, (unit) => {
      expect(transformAt(w, unit, frame, place)).toBe(true);
      expect(place.x).toBeGreaterThanOrEqual(0);
      expect(place.x).toBeLessThanOrEqual(7168);
      expect(place.z).toBeGreaterThanOrEqual(0);
      expect(place.z).toBeLessThanOrEqual(7168);
      expect(Math.hypot(place.fx, place.fz)).toBeLessThanOrEqual(1.0001);
      const build = buildAt(w, unit, frame);
      expect(build).toBeGreaterThanOrEqual(0);
      expect(build).toBeLessThanOrEqual(1);
      seen++;
    });
  }
  expect(seen).toBeGreaterThan(17);
});

test("a shot is decoded with its keys and follows the curve between them", async () => {
  const track = await Track.open(served().fetcher, inflate);
  // The track's first shot, in window 13: one weapon's round with a key at each end, 21 frames apart.
  const w = await track.window(13);
  const keys = [w.projectileKeyStart[0], w.projectileKeyStart[1]];
  expect([w.projectileWeapon[0], w.projectileFirst[0], w.projectileLast[0]]).toEqual([0, 12445, 12466]);
  expect([...w.shotFrame.subarray(keys[0], keys[1])]).toEqual([12445, 12466]);
  expect([...w.shotX.subarray(keys[0], keys[1])]).toEqual([6522.875, 6458.75]);
  expect([...w.shotZ.subarray(keys[0], keys[1])]).toEqual([4298, 3741.875]);
  expect(w.shotVz[keys[0]]).toBeCloseTo(-26.48, 2);

  // The keys' velocities carry it the 556 elmos between them, so halfway it is about halfway.
  const shot: ShotPlace = { x: 0, z: 0, vx: 0, vz: 0 };
  expect(projectileAt(w, 0, 12455, shot)).toBe(true);
  expect(shot.z).toBeCloseTo(4298 - 10 * 26.48, 0);
  expect(shot.vz).toBeCloseTo(-26.48, 2);
  expect(projectileAt(w, 0, 12466, shot)).toBe(true);
  expect([shot.x, shot.z]).toEqual([6458.75, 3741.875]);

  const flying: number[] = [];
  forEachAliveProjectile(w, 12455, (i) => flying.push(i));
  expect(flying).toContain(0);
});

test("every shot in every window has a key at each end, inside the map", async () => {
  const track = await Track.open(served().fetcher, inflate);
  let shots = 0;
  for (let k = 0; k < track.header.windowCount; k++) {
    const w = await track.window(k);
    for (let i = 0; i < w.projectileCount; i++) {
      const [a, b] = [w.projectileKeyStart[i], w.projectileKeyStart[i + 1] - 1];
      expect(w.shotFrame[a]).toBe(w.projectileFirst[i]);
      expect(w.shotFrame[b]).toBe(w.projectileLast[i]);
      expect(w.shotX[a]).toBeGreaterThanOrEqual(-500);
      expect(w.shotX[a]).toBeLessThanOrEqual(7168 + 500);
      shots++;
    }
  }
  // A shot that crosses a window's edge is in both windows, so this is at least the header's 163.
  expect(shots).toBeGreaterThanOrEqual(163);
});

test("features are read with their frames and places", async () => {
  const track = await Track.open(served().fetcher, inflate);
  const { features } = track;
  expect(features.count).toBe(36);
  // The first is the map's own, there from the first frame to the last.
  expect([features.first[0], features.last[0], features.x[0], features.z[0]]).toEqual([0, 15054, 3804, 3748]);
  for (let i = 0; i < features.count; i++) {
    expect(features.first[i]).toBeLessThanOrEqual(features.last[i]);
    expect(features.x[i]).toBeGreaterThanOrEqual(0);
    expect(features.x[i]).toBeLessThanOrEqual(7168);
    expect(features.z[i]).toBeGreaterThanOrEqual(0);
    expect(features.z[i]).toBeLessThanOrEqual(7168);
  }
  // Three appeared during the match, which the map draws as wrecks.
  expect([...features.first].filter((first) => first > track.header.firstFrame).length).toBe(3);
});

test("a shot's landing is an explosion for the frames after it, where it landed", async () => {
  const track = await Track.open(served().fetcher, inflate);
  const w = await track.window(13);
  const seen: ExplosionMark[] = [];
  const collect = (frame: number) => {
    seen.length = 0;
    forEachExplosion(w, undefined, frame, 12, (e) => seen.push({ ...e }));
  };
  collect(12466);
  expect(seen.some((e) => !e.death && e.x === 6458.75)).toBe(false);
  collect(12467);
  expect(seen).toContainEqual({ x: 6458.75, z: 3741.875, age: 1, death: false });
  collect(12478);
  expect(seen).toContainEqual({ x: 6458.75, z: 3741.875, age: 12, death: false });
  collect(12479);
  expect(seen.some((e) => !e.death && e.x === 6458.75)).toBe(false);
});

test("a unit's death is an explosion, and one still there at the end is not", async () => {
  const track = await Track.open(served().fetcher, inflate);
  const last = await track.window(track.header.windowCount - 1);
  const deaths: ExplosionMark[] = [];
  forEachExplosion(last, undefined, last.endFrame, last.endFrame, (e) => {
    if (e.death) deaths.push({ ...e });
  });
  let ended = 0;
  for (let i = 0; i < last.unitCount; i++) if (last.unitLast[i] < last.endFrame) ended++;
  expect(ended).toBeGreaterThan(0);
  expect(deaths.length).toBe(ended);
});

test("only the last three windows asked for stay decoded", async () => {
  const track = await Track.open(served().fetcher, inflate);
  for (const k of [0, 1, 2, 3]) await track.window(k);
  expect([0, 1, 2, 3].map((k) => track.peek(k) !== undefined)).toEqual([false, true, true, true]);
});

test("every unit alive has a health from 0 to 1, and its engine id", async () => {
  const track = await Track.open(served().fetcher, inflate);
  const w = await track.window(8);
  const frame = Math.floor((w.startFrame + w.endFrame) / 2);
  let seen = 0;
  forEachAliveUnit(w, frame, (unit) => {
    const health = healthAt(w, unit, frame)!;
    expect(health).toBeGreaterThanOrEqual(0);
    expect(health).toBeLessThanOrEqual(1);
    expect(w.unitId[unit]).toBeGreaterThan(0);
    seen++;
  });
  expect(seen).toBeGreaterThan(0);
});

test("a unit's first and last frames are found through the windows it lived in", async () => {
  const track = await Track.open(served().fetcher, inflate);
  // The first unit of the match lives from the first window on.
  const first = await track.window(0);
  const serial = first.unitSerial[0];
  let lastWindow = 0;
  let lastFrame = first.unitLast[0];
  for (let k = 1; k < track.header.windowCount; k++) {
    const w = await track.window(k);
    const i = entryOf(w, serial);
    if (i < 0) break;
    lastWindow = k;
    lastFrame = w.unitLast[i];
  }
  expect(lastWindow).toBeGreaterThan(0);
  // Found from a window that is no longer decoded, without decoding it again.
  expect(track.peek(0)).toBeUndefined();
  expect(await track.firstFrameOf(serial, lastWindow)).toBe(first.unitFirst[0]);
  expect(track.peek(0)).toBeUndefined();
  expect(await track.lastFrameBefore(serial, track.header.windowCount - 1)).toBe(lastFrame);
  expect(await track.lastFrameBefore(0xffffffff, 3)).toBeNull();
  await expect(track.firstFrameOf(0xffffffff, 3)).rejects.toThrow(TrackError);
});

const text = (...values: string[]): [Uint16Array, Uint8Array] => {
  const encoded = values.map((s) => new TextEncoder().encode(s));
  return [Uint16Array.from(encoded, (e) => e.length), Uint8Array.from(encoded.flatMap((e) => [...e]))];
};

test("a recorder 6 info chunk gives each unit type's facts, and a column left out reads 0", () => {
  const [defLengths, defBytes] = text("armcom", "armsolar");
  const [iconLengths, iconBytes] = text("commander", "energy1");
  const columns: Record<number, Written> = {
    162: defLengths,
    163: defBytes,
    187: Uint16Array.of(31, 204),
    188: Uint8Array.of(0b1111, 0),
    189: iconLengths,
    190: iconBytes,
  };
  // Each number column holds its own id, and id + 0.5 for the second definition.
  for (let id = 191; id <= 218; id++) columns[id] = Float32Array.of(id, id + 0.5);
  // A writer leaves out a column whose values are all 0.
  delete columns[216];

  const { unitTypes } = readInfo(chunkOf(columns));
  expect(unitTypes).toHaveLength(2);
  const [commander, solar] = unitTypes!;
  expect(commander).toMatchObject({ engineId: 31, mobile: true, builder: true, buildMenu: true, armed: true, canFly: false, iconType: "commander" });
  expect(solar).toMatchObject({ engineId: 204, mobile: false, builder: false, buildMenu: false, armed: false, canFly: false, iconType: "energy1" });
  expect([commander.metalCost, commander.energyCost, commander.buildTime, commander.health]).toEqual([191, 192, 193, 194]);
  expect([solar.shieldRadius, solar.decloakDistance, solar.maxWeaponRange, solar.sightDistance, solar.radarDistance]).toEqual([195.5, 197.5, 198.5, 199.5, 200.5]);
  expect([commander.energyStorage, commander.incomeEnergy, commander.incomeMetal, commander.metalExtractorMult]).toEqual([215, 0, 217, 218]);
});

test("a unit type with bit 4 of its flags set can fly, and an aircraft from recorder 8, with the bit clear, cannot", () => {
  const [defLengths, defBytes] = text("armpeep", "armpeep");
  // Recorder 9 sets bit 4 for an aircraft. Recorder 8 writes the same aircraft as mobile and armed only.
  const { unitTypes } = readInfo(chunkOf({ 162: defLengths, 163: defBytes, 188: Uint8Array.of(0b11001, 0b01001) }));
  expect(unitTypes!.map((t) => [t.mobile, t.armed, t.canFly])).toEqual([
    [true, true, true],
    [true, true, false],
  ]);
});

test("a recorder 5 track has no unit types and still opens", async () => {
  const track = await Track.open(served().fetcher, inflate);
  expect(track.header.recorderVersion).toBe(5);
  expect(track.info.unitTypes).toBeNull();
});

const header = (): TrackHeader => ({ recorderVersion: 6, framesPerSecond: 30, firstFrame: 0, lastFrame: 1800, windowLength: 900, windowCount: 2, positionShift: 3, velocityShift: 6, rotationBits: 13, headerSize: 96, infoBlock: 0, infoLength: 0, featuresBlock: 0, featuresLength: 0 });

/**
 * Window 1, frames 900 to 1800, with two units. Unit 0 starts on team 0 and is
 * given to team 1 on frame 910. Its weapon 1 aims at unit 1 from frame 905, at
 * a place from 913, then at nothing from 917. Unit 1 builds unit 0 from 903
 * at full power, then a key of a kind the reader does not know, with a place.
 */
function twoUnits(): ArrayBuffer {
  return chunkOf({
    2: Uint32Array.of(7, 8),
    4: Uint8Array.of(0, 1),
    6: Uint16Array.of(0, 0),
    7: Uint16Array.of(900, 900),
    10: Uint8Array.of(1, 1),
    13: Uint16Array.of(1, 0),
    14: Uint16Array.of(10),
    15: Uint8Array.of(1),
    40: Uint8Array.of(1, 0),
    41: Uint16Array.of(3, 2),
    42: Uint16Array.of(5, 8, 4, 3, 7),
    43: Uint8Array.of(1, 128, 0, 16, 200),
    44: Uint32Array.of(1, 0, 0, 0, 0),
    45: Uint8Array.of(0, 0, 0, 255, 0),
    // Position steps, with 3 bits below the elmo.
    46: Int32Array.of(800, 16),
    47: Int32Array.of(0, 0),
    48: Int32Array.of(1600, 24),
  });
}

test("a unit is on the team it was given to from the frame of the change", () => {
  const w = readWindow(twoUnits(), header(), 1);
  expect([teamAt(w, 0, 900), teamAt(w, 0, 909), teamAt(w, 0, 910), teamAt(w, 0, 1800)]).toEqual([0, 0, 1, 1]);
  expect(teamAt(w, 1, 1500)).toBe(1);
});

test("weapon and builder targets are read by key, and a kind not known is nothing", () => {
  const w = readWindow(twoUnits(), header(), 1);
  const mark: TargetMark = { kind: 0, ref: 0, x: 0, z: 0, power: 0 };
  expect(targetAt(w, 0, 1, 904, mark)).toBe(false);
  expect(targetAt(w, 0, 1, 905, mark)).toBe(true);
  expect(mark).toMatchObject({ kind: TargetKind.Unit, ref: 1, power: 0 });
  expect(mark.x).toBeNaN();
  expect(targetAt(w, 0, 1, 916, mark)).toBe(true);
  expect(mark).toMatchObject({ kind: TargetKind.Position, x: 100, z: 200 });
  expect(targetAt(w, 0, 1, 917, mark)).toBe(false);
  // Unit 0 has no target track for a second weapon or for builder work.
  expect(targetAt(w, 0, 2, 905, mark)).toBe(false);
  expect(targetAt(w, 0, 0, 905, mark)).toBe(false);

  expect(targetAt(w, 1, 0, 909, mark)).toBe(true);
  expect(mark).toMatchObject({ kind: TargetKind.Building, ref: 0, power: 1 });
  expect(targetAt(w, 1, 0, 910, mark)).toBe(false);
  // The unknown kind still took its place from columns 46 to 48.
  expect([w.targetX[4], w.targetZ[4]]).toEqual([2, 3]);
});

/**
 * Window 1 of a recorder 7 track, frames 900 to 1800, with three units. Unit 0
 * has status keys on frames 900, 910 and 920. It is cloaked from 910 with its
 * shield full and 3 shots stockpiled, then stunned from 920 with its shield
 * half full and 2 shots, with a bit no reader knows. Unit 1 is carried from
 * its one key on. Unit 2 has no status keys.
 */
function unitStates(columns: Record<number, Written> = {}): ArrayBuffer {
  return chunkOf({
    2: Uint32Array.of(7, 8, 9),
    6: Uint16Array.of(0, 0, 0),
    7: Uint16Array.of(900, 900, 900),
    9: Uint16Array.of(3, 1, 0),
    32: Uint16Array.of(0, 10, 10, 0),
    35: Uint8Array.of(UnitState.On, UnitState.On | UnitState.Cloaked, UnitState.On | UnitState.Stunned | 16, UnitState.Carried),
    // Wrapping differences: 0, then 65,535, then 32,768.
    36: Uint16Array.of(0, 65_535, 32_769, 0),
    37: Uint16Array.of(0, 3, 2, 0),
    ...columns,
  });
}

test("a unit's state, shield charge and stockpile are read at a frame from a recorder 7 track", () => {
  const w = readWindow(unitStates(), { ...header(), recorderVersion: 7 }, 1);
  expect([900, 909, 910, 919, 920, 1800].map((frame) => flagsAt(w, 0, frame))).toEqual([1, 1, 3, 3, 5, 5]);
  expect(flagsAt(w, 1, 900)! & UnitState.Carried).toBe(UnitState.Carried);
  expect([900, 905, 910, 915, 920, 1800].map((frame) => shieldAt(w, 0, frame))).toEqual([0, 0.5, 1, (1 + 32_768 / 65_535) / 2, 32_768 / 65_535, 32_768 / 65_535]);
  expect(shieldAt(w, 1, 1000)).toBe(0);
  expect([900, 909, 910, 919, 920, 1800].map((frame) => stockpileAt(w, 0, frame))).toEqual([0, 0, 3, 3, 2, 2]);
  // A unit with no status keys has no value.
  expect([flagsAt(w, 2, 1000), shieldAt(w, 2, 1000), stockpileAt(w, 2, 1000)]).toEqual([null, null, null]);
});

test("a recorder 7 window that leaves out the shield and stockpile columns reads 0 for them", () => {
  const columns = unitStates();
  const left = readColumns(columns);
  const kept: Record<number, Written> = {};
  for (const [id, values] of left) if (id !== 36 && id !== 37) kept[id] = values;
  const w = readWindow(chunkOf(kept), { ...header(), recorderVersion: 7 }, 1);
  expect([shieldAt(w, 0, 910), stockpileAt(w, 0, 910), flagsAt(w, 0, 910)]).toEqual([0, 0, 3]);
});

test("a track from before recorder 7 gives no state, shield charge or stockpile, and nothing fails", async () => {
  const w = readWindow(unitStates(), header(), 1);
  expect([flagsAt(w, 0, 910), shieldAt(w, 0, 910), stockpileAt(w, 0, 910)]).toEqual([null, null, null]);

  const track = await Track.open(served().fetcher, inflate);
  const real = await track.window(0);
  forEachAliveUnit(real, real.startFrame, (unit) => {
    expect([flagsAt(real, unit, real.startFrame), shieldAt(real, unit, real.startFrame), stockpileAt(real, unit, real.startFrame)]).toEqual([null, null, null]);
  });
});

test("a status column shorter than the status keys is refused by name", () => {
  expect(() => readWindow(unitStates({ 37: Uint16Array.of(0) }), { ...header(), recorderVersion: 7 }, 1)).toThrow("Column 37");
});

/**
 * Window 1 of a recorder 11 track with two units. Unit 0, on team 0, has one
 * status key, seen by ally team 0. Unit 1, on team 1, has keys on frames 900,
 * 910, 920 and 930: its own ally team 1 sees it from the first, ally team 0
 * has it on radar from 910, in sight from 920, and loses it on 930.
 */
function sightWindow(): ArrayBuffer {
  return chunkOf({
    2: Uint32Array.of(7, 8),
    4: Uint8Array.of(0, 1),
    6: Uint16Array.of(0, 0),
    7: Uint16Array.of(900, 900),
    9: Uint16Array.of(1, 4),
    32: Uint16Array.of(0, 0, 10, 10, 10),
    52: Uint8Array.of(1, 1, 1, 1, 1),
    53: Uint8Array.of(0, 1, 0, 0, 0),
    54: Uint8Array.of(3, 3, 2, 3, 0),
  });
}

test("which ally teams see a unit is read at a frame from a recorder 11 track, and held until the next key", () => {
  const w = readWindow(sightWindow(), { ...header(), recorderVersion: 11 }, 1);
  expect([900, 909, 910, 919, 920, 929, 930, 1800].map((frame) => sightAt(w, 1, frame, 0))).toEqual([0, 0, Sight.Radar, Sight.Radar, 3, 3, 0, 0]);
  expect([900, 930].map((frame) => sightAt(w, 1, frame, 1))).toEqual([3, 3]);
  expect([sightAt(w, 0, 1000, 0), sightAt(w, 0, 1000, 1)]).toEqual([3, 0]);
  // An ally team that saw nothing in the window.
  expect(sightAt(w, 1, 920, 5)).toBe(0);
});

test("a track from before recorder 11 has no sight, and a recorder 11 window without the columns is seen by nobody", () => {
  expect(sightAt(readWindow(sightWindow(), { ...header(), recorderVersion: 10 }, 1), 1, 920, 0)).toBeNull();
  expect(sightAt(readWindow(unitStates(), { ...header(), recorderVersion: 11 }, 1), 0, 920, 0)).toBe(0);
  expect(() => readWindow(sightWindow(), { ...header(), recorderVersion: 11 }, 1)).not.toThrow();
  expect(() => readWindow(chunkOf({ ...Object.fromEntries(readColumns(sightWindow())), 53: Uint8Array.of(0, 1) }), { ...header(), recorderVersion: 11 }, 1)).toThrow("Columns 53 and 54");
});

// `sight.cbtrack` is Coilbox's `lua/rewind-recorder/tests/headless/fixture_match.cbtrack`
// from commit 342954168, a recorder 11 track of a short scripted match on Tumult,
// with an enemy unit that ally team 0 has on radar and never in sight.
const sightBytes = readFileSync(new URL("../../../tests/Fixtures/replays/sight.cbtrack", import.meta.url));
const sightFile = sightBytes.buffer.slice(sightBytes.byteOffset, sightBytes.byteOffset + sightBytes.byteLength) as ArrayBuffer;

test("in the real recorder 11 track every unit is seen by its own ally team, some by nobody else, and one on radar only", async () => {
  const track = await Track.open(async (start, end) => sightFile.slice(start, end + 1), inflate);
  expect(track.header.recorderVersion).toBe(11);
  const allyOf = new Map(track.info.teams.map((t) => [t.id, t.allyTeam]));
  const sides = [...new Set(allyOf.values())];
  let unseen = 0;
  let radarOnly = 0;
  let checked = 0;
  for (let k = 0; k < track.header.windowCount; k++) {
    const w = await track.window(k);
    for (let frame = w.startFrame; frame <= w.endFrame; frame += 15) {
      forEachAliveUnit(w, frame, (unit) => {
        const own = allyOf.get(teamAt(w, unit, frame))!;
        expect(sightAt(w, unit, frame, own)).toBe(Sight.Los | Sight.Radar);
        checked++;
        for (const side of sides) {
          if (side === own) continue;
          const bits = sightAt(w, unit, frame, side);
          if (bits === 0) unseen++;
          if (bits === Sight.Radar) radarOnly++;
        }
      });
    }
  }
  expect(checked).toBeGreaterThan(0);
  expect(unseen).toBeGreaterThan(0);
  expect(radarOnly).toBeGreaterThan(0);
});

// `rules-params.cbtrack` is Coilbox's `lua/rewind-player/tests/fixtures/small.cbtrack`
// from commit 993e5f7cb, a recorder 10 track its Rust crate wrote from a seed.
// Its status keys carry unit rules parameters, columns 49 to 51, and its info
// chunk names them, columns 219 and 220. The seed gives its header recorder
// version 4, so the test sets it to 10, which reads the status keys.
const paramBytes = readFileSync(new URL("../../../tests/Fixtures/replays/rules-params.cbtrack", import.meta.url));
const paramFile = paramBytes.buffer.slice(paramBytes.byteOffset, paramBytes.byteOffset + paramBytes.byteLength) as ArrayBuffer;
new DataView(paramFile).setUint16(8, 10, true);
const PARAM_COLUMNS = [49, 50, 51, 219, 220];

test("a recorder 10 track with unit rules parameters reads as it would without them", async () => {
  const fetcher: Fetcher = async (start, end) => paramFile.slice(start, end + 1);
  let carried = 0;
  const full = await Track.open(fetcher, async (chunk) => {
    const out = await inflate(chunk);
    if (readColumns(out).has(49)) carried++;
    return out;
  });
  // The same track as recorder 9 would write it: every chunk without the new columns.
  const without = await Track.open(fetcher, async (chunk) => {
    const kept: Record<number, Written> = {};
    for (const [id, values] of readColumns(await inflate(chunk))) if (!PARAM_COLUMNS.includes(id)) kept[id] = values;
    return chunkOf(kept);
  });

  expect(full.header.recorderVersion).toBe(10);
  expect(full.info).toEqual(without.info);
  let states = 0;
  for (let k = 0; k < full.header.windowCount; k++) {
    const [a, b] = [await full.window(k), await without.window(k)];
    expect(a).toEqual(b);
    for (let frame = a.startFrame; frame <= a.endFrame; frame += 30) {
      forEachAliveUnit(a, frame, (unit) => {
        const place: UnitPlace = { x: 0, z: 0, fx: 0, fz: 0 };
        const other: UnitPlace = { x: 0, z: 0, fx: 0, fz: 0 };
        expect(transformAt(a, unit, frame, place)).toBe(transformAt(b, unit, frame, other));
        expect(place).toEqual(other);
        const read = (w: typeof a) => [flagsAt(w, unit, frame), shieldAt(w, unit, frame), stockpileAt(w, unit, frame)];
        expect(read(a)).toEqual(read(b));
        if (flagsAt(a, unit, frame) !== null) states++;
      });
    }
  }
  // The test means something only if the track has parameters and status keys to read past.
  expect(carried).toBeGreaterThan(0);
  expect(states).toBeGreaterThan(0);
});

test("every target in the real track points inside its window and lies within its unit's frames", async () => {
  const track = await Track.open(served().fetcher, inflate);
  let keys = 0;
  for (let k = 0; k < track.header.windowCount; k++) {
    const w = await track.window(k);
    for (let unit = 0; unit < w.unitCount; unit++) {
      for (let t = w.unitTargetStart[unit]; t < w.unitTargetStart[unit + 1]; t++) {
        for (let j = w.targetKeyStart[t]; j < w.targetKeyStart[t + 1]; j++) {
          expect(w.targetFrame[j]).toBeGreaterThanOrEqual(w.unitFirst[unit]);
          // A target that stops existing gets a key of nothing on the frame after its last.
          expect(w.targetFrame[j]).toBeLessThanOrEqual(w.unitLast[unit] + 1);
          const kind = w.targetKind[j];
          if (kind === TargetKind.Unit || (kind >= 16 && kind <= 20 && kind !== 18 && kind !== 19)) expect(w.targetRef[j]).toBeLessThan(w.unitCount);
          if (kind === TargetKind.Projectile) expect(w.targetRef[j]).toBeLessThan(w.projectileCount);
          if (kind >= 128) expect(Number.isNaN(w.targetX[j])).toBe(false);
          keys++;
        }
      }
    }
  }
  expect(keys).toBeGreaterThan(0);
});

test("a file that is not a track is refused by name", () => {
  const bad = file.slice(0, 96);
  new Uint8Array(bad).set([0x58], 0);
  expect(() => readHeader(bad)).toThrow(TrackError);
  expect(() => readHeader(bad)).toThrow('The track\'s magic is "XBTK", not CBTK.');
});

test("ranges are asked for by header, and a server that ignores them is read once", async () => {
  const asked: (string | null)[] = [];
  const answer = (status: number, body: ArrayBuffer) => new Response(body, { status });
  const ranged = httpFetcher("https://mirror.test/t.cbtrack", async (_url, init) => {
    asked.push(new Headers(init.headers).get("Range"));
    return answer(206, file.slice(0, 96));
  });
  expect((await ranged(0, 95)).byteLength).toBe(96);
  expect(asked).toEqual(["bytes=0-95"]);

  let calls = 0;
  const whole = httpFetcher("https://mirror.test/t.cbtrack", async () => {
    calls++;
    return answer(200, file);
  });
  expect(new Uint8Array(await whole(4, 7))).toEqual(new Uint8Array(file.slice(4, 8)));
  await whole(100, 200);
  expect(calls).toBe(1);

  const refused = httpFetcher("https://mirror.test/t.cbtrack", async () => answer(404, new ArrayBuffer(0)));
  await expect(refused(0, 95)).rejects.toThrow("The mirror answered 404 for the track.");
});

test("a whole file that fails to download is asked for again, and two reads at once share one download", async () => {
  let calls = 0;
  let broken = true;
  const fetcher = httpFetcher("https://mirror.test/t.cbtrack", async () => {
    calls++;
    const body = broken ? new ReadableStream({ start: (c) => c.error(new Error("cut off")) }) : file;
    return new Response(body, { status: 200 });
  });
  await expect(fetcher(0, 3)).rejects.toThrow("cut off");

  broken = false;
  const [a, b] = await Promise.all([fetcher(0, 3), fetcher(4, 7)]);
  expect(new Uint8Array(a)).toEqual(new Uint8Array(file.slice(0, 4)));
  expect(new Uint8Array(b)).toEqual(new Uint8Array(file.slice(4, 8)));
  const before = calls;
  await fetcher(8, 11);
  expect(calls).toBe(before);
});
