// The server side is `App\Domain\Assets\ImageHeader`.

/**
 * What the bytes of an upload actually are, read out of the first few kilobytes
 * (issue #105).
 *
 * Format only. The rules on how big a picture may be are the caller's, so one
 * can change without anyone touching a byte offset.
 *
 * It parses headers and uses no image library: the facts are all near the start
 * of a PNG (IHDR) or a WebP (RIFF chunks), and untrusted bytes never reach a
 * decoder.
 *
 * The parse is deliberately shallow. It reads what the file says about itself
 * and does not verify that the rest of the file agrees, because the alternative
 * is a decode. A file that lies past its header is a picture that fails to
 * render, which the moderation queue catches. A file that lies in its header is
 * refused here.
 */

/**
 * How much of the file to hand {@link readImageHeader}.
 *
 * Everything it reads is inside the first 32 bytes of a plain file. The margin
 * is for extended WebP, where the image chunk sits after whatever metadata
 * chunks came first, and it bounds the scan: a file whose image chunk is past
 * this is unreadable rather than worth streaming more of.
 *
 * 4096 was too little: Chrome's `canvas.toBlob("image/webp")` puts an `ALPH`
 * chunk before the `VP8 ` one, and a 448x448 transparent PNG converted while
 * building #359 put it at byte 4128. 65536 leaves over ten times that room and
 * is small next to the 512 KiB a picture may weigh.
 */
export const IMAGE_HEADER_BYTES = 65536;

export interface ImageHeader {
  /** The type the bytes are, which is not necessarily the type declared. */
  mime: "image/png" | "image/webp";
  width: number;
  height: number;
}

const PNG_SIGNATURE = [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a];

function fourcc(bytes: Uint8Array, at: number): string {
  return String.fromCharCode(bytes[at], bytes[at + 1], bytes[at + 2], bytes[at + 3]);
}

function u32be(bytes: Uint8Array, at: number): number {
  return bytes[at] * 0x1000000 + ((bytes[at + 1] << 16) | (bytes[at + 2] << 8) | bytes[at + 3]);
}

function u32le(bytes: Uint8Array, at: number): number {
  return (
    bytes[at] + bytes[at + 1] * 0x100 + bytes[at + 2] * 0x10000 + bytes[at + 3] * 0x1000000
  );
}

function u24le(bytes: Uint8Array, at: number): number {
  return bytes[at] + bytes[at + 1] * 0x100 + bytes[at + 2] * 0x10000;
}

function u16le(bytes: Uint8Array, at: number): number {
  return bytes[at] + bytes[at + 1] * 0x100;
}

/**
 * PNG. The signature is eight bytes and IHDR is required to be the first chunk,
 * so width and height are at fixed offsets.
 */
function readPng(bytes: Uint8Array): ImageHeader | null {
  if (bytes.length < 26) return null;
  if (PNG_SIGNATURE.some((byte, index) => bytes[index] !== byte)) return null;
  if (fourcc(bytes, 12) !== "IHDR") return null;

  return {
    mime: "image/png",
    width: u32be(bytes, 16),
    height: u32be(bytes, 20),
  };
}

/**
 * The still image chunk of a RIFF container, and where its payload starts.
 *
 * A plain file has it first. An extended file starts with VP8X and may put
 * metadata or an alpha plane before it, so the chunks are walked. An animation
 * has no top level image chunk at all, only frames, and comes back null: the
 * hub stores stills, and measuring a canvas it cannot read a picture out of
 * would accept one.
 */
function findImageChunk(bytes: Uint8Array): { kind: string; at: number } | null {
  let at = 12;

  while (at + 8 <= bytes.length) {
    const kind = fourcc(bytes, at);
    const size = u32le(bytes, at + 4);
    if (kind === "VP8 " || kind === "VP8L") return { kind, at: at + 8 };
    at += 8 + size + (size % 2);
  }

  return null;
}

/**
 * WebP. Three shapes, and the dimensions are in a different place in each.
 *
 * - `VP8 ` is lossy. Past the three byte frame tag and the three byte sync code
 *   are two 14 bit dimensions, each with two scaling bits above it.
 * - `VP8L` is lossless. One signature byte, then 14 bits of width minus one and
 *   14 bits of height minus one, packed little endian.
 * - `VP8X` is the extended container, and its canvas size is what the file is,
 *   whatever the image chunk inside it says.
 */
function readWebp(bytes: Uint8Array): ImageHeader | null {
  if (bytes.length < 30) return null;
  if (fourcc(bytes, 0) !== "RIFF" || fourcc(bytes, 8) !== "WEBP") return null;

  const image = findImageChunk(bytes);
  if (!image) return null;

  const common = { mime: "image/webp" } as const;

  if (fourcc(bytes, 12) === "VP8X") {
    return { ...common, width: u24le(bytes, 24) + 1, height: u24le(bytes, 27) + 1 };
  }

  if (image.kind === "VP8L") {
    if (bytes[image.at] !== 0x2f) return null;
    const packed = u32le(bytes, image.at + 1);
    return {
      ...common,
      width: (packed & 0x3fff) + 1,
      height: ((packed >>> 14) & 0x3fff) + 1,
    };
  }

  const sync = image.at + 3;
  if (bytes[sync] !== 0x9d || bytes[sync + 1] !== 0x01 || bytes[sync + 2] !== 0x2a) return null;

  return {
    ...common,
    width: u16le(bytes, image.at + 6) & 0x3fff,
    height: u16le(bytes, image.at + 8) & 0x3fff,
  };
}

/**
 * What the bytes say they are, or null when they are not a PNG or a WebP the
 * hub can measure.
 *
 * Null rather than a throw or a guess. The caller turns it into a refusal.
 */
export function readImageHeader(bytes: Uint8Array): ImageHeader | null {
  const header = readPng(bytes) ?? readWebp(bytes);
  if (!header) return null;

  return header.width > 0 && header.height > 0 ? header : null;
}
