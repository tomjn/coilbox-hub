import { expect, test } from "vitest";
import { readFileSync } from "node:fs";
import { inflateSync } from "node:zlib";
import { buildAt, type ExplosionMark, type Fetcher, forEachAliveProjectile, forEachAliveUnit, forEachExplosion, httpFetcher, projectileAt, readHeader, type ShotPlace, teamAt, Track, TrackError, transformAt, type UnitPlace, windowOfFrame } from "./track";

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
