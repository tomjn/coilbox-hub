/** Builds decompressed track chunks for tests, as Coilbox's format page lays them out. */

export type Written = Uint8Array | Uint16Array | Int16Array | Uint32Array | Int32Array | Float32Array;
const TYPE_CODES = new Map<Function, number>([
  [Uint8Array, 1],
  [Uint16Array, 2],
  [Int16Array, 3],
  [Uint32Array, 4],
  [Int32Array, 5],
  [Float32Array, 6],
]);

/** A decompressed chunk as the format page lays one out: a count, a table of columns, then each column's values. */
export function chunkOf(columns: Record<number, Written>): ArrayBuffer {
  const ids = Object.keys(columns).map(Number);
  let at = 4 + ids.length * 12;
  const placed = ids.map((id) => {
    at = Math.ceil(at / 4) * 4;
    const offset = at;
    at += columns[id].byteLength;
    return offset;
  });
  const out = new ArrayBuffer(at);
  const v = new DataView(out);
  v.setUint32(0, ids.length, true);
  ids.forEach((id, i) => {
    const values = columns[id];
    v.setUint16(4 + i * 12, id, true);
    v.setUint16(6 + i * 12, TYPE_CODES.get(values.constructor)!, true);
    v.setUint32(8 + i * 12, placed[i], true);
    v.setUint32(12 + i * 12, values.length, true);
    new Uint8Array(out, placed[i], values.byteLength).set(new Uint8Array(values.buffer, values.byteOffset, values.byteLength));
  });
  return out;
}
