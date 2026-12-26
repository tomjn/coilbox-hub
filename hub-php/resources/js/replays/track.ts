/**
 * A replay track (`.cbtrack`) read in the browser one window at a time (#668),
 * from the format in Coilbox's `docs/reference/replay-track-format.md`.
 *
 * Coilbox's own map view reads windows its Rust side has decoded. The hub has
 * no Rust side, so this reads the file itself: the header and index first,
 * then the info chunk, then each window's main chunk as the view asks for it,
 * each by a byte range. Only the columns a top down view draws are decoded:
 * a unit's place, facing, build progress and team, each weapon's and
 * builder's target, each shot's path (#897), where each feature stood and
 * when, each unit type's facts (#902), and each unit's health, state, shield
 * charge and stockpile (#913, #931), and which ally teams saw it (#968). The curves are Coilbox's
 * `replayTrack/curves.ts`, in the same order.
 *
 * Typed arrays read in the machine's byte order and the file is little
 * endian, as every machine a browser runs on is.
 */

export const HEADER_BYTES = 96;
const MAGIC = "CBTK";
const FORMAT_VERSION = 1;
const INDEX_ENTRY = 16;
const BLOCK = 64;
const ESCAPE = -32768;
const FRACTION_FULL = 65_535;
/** The first recorder version whose status keys have the state bits, shield charge and stockpile. */
const STATE_RECORDER_VERSION = 7;
/** The first recorder version whose status keys always say which ally teams saw each unit. */
export const SIGHT_RECORDER_VERSION = 11;

/** Fetches bytes `start` to `end`, both included. */
export type Fetcher = (start: number, end: number) => Promise<ArrayBuffer>;
/** Decompresses one zlib stream. */
export type Inflate = (bytes: Uint8Array) => Promise<ArrayBuffer>;

export class TrackError extends Error {}

export interface TrackHeader {
  recorderVersion: number;
  framesPerSecond: number;
  firstFrame: number;
  lastFrame: number;
  windowLength: number;
  windowCount: number;
  positionShift: number;
  velocityShift: number;
  rotationBits: number;
  headerSize: number;
  infoBlock: number;
  infoLength: number;
  featuresBlock: number;
  featuresLength: number;
}

export interface TrackTeam {
  id: number;
  allyTeam: number;
  colour: [number, number, number];
}

export interface TrackInfo {
  unitDefs: string[];
  /** Footprint across and along each unit definition in elmos, or null in a track from before recorder version 3. */
  footprintAcross: Uint16Array | null;
  footprintAlong: Uint16Array | null;
  teams: TrackTeam[];
  /** Elmos, or 0 when the track does not say. */
  mapWidth: number;
  mapHeight: number;
  /** What the engine said about each unit definition, in the order of `unitDefs`. Null in a track from before recorder version 6. */
  unitTypes: UnitType[] | null;
}

/** One unit definition's facts from the info chunk (columns 187 to 218). Distances are elmos. */
export interface UnitType {
  /** The engine's id for the definition in the recorded run, the `def` on the event log's lines. */
  engineId: number;
  mobile: boolean;
  builder: boolean;
  buildMenu: boolean;
  /** It has a weapon, a shield included. */
  armed: boolean;
  /** It can fly, the engine's `canFly`. Always false in a track from before recorder version 9. */
  canFly: boolean;
  /** The map icon's name. The engine gives `default` to a definition that names none. */
  iconType: string;
  metalCost: number;
  energyCost: number;
  buildTime: number;
  health: number;
  shieldRadius: number;
  shieldPower: number;
  decloakDistance: number;
  maxWeaponRange: number;
  sightDistance: number;
  radarDistance: number;
  sonarDistance: number;
  radarJamDistance: number;
  sonarJamDistance: number;
  seismicDistance: number;
  transportCapacity: number;
  metalMake: number;
  energyMake: number;
  makesMetal: number;
  extractsMetal: number;
  windGenerator: number;
  tidalGenerator: number;
  /** Per second. Below 0 is income. */
  metalUpkeep: number;
  energyUpkeep: number;
  metalStorage: number;
  energyStorage: number;
  incomeEnergy: number;
  incomeMetal: number;
  metalExtractorMult: number;
}

/** The `f32` unit type columns, from 191 on, in the format's order. */
const UNIT_TYPE_NUMBERS = [
  "metalCost",
  "energyCost",
  "buildTime",
  "health",
  "shieldRadius",
  "shieldPower",
  "decloakDistance",
  "maxWeaponRange",
  "sightDistance",
  "radarDistance",
  "sonarDistance",
  "radarJamDistance",
  "sonarJamDistance",
  "seismicDistance",
  "transportCapacity",
  "metalMake",
  "energyMake",
  "makesMetal",
  "extractsMetal",
  "windGenerator",
  "tidalGenerator",
  "metalUpkeep",
  "energyUpkeep",
  "metalStorage",
  "energyStorage",
  "incomeEnergy",
  "incomeMetal",
  "metalExtractorMult",
] as const satisfies readonly (keyof UnitType)[];
const FIRST_UNIT_TYPE_COLUMN = 187;
const FIRST_UNIT_TYPE_NUMBER = 191;
const LAST_UNIT_TYPE_COLUMN = FIRST_UNIT_TYPE_NUMBER + UNIT_TYPE_NUMBERS.length - 1;

/** Every feature of the match, wrecks and the map's own rocks and trees alike. Frames are absolute, places in elmos. */
export interface TrackFeatures {
  count: number;
  first: Uint32Array;
  last: Uint32Array;
  x: Float32Array;
  z: Float32Array;
}

/** One window's units, as flat arrays. Frames are absolute. */
export interface TrackWindow {
  index: number;
  startFrame: number;
  endFrame: number;
  rotationBits: number;
  unitCount: number;
  unitSerial: Uint32Array;
  /** The engine's unit id, which the engine gives to a later unit once this one dies. */
  unitId: Uint16Array;
  unitDef: Uint16Array;
  /** Bit 0: the unit existed before this window. Bit 1: it exists after it. */
  unitFlags: Uint8Array;
  /** The team at the unit's first frame in the window. */
  unitTeam: Uint8Array;
  unitFirst: Uint32Array;
  unitLast: Uint32Array;
  /** `unitCount + 1` entries each. A unit's keys are from its start to the next unit's. */
  unitTransformStart: Uint32Array;
  unitStatusStart: Uint32Array;
  unitTeamKeyStart: Uint32Array;
  transformFrame: Uint32Array;
  /** Elmos. */
  transformX: Float32Array;
  transformZ: Float32Array;
  rotationA: Int16Array;
  rotationB: Int16Array;
  rotationC: Int16Array;
  rotationDropped: Uint8Array;
  statusFrame: Uint32Array;
  statusBuild: Uint16Array;
  /** Health as a part of the unit's most, `FRACTION_FULL` for full. */
  statusHealth: Uint16Array;
  /** One of `UnitState`'s bits each, or null in a track from before recorder version 7. */
  statusFlags: Uint8Array | null;
  /** Shield charge as a part of the unit type's `shieldPower`, `FRACTION_FULL` for full. Null before recorder version 7. */
  statusShield: Uint16Array | null;
  /** Shots the unit's stockpile holds. Null before recorder version 7. */
  statusStockpile: Uint16Array | null;
  /** `sightStride` entries a status key: each ally team's `Sight` bits as they stand at that key. Null before recorder version 11. */
  statusSight: Uint8Array | null;
  /** One more than the highest ally team that saw anything in the window. */
  sightStride: number;
  teamKeyFrame: Uint32Array;
  teamKeyTeam: Uint8Array;
  /** `unitCount + 1` entries. A unit's target tracks are from its start to the next unit's. */
  unitTargetStart: Uint32Array;
  /** For each target track, the weapon number from 1, or 0 for builder work. */
  targetWeapon: Uint8Array;
  /** Target tracks + 1 entries. A track's keys are from its start to the next track's. */
  targetKeyStart: Uint32Array;
  targetFrame: Uint32Array;
  /** One of `TargetKind`, or a kind this reader does not know. */
  targetKind: Uint8Array;
  /** An index in this window's units or projectiles or in the features, by kind. */
  targetRef: Uint32Array;
  /** Builder work's build power, 255 for full. */
  targetPower: Uint8Array;
  /** Elmos, for a key whose kind is 128 or more, else NaN. */
  targetX: Float32Array;
  targetZ: Float32Array;
  projectileCount: number;
  /** 65,535 for debris, which has no weapon. */
  projectileWeapon: Uint16Array;
  projectileFirst: Uint32Array;
  projectileLast: Uint32Array;
  /** `projectileCount + 1` entries. A projectile's keys are from its start to the next one's. */
  projectileKeyStart: Uint32Array;
  shotFrame: Uint32Array;
  /** Elmos. */
  shotX: Float32Array;
  shotZ: Float32Array;
  /** Elmos a frame. */
  shotVx: Float32Array;
  shotVz: Float32Array;
}

type Column = Uint8Array | Uint16Array | Int16Array | Uint32Array | Int32Array | Float32Array;

/** Reads the header, the first 96 bytes. */
export function readHeader(bytes: ArrayBuffer): TrackHeader {
  if (bytes.byteLength < HEADER_BYTES) throw new TrackError("The track is shorter than its header.");
  const v = new DataView(bytes);
  const magic = String.fromCharCode(v.getUint8(0), v.getUint8(1), v.getUint8(2), v.getUint8(3));
  if (magic !== MAGIC) throw new TrackError(`The track's magic is ${JSON.stringify(magic)}, not ${MAGIC}.`);
  const format = v.getUint16(4, true);
  if (format !== FORMAT_VERSION) throw new TrackError(`The track is format version ${format}, and this reader reads ${FORMAT_VERSION}.`);
  const header: TrackHeader = {
    headerSize: v.getUint16(6, true),
    recorderVersion: v.getUint16(8, true),
    framesPerSecond: v.getUint16(10, true),
    firstFrame: v.getUint32(12, true),
    lastFrame: v.getUint32(16, true),
    windowLength: v.getUint32(20, true),
    windowCount: v.getUint32(24, true),
    positionShift: v.getUint8(32),
    velocityShift: v.getUint8(33),
    rotationBits: v.getUint8(34),
    infoBlock: v.getUint32(36, true),
    infoLength: v.getUint32(40, true),
    featuresBlock: v.getUint32(44, true),
    featuresLength: v.getUint32(48, true),
  };
  if (header.headerSize < HEADER_BYTES || header.windowLength < 1 || header.windowCount < 1 || header.framesPerSecond < 1) {
    throw new TrackError("The track's header does not describe any windows.");
  }
  return header;
}

/** Each window's main chunk as [offset, length] pairs, from the index. */
export function readIndex(bytes: ArrayBuffer, count: number): Uint32Array {
  if (bytes.byteLength < count * INDEX_ENTRY) throw new TrackError("The track's window index is cut short.");
  const v = new DataView(bytes);
  const out = new Uint32Array(count * 2);
  for (let k = 0; k < count; k++) {
    out[k * 2] = v.getUint32(k * INDEX_ENTRY, true) * BLOCK;
    out[k * 2 + 1] = v.getUint32(k * INDEX_ENTRY + 4, true);
  }
  return out;
}

/** A decompressed chunk's columns by id. A column of a type this does not know is left out. */
export function readColumns(chunk: ArrayBuffer): Map<number, Column> {
  const v = new DataView(chunk);
  const count = v.getUint32(0, true);
  const out = new Map<number, Column>();
  for (let i = 0; i < count; i++) {
    const at = 4 + i * 12;
    const id = v.getUint16(at, true);
    const type = v.getUint16(at + 2, true);
    const offset = v.getUint32(at + 4, true);
    const n = v.getUint32(at + 8, true);
    const make = [null, Uint8Array, Uint16Array, Int16Array, Uint32Array, Int32Array, Float32Array][type];
    if (!make) continue;
    if (offset + n * make.BYTES_PER_ELEMENT > chunk.byteLength) throw new TrackError(`Column ${id} runs past the end of its chunk.`);
    out.set(id, new make(chunk, offset, n));
  }
  return out;
}

function strings(columns: Map<number, Column>, lengths: number, bytes: number): string[] {
  const sizes = columns.get(lengths);
  const text = columns.get(bytes);
  if (!sizes || !text) return [];
  const decoder = new TextDecoder();
  const out: string[] = [];
  let at = 0;
  for (const size of sizes) {
    out.push(decoder.decode(text.subarray(at, at + size) as Uint8Array));
    at += size;
  }
  return out;
}

export function readInfo(chunk: ArrayBuffer): TrackInfo {
  const c = readColumns(chunk);
  const ids = c.get(172);
  const allies = c.get(173);
  const colours = c.get(175);
  const teams: TrackTeam[] = [];
  for (let i = 0; i < (ids?.length ?? 0); i++) {
    teams.push({
      id: ids![i],
      allyTeam: allies?.[i] ?? 0,
      colour: [colours?.[i * 3] ?? 148, colours?.[i * 3 + 1] ?? 156, colours?.[i * 3 + 2] ?? 170],
    });
  }
  const map = c.get(180);
  const unitDefs = strings(c, 162, 163);
  return {
    unitDefs,
    footprintAcross: (c.get(181) as Uint16Array | undefined) ?? null,
    footprintAlong: (c.get(182) as Uint16Array | undefined) ?? null,
    teams,
    mapWidth: map?.[0] ?? 0,
    mapHeight: map?.[1] ?? 0,
    unitTypes: readUnitTypes(c, unitDefs.length),
  };
}

/**
 * Columns 187 to 218, or null when the track has none of them. A writer may
 * leave out a column whose values are all 0, so a missing one reads 0.
 */
function readUnitTypes(c: Map<number, Column>, defs: number): UnitType[] | null {
  let any = false;
  for (let id = FIRST_UNIT_TYPE_COLUMN; id <= LAST_UNIT_TYPE_COLUMN; id++) any ||= c.has(id);
  if (!any) return null;
  const column = (id: number) => {
    const values = c.get(id);
    if (values && values.length < defs) throw new TrackError(`Column ${id} has fewer values than the unit definitions.`);
    return values;
  };
  const engineIds = column(187);
  const flags = column(188);
  const icons = strings(c, 189, 190);
  if (c.has(189) && icons.length < defs) throw new TrackError("Column 189 has fewer values than the unit definitions.");
  const numbers = UNIT_TYPE_NUMBERS.map((_, i) => column(FIRST_UNIT_TYPE_NUMBER + i));
  const out: UnitType[] = [];
  for (let d = 0; d < defs; d++) {
    const f = flags?.[d] ?? 0;
    const type = {
      engineId: engineIds?.[d] ?? 0,
      mobile: (f & 1) !== 0,
      builder: (f & 2) !== 0,
      buildMenu: (f & 4) !== 0,
      armed: (f & 8) !== 0,
      canFly: (f & 16) !== 0,
      iconType: icons[d] ?? "default",
    } as UnitType;
    UNIT_TYPE_NUMBERS.forEach((key, i) => (type[key] = numbers[i]?.[d] ?? 0));
    out.push(type);
  }
  return out;
}

/** The features chunk. Positions are whole position steps, plain. */
export function readFeatures(chunk: ArrayBuffer, h: TrackHeader): TrackFeatures {
  const c = readColumns(chunk);
  const step = 1 / 2 ** h.positionShift;
  const first = (c.get(132) as Uint32Array | undefined) ?? new Uint32Array(0);
  const count = first.length;
  const place = (id: number) => {
    const column = c.get(id) ?? new Int32Array(count);
    if (column.length < count) throw new TrackError(`Column ${id} has fewer values than the features.`);
    return Float32Array.from(column.subarray(0, count) as Int32Array, (value) => value * step);
  };
  const last = (c.get(133) as Uint32Array | undefined) ?? new Uint32Array(count);
  if (last.length < count) throw new TrackError("Column 133 has fewer values than the features.");
  return { count, first, last, x: place(134), z: place(136) };
}

/** No features, for a track whose features chunk is empty. */
const NO_FEATURES: TrackFeatures = { count: 0, first: new Uint32Array(0), last: new Uint32Array(0), x: new Float32Array(0), z: new Float32Array(0) };

/** The first frame of window `k`, and its last. */
export function windowFrames(h: TrackHeader, k: number): [number, number] {
  const start = h.firstFrame + k * h.windowLength;
  return [start, Math.min(start + h.windowLength, h.lastFrame)];
}

/** The window holding `frame`, the last when it is past the end. */
export function windowOfFrame(h: TrackHeader, frame: number): number {
  const k = Math.floor((frame - h.firstFrame) / h.windowLength);
  return Math.min(Math.max(k, 0), h.windowCount - 1);
}

/** A window's units and their keys, from its decompressed main chunk. */
export function readWindow(chunk: ArrayBuffer, h: TrackHeader, k: number): TrackWindow {
  const c = readColumns(chunk);
  const [startFrame, endFrame] = windowFrames(h, k);
  const serial = (c.get(2) as Uint32Array | undefined) ?? new Uint32Array(0);
  const n = serial.length;
  const counts = (id: number) => c.get(id) ?? new Uint8Array(n);
  const starts = (per: Column) => {
    const out = new Uint32Array(per.length + 1);
    for (let i = 0; i < per.length; i++) out[i + 1] = out[i] + per[i];
    return out;
  };
  const first = counts(6);
  const last = counts(7);
  const unitFirst = new Uint32Array(n);
  const unitLast = new Uint32Array(n);
  for (let i = 0; i < n; i++) {
    unitFirst[i] = startFrame + first[i];
    unitLast[i] = startFrame + last[i];
  }
  const unitTransformStart = starts(counts(8));
  const unitStatusStart = starts(counts(9));
  const unitTeamKeyStart = starts(counts(13));

  // Times are frames since the curve's key before, the first from the window's start.
  const times = (id: number, unitStart: Uint32Array, entries = n) => {
    const column = c.get(id) ?? new Uint16Array(0);
    const out = new Uint32Array(unitStart[entries]);
    if (column.length < out.length) throw new TrackError(`Column ${id} has fewer keys than the units count.`);
    for (let i = 0; i < entries; i++) {
      let frame = startFrame;
      for (let j = unitStart[i]; j < unitStart[i + 1]; j++) out[j] = frame += column[j];
    }
    return out;
  };
  // A difference with an escape: the narrow column, or the next wide value when it says -32768.
  const step = 1 / 2 ** h.positionShift;
  const escaped = (narrowId: number, wideId: number, keyStart: Uint32Array, entries: number, scale: number) => {
    const narrow = c.get(narrowId) ?? new Int16Array(0);
    const wide = c.get(wideId) ?? new Int32Array(0);
    const out = new Float32Array(keyStart[entries]);
    if (narrow.length < out.length) throw new TrackError(`Column ${narrowId} has fewer keys than the counts.`);
    let next = 0;
    for (let i = 0; i < entries; i++) {
      let value = 0;
      for (let j = keyStart[i]; j < keyStart[i + 1]; j++) {
        const d = narrow[j];
        if (d === ESCAPE) {
          if (next >= wide.length) throw new TrackError(`Column ${wideId} ran out of wide values.`);
          value = wide[next++];
        } else {
          value += d;
        }
        out[j] = value * scale;
      }
    }
    return out;
  };
  const positions = (narrowId: number, wideId: number) => escaped(narrowId, wideId, unitTransformStart, n, step);
  // A wrapping difference, starting from 0 for each unit.
  const wrapping = <T extends Int16Array | Uint16Array>(id: number, unitStart: Uint32Array, out: T): T => {
    const column = c.get(id) ?? new Uint16Array(out.length);
    for (let i = 0; i < n; i++) {
      let value = 0;
      for (let j = unitStart[i]; j < unitStart[i + 1]; j++) out[j] = value = (value + column[j]) & 0xffff;
    }
    return out;
  };
  const keys = unitTransformStart[n];
  const statusKeys = unitStatusStart[n];
  // A writer leaves out a status column whose keys are all 0, so a missing one reads 0.
  const perStatusKey = <T extends Uint8Array | Uint16Array>(id: number, empty: T): T => {
    const column = c.get(id);
    if (!column) return empty;
    if (column.length < statusKeys) throw new TrackError(`Column ${id} has fewer keys than the units count.`);
    return column as T;
  };
  const states = h.recorderVersion >= STATE_RECORDER_VERSION;
  const sight = h.recorderVersion >= SIGHT_RECORDER_VERSION ? readSight(c, unitStatusStart, n) : null;

  // Target keys are few, 26,984 in the whole of Coilbox's BAR benchmark match, so they are decoded with the rest.
  const unitTargetStart = starts(counts(10));
  const targetTracks = unitTargetStart[n];
  const perTrack = (id: number) => {
    const column = c.get(id) ?? new Uint8Array(targetTracks);
    if (column.length < targetTracks) throw new TrackError(`Column ${id} has fewer values than the target tracks.`);
    return column;
  };
  const targetWeapon = perTrack(40) as Uint8Array;
  const targetKeyStart = starts(perTrack(41));
  const targetKeys = targetKeyStart[targetTracks];
  const perKey = (id: number, empty: typeof Uint8Array | typeof Uint32Array = Uint8Array) => {
    const column = c.get(id) ?? new empty(targetKeys);
    if (column.length < targetKeys) throw new TrackError(`Column ${id} has fewer keys than the target tracks count.`);
    return column;
  };
  const targetKind = perKey(43) as Uint8Array;
  const targetX = new Float32Array(targetKeys).fill(NaN);
  const targetZ = new Float32Array(targetKeys).fill(NaN);
  const placeX = c.get(46) ?? new Int32Array(0);
  const placeZ = c.get(48) ?? new Int32Array(0);
  for (let j = 0, next = 0; j < targetKeys; j++) {
    if (targetKind[j] < 128) continue;
    if (next >= placeX.length || next >= placeZ.length) throw new TrackError("Columns 46 to 48 ran out of target positions.");
    targetX[j] = placeX[next] * step;
    targetZ[j] = placeZ[next++] * step;
  }

  const shots = c.get(80) ?? new Uint32Array(0);
  const p = shots.length;
  const shotCounts = (id: number) => {
    const column = c.get(id) ?? new Uint16Array(p);
    if (column.length < p) throw new TrackError(`Column ${id} has fewer values than the projectiles.`);
    return column;
  };
  const shotFirst = shotCounts(85);
  const shotLast = shotCounts(86);
  const projectileFirst = new Uint32Array(p);
  const projectileLast = new Uint32Array(p);
  for (let i = 0; i < p; i++) {
    projectileFirst[i] = startFrame + shotFirst[i];
    projectileLast[i] = startFrame + shotLast[i];
  }
  const projectileKeyStart = starts(shotCounts(87));
  const velocityStep = 1 / 2 ** h.velocityShift;

  return {
    index: k,
    startFrame,
    endFrame,
    rotationBits: h.rotationBits,
    unitCount: n,
    unitSerial: serial,
    unitId: (c.get(1) as Uint16Array | undefined) ?? new Uint16Array(n),
    unitDef: (c.get(3) as Uint16Array | undefined) ?? new Uint16Array(n),
    unitFlags: (c.get(5) as Uint8Array | undefined) ?? new Uint8Array(n),
    unitTeam: (c.get(4) as Uint8Array | undefined) ?? new Uint8Array(n),
    unitFirst,
    unitLast,
    unitTransformStart,
    unitStatusStart,
    unitTeamKeyStart,
    transformFrame: times(16, unitTransformStart),
    transformX: positions(17, 20),
    transformZ: positions(19, 22),
    // An Int16Array stores a value of 32,768 or more as that minus 65,536, which is how the format signs them.
    rotationA: wrapping(24, unitTransformStart, new Int16Array(keys)),
    rotationB: wrapping(25, unitTransformStart, new Int16Array(keys)),
    rotationC: wrapping(26, unitTransformStart, new Int16Array(keys)),
    rotationDropped: (c.get(23) as Uint8Array | undefined) ?? new Uint8Array(keys).fill(3),
    statusFrame: times(32, unitStatusStart),
    statusBuild: wrapping(34, unitStatusStart, new Uint16Array(unitStatusStart[n])),
    statusHealth: wrapping(33, unitStatusStart, new Uint16Array(unitStatusStart[n])),
    statusFlags: states ? perStatusKey(35, new Uint8Array(statusKeys)) : null,
    statusShield: states ? wrapping(36, unitStatusStart, new Uint16Array(statusKeys)) : null,
    statusStockpile: states ? perStatusKey(37, new Uint16Array(statusKeys)) : null,
    statusSight: sight?.bits ?? null,
    sightStride: sight?.stride ?? 0,
    teamKeyFrame: times(14, unitTeamKeyStart),
    teamKeyTeam: (c.get(15) as Uint8Array | undefined) ?? new Uint8Array(unitTeamKeyStart[n]),
    unitTargetStart,
    targetWeapon,
    targetKeyStart,
    targetFrame: times(42, targetKeyStart, targetTracks),
    targetKind,
    targetRef: perKey(44, Uint32Array) as Uint32Array,
    targetPower: perKey(45) as Uint8Array,
    targetX,
    targetZ,
    projectileCount: p,
    projectileWeapon: (c.get(81) as Uint16Array | undefined) ?? new Uint16Array(p),
    projectileFirst,
    projectileLast,
    projectileKeyStart,
    shotFrame: times(88, projectileKeyStart, p),
    shotX: escaped(89, 92, projectileKeyStart, p, step),
    shotZ: escaped(91, 94, projectileKeyStart, p, step),
    shotVx: escaped(95, 98, projectileKeyStart, p, velocityStep),
    shotVz: escaped(97, 100, projectileKeyStart, p, velocityStep),
  };
}

/**
 * Columns 52 to 54, which carry only the ally teams whose bits changed since
 * the unit's key before. They are run forward here, so each status key holds
 * every ally team's bits and a frame needs one lookup. A window in which
 * nobody saw anything leaves the columns out, and reads 0 for everyone.
 */
function readSight(c: Map<number, Column>, unitStatusStart: Uint32Array, n: number): { bits: Uint8Array; stride: number } {
  const statusKeys = unitStatusStart[n];
  const counts = c.get(52);
  const allies = c.get(53) ?? new Uint8Array(0);
  const values = c.get(54) ?? new Uint8Array(0);
  if (!counts) return { bits: new Uint8Array(0), stride: 0 };
  if (counts.length < statusKeys) throw new TrackError("Column 52 has fewer keys than the units count.");
  let stride = 0;
  for (const ally of allies) stride = Math.max(stride, ally + 1);
  const bits = new Uint8Array(statusKeys * stride);
  let next = 0;
  for (let i = 0; i < n; i++) {
    for (let j = unitStatusStart[i]; j < unitStatusStart[i + 1]; j++) {
      // A unit's first key in the window starts from nobody, and each later one from the key before.
      if (j > unitStatusStart[i]) bits.copyWithin(j * stride, (j - 1) * stride, j * stride);
      for (let t = 0; t < counts[j]; t++, next++) {
        if (next >= allies.length || next >= values.length) throw new TrackError("Columns 53 and 54 ran out of ally teams.");
        bits[j * stride + allies[next]] = values[next] & (Sight.Los | Sight.Radar);
      }
    }
  }
  return { bits, stride };
}

/** How many of `frames[lo..hi]` are at or before `frame`. */
function countAtOrBefore(frames: Uint32Array, lo: number, hi: number, frame: number): number {
  let from = lo;
  let to = hi;
  while (from < to) {
    const mid = (from + to) >>> 1;
    if (frames[mid] <= frame) from = mid + 1;
    else to = mid;
  }
  return from - lo;
}

const span = { a: 0, b: -1, s: 0 };

function locate(frames: Uint32Array, lo: number, hi: number, frame: number): boolean {
  if (lo >= hi) return false;
  const after = countAtOrBefore(frames, lo, hi, frame);
  if (after === 0) {
    span.a = lo;
    span.b = -1;
    return true;
  }
  const a = lo + after - 1;
  const b = lo + after;
  span.a = a;
  span.b = b < hi && frames[a] !== frame ? b : -1;
  if (span.b >= 0) span.s = (frame - frames[a]) / (frames[b] - frames[a]);
  return true;
}

const qa = [0, 0, 0, 0];
const qb = [0, 0, 0, 0];

function rotationValue(w: TrackWindow, i: number, out: number[]): void {
  const scale = ((1 << (w.rotationBits - 1)) - 1) / Math.SQRT1_2;
  const k = [w.rotationA[i] / scale, w.rotationB[i] / scale, w.rotationC[i] / scale];
  const dropped = Math.sqrt(Math.max(1 - (k[0] * k[0] + k[1] * k[1] + k[2] * k[2]), 0));
  let next = 0;
  for (let c = 0; c < 4; c++) out[c] = c === w.rotationDropped[i] ? dropped : k[next++];
}

export interface UnitPlace {
  x: number;
  z: number;
  /** Where the unit's front points on the map. */
  fx: number;
  fz: number;
}

/** `transformAt`: unit `unit`'s place and facing at `frame`. False when it has no keys. */
export function transformAt(w: TrackWindow, unit: number, frame: number, out: UnitPlace): boolean {
  if (!locate(w.transformFrame, w.unitTransformStart[unit], w.unitTransformStart[unit + 1], frame)) return false;
  const { a, b, s } = span;
  rotationValue(w, a, qa);
  let q = qa;
  if (b < 0) {
    out.x = w.transformX[a];
    out.z = w.transformZ[a];
  } else {
    rotationValue(w, b, qb);
    out.x = w.transformX[a] + (w.transformX[b] - w.transformX[a]) * s;
    out.z = w.transformZ[a] + (w.transformZ[b] - w.transformZ[a]) * s;
    const sign = qa[0] * qb[0] + qa[1] * qb[1] + qa[2] * qb[2] + qa[3] * qb[3] < 0 ? -1 : 1;
    const blend = [0, 1, 2, 3].map((c) => qa[c] * (1 - s) + sign * qb[c] * s);
    const length = Math.hypot(...blend);
    if (length > 0) q = blend.map((v) => v / length);
  }
  const [x, y, z, ww] = q;
  out.fx = 2 * (x * z + ww * y);
  out.fz = 1 - 2 * (x * x + y * y);
  return true;
}

/** Build progress at `frame`, 0 to 1, in a straight line between keys. 1 when the unit has no status keys. */
export function buildAt(w: TrackWindow, unit: number, frame: number): number {
  if (!locate(w.statusFrame, w.unitStatusStart[unit], w.unitStatusStart[unit + 1], frame)) return 1;
  const { a, b, s } = span;
  const at = b < 0 ? w.statusBuild[a] : w.statusBuild[a] + (w.statusBuild[b] - w.statusBuild[a]) * s;
  return at / FRACTION_FULL;
}

/** Health at `frame` as a part of the unit's most, 0 to 1, in a straight line between keys. Null when the unit has no status keys. */
export function healthAt(w: TrackWindow, unit: number, frame: number): number | null {
  if (!locate(w.statusFrame, w.unitStatusStart[unit], w.unitStatusStart[unit + 1], frame)) return null;
  const { a, b, s } = span;
  const at = b < 0 ? w.statusHealth[a] : w.statusHealth[a] + (w.statusHealth[b] - w.statusHealth[a]) * s;
  return at / FRACTION_FULL;
}

/** The bits of a unit's state. A bit this reader does not know is not set. */
export const UnitState = {
  On: 1,
  Cloaked: 2,
  /** Stunned by paralysis. Being carried does not count. */
  Stunned: 4,
  /** A transport is carrying it. */
  Carried: 8,
} as const;

const KNOWN_STATE_BITS = UnitState.On | UnitState.Cloaked | UnitState.Stunned | UnitState.Carried;

/** The unit's last status key at or before `frame`, else its first, or -1 when it has none. */
function heldKey(w: TrackWindow, unit: number, frame: number): number {
  const lo = w.unitStatusStart[unit];
  const hi = w.unitStatusStart[unit + 1];
  if (lo >= hi) return -1;
  return lo + Math.max(countAtOrBefore(w.statusFrame, lo, hi, frame) - 1, 0);
}

/** The unit's `UnitState` bits at `frame`, held until the next key. Null when the track is from before recorder version 7 or the unit has no status keys. */
export function flagsAt(w: TrackWindow, unit: number, frame: number): number | null {
  if (!w.statusFlags) return null;
  const key = heldKey(w, unit, frame);
  return key < 0 ? null : w.statusFlags[key] & KNOWN_STATE_BITS;
}

/** Shield charge at `frame` as a part of the unit type's `shieldPower`, 0 to 1, in a straight line between keys. 0 for a unit with no shield. Null when the track is from before recorder version 7 or the unit has no status keys. */
export function shieldAt(w: TrackWindow, unit: number, frame: number): number | null {
  if (!w.statusShield || !locate(w.statusFrame, w.unitStatusStart[unit], w.unitStatusStart[unit + 1], frame)) return null;
  const { a, b, s } = span;
  const at = b < 0 ? w.statusShield[a] : w.statusShield[a] + (w.statusShield[b] - w.statusShield[a]) * s;
  return at / FRACTION_FULL;
}

/** Shots the unit's stockpile holds at `frame`, held until the next key. Null when the track is from before recorder version 7 or the unit has no status keys. */
export function stockpileAt(w: TrackWindow, unit: number, frame: number): number | null {
  if (!w.statusStockpile) return null;
  const key = heldKey(w, unit, frame);
  return key < 0 ? null : w.statusStockpile[key];
}

/** The bits of what an ally team knows of a unit. */
export const Sight = {
  /** In line of sight. */
  Los: 1,
  /** On radar. */
  Radar: 2,
} as const;

/** Ally team `allyTeam`'s `Sight` bits for the unit at `frame`, held until the next key. Null when the track is from before recorder version 11. 0 for a unit with no status keys. */
export function sightAt(w: TrackWindow, unit: number, frame: number, allyTeam: number): number | null {
  if (!w.statusSight) return null;
  if (allyTeam < 0 || allyTeam >= w.sightStride) return 0;
  const key = heldKey(w, unit, frame);
  return key < 0 ? 0 : w.statusSight[key * w.sightStride + allyTeam];
}

/** The unit's entry in a window by its serial number, or -1 when it is not in the window. */
export function entryOf(rows: UnitRows, serial: number): number {
  return rows.unitSerial.indexOf(serial);
}

/** The unit's team at `frame`: its last team key at or before it, else its team at the window's start. */
export function teamAt(w: TrackWindow, unit: number, frame: number): number {
  const lo = w.unitTeamKeyStart[unit];
  const after = countAtOrBefore(w.teamKeyFrame, lo, w.unitTeamKeyStart[unit + 1], frame);
  return after === 0 ? w.unitTeam[unit] : w.teamKeyTeam[lo + after - 1];
}

/** What a target key points at. A kind not listed here is read as nothing. */
export const TargetKind = {
  Nothing: 0,
  Unit: 1,
  Feature: 2,
  Projectile: 4,
  Building: 16,
  ReclaimingUnit: 17,
  ReclaimingFeature: 18,
  Resurrecting: 19,
  Capturing: 20,
  Position: 128,
  Terraforming: 129,
} as const;

const KNOWN_TARGET_KINDS: ReadonlySet<number> = new Set(Object.values(TargetKind));

export interface TargetMark {
  kind: number;
  /** An index in the window's units or projectiles or in the features, by kind. 0 for a position. */
  ref: number;
  /** Elmos, for a position or terraforming, else NaN. */
  x: number;
  z: number;
  /** Builder work's build power, 0 to 1. 0 for a weapon. */
  power: number;
}

/**
 * The target of weapon `weapon` (from 1, or 0 for builder work) of unit `unit`
 * at `frame`: its last key at or before it. False when it has none then, or
 * the key is nothing or a kind this reader does not know.
 */
export function targetAt(w: TrackWindow, unit: number, weapon: number, frame: number, out: TargetMark): boolean {
  for (let t = w.unitTargetStart[unit]; t < w.unitTargetStart[unit + 1]; t++) {
    if (w.targetWeapon[t] !== weapon) continue;
    const lo = w.targetKeyStart[t];
    const after = countAtOrBefore(w.targetFrame, lo, w.targetKeyStart[t + 1], frame);
    if (after === 0) return false;
    const key = lo + after - 1;
    const kind = w.targetKind[key];
    if (kind === TargetKind.Nothing || !KNOWN_TARGET_KINDS.has(kind)) return false;
    out.kind = kind;
    out.ref = w.targetRef[key];
    out.x = w.targetX[key];
    out.z = w.targetZ[key];
    out.power = w.targetPower[key] / 255;
    return true;
  }
  return false;
}

/** Calls `visit` with each unit alive at `frame`. */
export function forEachAliveUnit(w: TrackWindow, frame: number, visit: (unit: number) => void): void {
  for (let i = 0; i < w.unitCount; i++) {
    if (w.unitFirst[i] <= frame && w.unitLast[i] >= frame) visit(i);
  }
}

export interface ShotPlace {
  x: number;
  z: number;
  /** Elmos a frame. */
  vx: number;
  vz: number;
}

/**
 * `projectileAt`: a shot's place and velocity at `frame`. Between two keys `n`
 * frames apart the place is the cubic through both places that matches both
 * velocities, and the velocity is its slope divided by `n`. False when the
 * shot has no keys.
 */
export function projectileAt(w: TrackWindow, shot: number, frame: number, out: ShotPlace): boolean {
  if (!locate(w.shotFrame, w.projectileKeyStart[shot], w.projectileKeyStart[shot + 1], frame)) return false;
  const { a, b, s } = span;
  if (b < 0) {
    out.x = w.shotX[a];
    out.z = w.shotZ[a];
    out.vx = w.shotVx[a];
    out.vz = w.shotVz[a];
    return true;
  }
  const n = w.shotFrame[b] - w.shotFrame[a];
  const s2 = s * s;
  const s3 = s2 * s;
  const h00 = 2 * s3 - 3 * s2 + 1;
  const h10 = s3 - 2 * s2 + s;
  const h01 = -2 * s3 + 3 * s2;
  const h11 = s3 - s2;
  const d00 = 6 * s2 - 6 * s;
  const d10 = 3 * s2 - 4 * s + 1;
  const d01 = -6 * s2 + 6 * s;
  const d11 = 3 * s2 - 2 * s;
  out.x = h00 * w.shotX[a] + h10 * n * w.shotVx[a] + h01 * w.shotX[b] + h11 * n * w.shotVx[b];
  out.z = h00 * w.shotZ[a] + h10 * n * w.shotVz[a] + h01 * w.shotZ[b] + h11 * n * w.shotVz[b];
  out.vx = (d00 * w.shotX[a] + d10 * n * w.shotVx[a] + d01 * w.shotX[b] + d11 * n * w.shotVx[b]) / n;
  out.vz = (d00 * w.shotZ[a] + d10 * n * w.shotVz[a] + d01 * w.shotZ[b] + d11 * n * w.shotVz[b]) / n;
  return true;
}

/** Calls `visit` with each shot in flight at `frame`. */
export function forEachAliveProjectile(w: TrackWindow, frame: number, visit: (shot: number) => void): void {
  for (let i = 0; i < w.projectileCount; i++) {
    if (w.projectileFirst[i] <= frame && w.projectileLast[i] >= frame) visit(i);
  }
}

/** The weapon a piece of debris has, which is none. */
const DEBRIS = 65_535;

/** Where a shot landed or a unit died. The same object is passed to every visit. */
export interface ExplosionMark {
  /** Elmos. */
  x: number;
  z: number;
  /** Frames since it ended, at least 1. */
  age: number;
  /** A unit's death, not a shot landing. */
  death: boolean;
}

const mark: ExplosionMark = { x: 0, z: 0, age: 0, death: false };
const lastPlace: UnitPlace = { x: 0, z: 0, fx: 0, fz: 0 };

/**
 * Coilbox's `forEachExplosion`: calls `visit` for every shot that landed and
 * every unit that died in the `within` frames before `frame`, in `w` and, for
 * what ended before `w` began, in `earlier`. The track records no explosions,
 * so each is worked out from the end of something. Debris is no explosion. A
 * shot or unit that carries on into the next window has its last frame here on
 * the window's own last frame, which is never before a frame of this window,
 * so it is not taken for an end. Anything still there when the recording
 * stops has no frame after its last, so it never counts.
 */
export function forEachExplosion(w: TrackWindow, earlier: TrackWindow | undefined, frame: number, within: number, visit: (explosion: ExplosionMark) => void): void {
  scanEnds(w, frame, within, Number.POSITIVE_INFINITY, visit);
  if (earlier) scanEnds(earlier, frame, within, w.startFrame, visit);
}

function scanEnds(w: TrackWindow, frame: number, within: number, until: number, visit: (explosion: ExplosionMark) => void): void {
  const ended = (last: number) => last < frame && last < until && frame - last <= within;
  mark.death = false;
  for (let i = 0; i < w.projectileCount; i++) {
    const last = w.projectileLast[i];
    if (!ended(last) || w.projectileWeapon[i] === DEBRIS) continue;
    // A projectile always has a key at its last frame.
    const key = w.projectileKeyStart[i + 1] - 1;
    mark.x = w.shotX[key];
    mark.z = w.shotZ[key];
    mark.age = frame - last;
    visit(mark);
  }
  mark.death = true;
  for (let i = 0; i < w.unitCount; i++) {
    const last = w.unitLast[i];
    if (!ended(last) || !transformAt(w, i, last, lastPlace)) continue;
    mark.x = lastPlace.x;
    mark.z = lastPlace.z;
    mark.age = frame - last;
    visit(mark);
  }
}

/** A window's unit entries alone, enough to follow one unit's life across windows. */
export type UnitRows = Pick<TrackWindow, "unitSerial" | "unitId" | "unitFlags" | "unitFirst" | "unitLast">;

/** Windows kept decoded: the one shown and the ones either side of it. */
const KEPT_WINDOWS = 3;

/**
 * An open track. It holds the header, the index, the info and the features, and keeps the
 * last few windows it decoded. A window is fetched and decoded once however
 * often it is asked for while it loads.
 */
export class Track {
  private readonly windows = new Map<number, TrackWindow>();
  private readonly loading = new Map<number, Promise<TrackWindow>>();
  /** Unit entries of windows read only for them, kept for the page's life since they are small. */
  private readonly rows = new Map<number, Promise<UnitRows>>();

  private constructor(
    readonly header: TrackHeader,
    readonly info: TrackInfo,
    readonly features: TrackFeatures,
    private readonly index: Uint32Array,
    private readonly fetcher: Fetcher,
    private readonly inflate: Inflate,
  ) {}

  static async open(fetcher: Fetcher, inflate: Inflate): Promise<Track> {
    const header = readHeader(await fetcher(0, HEADER_BYTES - 1));
    const indexBytes = header.windowCount * INDEX_ENTRY;
    const index = readIndex(await fetcher(header.headerSize, header.headerSize + indexBytes - 1), header.windowCount);
    const infoStart = header.infoBlock * BLOCK;
    const featuresStart = header.featuresBlock * BLOCK;
    const hasFeatures = header.featuresLength > 0;
    // The features chunk follows the info chunk, so both come in one range.
    const end = hasFeatures ? Math.max(infoStart + header.infoLength, featuresStart + header.featuresLength) : infoStart + header.infoLength;
    const from = hasFeatures ? Math.min(infoStart, featuresStart) : infoStart;
    const both = await fetcher(from, end - 1);
    const info = readInfo(await inflate(new Uint8Array(both, infoStart - from, header.infoLength)));
    const features = hasFeatures ? readFeatures(await inflate(new Uint8Array(both, featuresStart - from, header.featuresLength)), header) : NO_FEATURES;
    return new Track(header, info, features, index, fetcher, inflate);
  }

  /** The window if it is decoded, else undefined. */
  peek(k: number): TrackWindow | undefined {
    return this.windows.get(k);
  }

  window(k: number): Promise<TrackWindow> {
    const kept = this.windows.get(k);
    if (kept) return Promise.resolve(kept);
    let pending = this.loading.get(k);
    if (!pending) {
      pending = this.load(k).finally(() => this.loading.delete(k));
      this.loading.set(k, pending);
    }
    return pending;
  }

  /** Window `k`'s unit entries, from the decoded window when it is kept, else read on their own without taking a kept window's place. */
  unitRows(k: number): Promise<UnitRows> {
    const kept = this.windows.get(k);
    if (kept) return Promise.resolve(kept);
    let rows = this.rows.get(k);
    if (!rows) {
      rows = this.chunk(k).then((chunk) => {
        const c = readColumns(chunk);
        const n = c.get(2)?.length ?? 0;
        const [startFrame] = windowFrames(this.header, k);
        const offsets = (id: number) => Uint32Array.from(c.get(id) ?? new Uint16Array(n), (offset) => startFrame + offset);
        return {
          unitSerial: (c.get(2) as Uint32Array | undefined) ?? new Uint32Array(0),
          unitId: (c.get(1) as Uint16Array | undefined) ?? new Uint16Array(n),
          unitFlags: (c.get(5) as Uint8Array | undefined) ?? new Uint8Array(n),
          unitFirst: offsets(6),
          unitLast: offsets(7),
        };
      });
      rows.catch(() => this.rows.delete(k));
      this.rows.set(k, rows);
    }
    return rows;
  }

  /** The first frame of the unit with `serial`, which is in window `k`, going back through the windows before while it was there. */
  async firstFrameOf(serial: number, k: number): Promise<number> {
    for (;;) {
      const rows = await this.unitRows(k);
      const i = entryOf(rows, serial);
      if (i < 0) throw new TrackError(`Unit ${serial} is not in window ${k}.`);
      if (k === 0 || (rows.unitFlags[i] & 1) === 0) return rows.unitFirst[i];
      k--;
    }
  }

  /** The last frame of the unit with `serial` in window `k` or the nearest window before it that holds it. Null when none does. */
  async lastFrameBefore(serial: number, k: number): Promise<number | null> {
    for (; k >= 0; k--) {
      const rows = await this.unitRows(k);
      const i = entryOf(rows, serial);
      if (i >= 0) return rows.unitLast[i];
    }
    return null;
  }

  private async chunk(k: number): Promise<ArrayBuffer> {
    const offset = this.index[k * 2];
    const length = this.index[k * 2 + 1];
    return this.inflate(new Uint8Array(await this.fetcher(offset, offset + length - 1)));
  }

  private async load(k: number): Promise<TrackWindow> {
    const w = readWindow(await this.chunk(k), this.header, k);
    this.windows.set(k, w);
    // Forget the window furthest from this one.
    while (this.windows.size > KEPT_WINDOWS) {
      let far = k;
      for (const held of this.windows.keys()) if (Math.abs(held - k) > Math.abs(far - k)) far = held;
      this.windows.delete(far);
    }
    return w;
  }
}

/**
 * Fetches byte ranges of a track at `url`. A server that ignores the range and
 * sends the whole file is read from that one copy after.
 */
export function httpFetcher(url: string, fetchImpl: (url: string, init: RequestInit) => Promise<Response> = fetch): Fetcher {
  let whole: Promise<ArrayBuffer> | null = null;
  return async (start, end) => {
    if (whole) return (await whole).slice(start, end + 1);
    const response = await fetchImpl(url, { headers: { Range: `bytes=${start}-${end}` } });
    if (response.status === 206) return response.arrayBuffer();
    if (response.status === 200) {
      // Reads already on their way share the first copy.
      if (!whole) {
        const download = response.arrayBuffer();
        whole = download;
        // A download that fails is forgotten, so the next read asks again.
        download.catch(() => {
          if (whole === download) whole = null;
        });
      }
      return (await whole).slice(start, end + 1);
    }
    throw new TrackError(`The mirror answered ${response.status} for the track.`);
  };
}

/** Decompresses a zlib stream with the browser's own `DecompressionStream`. */
export const browserInflate: Inflate = async (bytes) => {
  const stream = new Blob([bytes as BlobPart]).stream().pipeThrough(new DecompressionStream("deflate"));
  return new Response(stream).arrayBuffer();
};
