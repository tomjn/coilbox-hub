/**
 * Keep the files vendored from coilbox byte identical to their originals.
 *
 * The hub has to read exactly the format the app writes. If a definition
 * drifts the failure is silent: the hub accepts an upload the app will refuse,
 * or reads map facts the app wrote differently, and nobody finds out until a
 * user complains. So the files are vendored rather than reimplemented, and this
 * script is the only thing allowed to write them.
 *
 *   bun run sync:vendor           write the vendored copies from coilbox main
 *   bun run sync:vendor --check   report drift and change nothing
 *
 * `--check` is what CI runs. It compares the blob hash on coilbox main against
 * the one recorded in each file's `.source.json`, so it detects both an
 * upstream change and a local edit to a vendored file.
 */

export {}; // top level await needs this file to be a module

const REPO = "tomjn/coilbox";
const REF = "main";

/** Where the PHP hub reads its vendored files. */
const VENDOR = "hub-php/resources/vendor";

/** How often a file is asked for. The waits between tries are 2, 4, 8 and 16 seconds. */
const TRIES = 5;

interface VendorGroup {
  /** Directory in coilbox the file comes from. */
  dir: string;
  /** The file, the same name in both places. */
  file: string;
}

const GROUPS: VendorGroup[] = [
  // The asset vocabulary (#165): the variant names, the per class caps and the
  // encode profiles. Both sides enforce it, so a disagreement is a 400 or a
  // 413 on somebody else's machine rather than anything either repo can see.
  // `/api/v1/auth` serves its sha256 so a client can tell it is behind.
  { dir: "shared", file: "asset-vocabulary.json" },
  // The map catalog (#185): the catalog version, the fact field list with its
  // units, the metal clustering parameters and the request caps. Served on
  // `/api/v1/auth` as its own digest, because a client's response to each file
  // moving is different.
  { dir: "shared", file: "map-catalog.json" },
  // The branding catalog (#285), which brands an installed game with a banner,
  // a logo and display-name overrides.
  { dir: ".", file: "catalog.json" },
  // What coilbox's Rust compiler and packer make of a set of projects (#418).
  // The hub's workshop code is a port of the packer, and this fixture holds the
  // port to the original.
  { dir: "crates/tauri-plugin-coilbox-workshop/tests/fixtures", file: "bar-pack-golden.json" },
];

interface SourceRecord {
  repo: string;
  ref: string;
  dir: string;
  files: Record<string, string>; // filename -> blob sha
  sha256: Record<string, string>; // filename -> sha256 of the bytes
}

/** Git's blob hash for some content, so a local edit is caught by the same
 * comparison as an upstream change. Matches what the GitHub API reports. */
async function gitBlobSha(content: string): Promise<string> {
  const body = new TextEncoder().encode(content);
  const header = new TextEncoder().encode(`blob ${body.length}\0`);
  const joined = new Uint8Array(header.length + body.length);
  joined.set(header);
  joined.set(body, header.length);
  const digest = await crypto.subtle.digest("SHA-1", joined);
  return Array.from(new Uint8Array(digest))
    .map((b) => b.toString(16).padStart(2, "0"))
    .join("");
}

/**
 * The sha256 of some content, lowercase hex.
 *
 * Recorded as well as the blob hash because `/api/v1/auth` serves the
 * vocabulary and catalog digests for a client to compare against its own copy
 * (#165), and a test holds the hub's served digest to this record.
 */
async function sha256(content: string): Promise<string> {
  const digest = await crypto.subtle.digest(
    "SHA-256",
    new TextEncoder().encode(content),
  );
  return Array.from(new Uint8Array(digest))
    .map((b) => b.toString(16).padStart(2, "0"))
    .join("");
}

async function fetchUpstream(dir: string, file: string): Promise<string> {
  const url = `https://api.github.com/repos/${REPO}/contents/${dir}/${file}?ref=${REF}`;
  const headers: Record<string, string> = {
    accept: "application/vnd.github.raw+json",
  };
  // CI passes its job token, which has a higher rate limit than no token.
  const token = process.env.GITHUB_TOKEN;
  if (token) headers.authorization = `Bearer ${token}`;
  // GitHub sometimes cannot serve a file for a while, so a 5xx or a failed
  // connection is tried again, waiting longer each time. Any other status,
  // such as a 404, is not.
  for (let attempt = 1; ; attempt++) {
    let status: number | undefined;
    try {
      const response = await fetch(url, { headers });
      if (response.ok) return await response.text();
      status = response.status;
    } catch (error) {
      if (attempt === TRIES) throw error;
    }
    if (status === 403 || status === 429) {
      throw new Error(
        `Could not read ${url}: ${status}. GitHub refused the request, most likely because of its rate limit. ` +
          `Retrying now will not help. Wait for the limit to reset, or set GITHUB_TOKEN for a higher one.`,
      );
    }
    if (status !== undefined && (status < 500 || attempt === TRIES)) {
      throw new Error(`Could not read ${url}: ${status}`);
    }
    await Bun.sleep(1000 * 2 ** attempt);
  }
}

function fail(message: string): never {
  console.error(message);
  process.exit(1);
}

const check = process.argv.includes("--check");

for (const group of GROUPS) {
  const { dir, file } = group;
  const path = `${VENDOR}/${file}`;
  const record = `${VENDOR}/${file.replace(/\.json$/, "")}.source.json`;
  const upstream = await fetchUpstream(dir, file);
  const upstreamSha = await gitBlobSha(upstream);
  const recordFile = Bun.file(record);
  const previous = (await recordFile.exists())
    ? ((await recordFile.json()) as SourceRecord)
    : null;

  if (check) {
    if (!previous) fail(`No ${record}. Run: bun run sync:vendor`);
    const vendored = await Bun.file(path).text();
    const recordedSha = previous.files[file];
    if ((await gitBlobSha(vendored)) !== recordedSha) {
      fail(
        `${path} has been edited locally. It is vendored from ${REPO} and must not be changed here.\n` +
          `Change it in ${REPO} instead, then run: bun run sync:vendor`,
      );
    }
    if (upstreamSha !== recordedSha) {
      fail(
        `${REPO} ${dir}/${file} has moved on since this copy was taken.\n` +
          `  vendored ${recordedSha}\n  upstream ${upstreamSha}\n` +
          `Run: bun run sync:vendor`,
      );
    }
    if (previous.sha256?.[file] !== (await sha256(vendored))) {
      fail(
        `${record} records a sha256 for ${file} that is not the sha256 of the file.\n` +
          `Run: bun run sync:vendor`,
      );
    }
    console.log(`In sync with ${REPO} ${dir}/${file}.`);
    continue;
  }

  const next: SourceRecord = {
    repo: REPO,
    ref: REF,
    dir,
    files: { [file]: upstreamSha },
    sha256: { [file]: await sha256(upstream) },
  };

  // Compare what is on disk, not just what was recorded. A locally edited
  // file is the case `--check` tells you to run this to fix.
  const onDisk = await Bun.file(path)
    .text()
    .then(gitBlobSha)
    .catch(() => null);
  if (previous?.files?.[file] === upstreamSha && onDisk === upstreamSha) {
    console.log(`${path} already at ${upstreamSha}, nothing to write.`);
  } else {
    await Bun.write(path, upstream);
    console.log(
      `Wrote ${path} from ${REPO} ${dir}/${file}\n  ${previous?.files?.[file] ?? "(new)"} -> ${upstreamSha}`,
    );
  }

  const serialised = `${JSON.stringify(next, null, 2)}\n`;
  const recorded = (await recordFile.exists()) ? await recordFile.text() : null;
  if (serialised !== recorded) {
    await Bun.write(record, serialised);
  }
}
