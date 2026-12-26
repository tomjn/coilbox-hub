/**
 * How every coilbox container names the game it targets (issue #1335).
 *
 * Before this, each kind spelled it differently: a setup pack wrote
 * `game.name` with the full archive string ("SplinterFaction 0.1.78"), a
 * challenge wrote `settings.game.shortname` with the modinfo shortname ("BA"),
 * and presets, campaigns and scenarios wrote a bare `gameName`. Two items
 * targeting the same game were therefore unrecognisable as such, so anything
 * listing shared items (Coilbox Hub filters by game) could only filter within
 * one kind.
 *
 * One shape now carries both spellings side by side, because dropping either
 * loses something the reader cannot recover:
 *
 * - `name` is the exact archive name. It pins one build, which is what a setup
 *   pack, preset, campaign or scenario needs to launch the same battle.
 * - `shortname` is the modinfo shortname. It is stable across versions, so it
 *   is what a human filters or groups by, and it is the only thing a challenge
 *   has: a challenge deliberately resolves to the newest installed build.
 *
 * Both fields are optional and at least one must be present, because neither is
 * always knowable. A challenge that pins no build has no `name`. An item whose
 * game coilbox has never read a modinfo for has no `shortname`, since the
 * shortname only exists in the game's modinfo and coilbox reads that from an
 * installed archive.
 *
 * The shape sits at the top of each kind's payload as `game`, so a consumer
 * reads one field in one place whatever the kind.
 */

export interface GameIdentity {
  /** Exact installed archive name, e.g. "SplinterFaction 0.1.78". Absent when
   * the item deliberately pins no build. */
  name?: string;
  /** modinfo shortname, e.g. "BA". Absent when it could not be read, which
   * means the game was not installed where the item was exported. */
  shortname?: string;
}

function trimmedString(value: unknown): string | undefined {
  if (typeof value !== "string") return undefined;
  const trimmed = value.trim();
  return trimmed === "" ? undefined : trimmed;
}

/**
 * Narrow an untrusted value to a {@link GameIdentity}, or `null` when it names
 * no game at all.
 *
 * Accepts the old spellings so a code shared before issue #1335 normalises to
 * the same shape as one shared after: a bare string is an archive name, and
 * `gameName` and `pinnedName` are both read as `name`.
 */
export function parseGameIdentity(value: unknown): GameIdentity | null {
  if (typeof value === "string") {
    const name = trimmedString(value);
    return name ? { name } : null;
  }
  if (typeof value !== "object" || value === null) return null;
  const v = value as Record<string, unknown>;
  const name =
    trimmedString(v.name) ??
    trimmedString(v.gameName) ??
    trimmedString(v.pinnedName);
  const shortname = trimmedString(v.shortname);
  if (!name && !shortname) return null;
  return { ...(name ? { name } : {}), ...(shortname ? { shortname } : {}) };
}
