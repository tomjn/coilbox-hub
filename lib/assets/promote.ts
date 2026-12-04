import type { SupabaseClient } from "@supabase/supabase-js";
import type { PromotionStore } from "./jobStore";
import { rowIdentity } from "./have";
import { deleteStagedObjects } from "./orphan";
import { assetObjectPath } from "./path";

/**
 * Moving approved pictures out of the staging tier and into the durable one
 * (issue #111). The only writer to the durable tier after the seed, and the
 * only reason the staging bucket stays near empty.
 *
 * Everything approved more than a day ago, in the order it was approved.
 * Not the popular ones, not the large ones: the point is that staging drains,
 * and a staging footprint that keeps growing is then a plain signal that this
 * job has stalled rather than a number somebody has to interpret.
 *
 * ## Nothing here lists the bucket
 *
 * What to promote comes from Postgres, which knows, because every object in
 * the bucket has a row. Reading the bytes back is a plain download from the
 * bucket, and deleting is free. So a run of any size costs no more than the
 * rows it moves.
 *
 * ## The order, and what an interrupted run leaves behind
 *
 * A run must never leave a picture absent from both tiers. It may leave one in
 * both, which costs a little storage until the next run, and that is the
 * direction every step below fails in.
 *
 * 1. Drain. Delete any staging object a previous run promoted and did not get
 *    round to deleting. Fails here: said out loud and carried on past, because
 *    nothing has changed and the next run drains it.
 * 2. Select. Approved, on the staging tier, untouched for a day, and not
 *    marked as holding bytes the store lost (#336). Dies here: nothing has
 *    changed.
 * 3. Read the bytes out of the bucket at the row's path, and write them into
 *    the assets checkout under the content addressed path, which is
 *    recomputed from the row's identity and hash. An object the store will
 *    not return skips its row and the rest of the batch carries on. Dies
 *    here: the working tree of a throwaway checkout is thrown away with it.
 * 4. Re-check that every row is still approved and still on the staging tier,
 *    then commit and push. Dies before the push: nothing durable happened.
 *    Dies after it: the object is in both tiers and every row still says
 *    `bucket`, so the next run redoes the whole batch and the commit is a
 *    no-op because the bytes are already at that path.
 * 5. Wait until the durable tier actually serves the batch. Dies here: same as
 *    the line above, and the next run waits again.
 * 6. Move the rows, in one statement, which is one transaction. Dies part way
 *    through: Postgres rolls it back and no row moved. Dies after it commits:
 *    the rows say `static`, the objects are in both tiers, and each moved row
 *    holds the staging path it used to have in `blob_path`, so step 1 of the
 *    next run finishes the job.
 * 7. Delete the staging objects and clear `blob_path`. Dies between the two:
 *    the next drain deletes an object that is already gone, which the bucket
 *    accepts without complaint. A bucket object is reserved before it is
 *    deleted, and a reservation a dead run leaves is finished by the sweep.
 *
 * There is no step at which the bytes are gone from the staging bucket and not
 * yet in the durable tier, and no step at which a staging object stops being
 * named by a row. Both of those are properties of the order and of
 * `blob_path` rather than of the run going well, which is what
 * `promote.test.ts` kills the run at each step to demonstrate.
 *
 * ## What the atlas (#112) has to hook into
 *
 * The atlas is rebuilt from the durable tier and committed alongside the
 * assets, so a rebuild belongs between step 3 and step 4, working from
 * {@link Promotable.identity} for the rows written in step 3. Everything a
 * rebuild needs is in scope at that point: which games gained a `buildpic`,
 * and a checkout holding the new objects. Putting it there means the atlas and
 * the pictures it packs land in one commit and one push, so the tier is never
 * published with an atlas that disagrees with it, and #119's whole-site
 * republish is paid once rather than twice.
 *
 * It cannot go after step 6. The rows would already say `static` while the
 * atlas the resolver reaches for first still lacks them.
 *
 * ## How the batch interacts with #119
 *
 * Every push to the assets repo tars, uploads and redeploys the entire
 * published site, so the cost of publishing is set by the size of the corpus
 * and not by the size of the batch. One commit and one push per run is
 * therefore the whole of the batching rule, and {@link PROMOTION_BATCH} exists
 * to bound how long a single run takes rather than to spare the deploy.
 */

/**
 * How long an approved picture stays in staging before it moves.
 *
 * A moderation window rather than a storage one: an approval that turns out to
 * be wrong is reversible while the bytes are only in staging, and stops being
 * reversible once they are in a public git history that cannot be rewritten.
 *
 * It was seven days, from #111. That kept every approved picture in the Blob
 * store for a week, and a store that fills up or gets suspended takes all of
 * them with it. One day still gives a moderator the rest of the day to take back an
 * approval, and the daily run means a picture moves one to two days after it
 * was approved.
 */
export const PROMOTION_AGE_DAYS = 1;

/**
 * How many rows one batch moves.
 *
 * Not a #119 batching rule. One batch is one push whatever this is, so the
 * deploy costs the same for 1 row as for 200. What this bounds is the batch
 * itself: the bytes it reads out of the bucket, and how much work is in
 * flight when something goes wrong. A bulk approval can make thousands due at
 * once, so a run goes on in batches ({@link runPromotionBatches}).
 */
export const PROMOTION_BATCH = 200;

/** Everything promotion needs off a row: the identity and hash the durable
 *  path is recomputed from, the staging path the bytes are read from, and
 *  the length they have to be. The hub's `PromotionJob::due()` reads these. */
export interface PromotableRow {
  id: string;
  game: string | null;
  unit_name: string | null;
  map_name: string | null;
  faction_key: string | null;
  variant: string;
  hash: string;
  mime: string;
  /** Always `bucket`: the only tier a row sits on before it is promoted. */
  tier: "bucket";
  /** The staging pathname, which is the durable path already: the bucket is
   *  content addressed, unlike Vercel Blob before it. */
  path: string;
  bytes: number;
  updated_at: string;
}

/** A row with the durable path worked out, which is the only shape the rest of
 *  the run deals in. */
export interface Promotable {
  row: PromotableRow;
  /** Where it goes in the assets repo, recomputed from the identity and the
   *  hash because the staging path is not it. */
  durable: string;
}

/**
 * The instant a row has to be older than to be promoted.
 *
 * Measured on `updated_at` rather than on `created_at` or on the approval
 * event. `updated_at` is when the row last changed, which for an approved row
 * is when it was approved, and it is the value that does the right thing when
 * a newer archive replaces the bytes: the replacement puts the row back to
 * pending and restarts the wait, so nothing is promoted on the strength
 * of a review somebody gave to different bytes.
 */
export function promotionCutoff(now: Date = new Date()): string {
  return new Date(now.getTime() - PROMOTION_AGE_DAYS * 24 * 60 * 60 * 1000).toISOString();
}

/**
 * How long past due a row can sit before the job has missed a run rather than
 * not reached it yet. The job runs daily (`promote.yml` in the assets repo) and
 * is allowed 60 minutes, so a row due for longer than a day and an hour was due
 * when a run started and was not moved by it.
 */
export const PROMOTION_STALL_HOURS = 25;

/** Where the staging tier stands, for the allowances page. Every count is
 *  null when its query failed, which is not the same as none. */
export interface PromotionStatus {
  /** Approved and still inside the hold. */
  waiting: number | null;
  /** Approved, past the hold, and not moved yet. */
  due: number | null;
  /** When the longest waiting of those became due, or null when none are. */
  dueSince: string | null;
  /** True when that was longer ago than a run can explain. */
  stalled: boolean;
  /** Uploads on the staging tier nobody has reviewed. */
  pending: number | null;
  /** Rows marked as missing their bytes (#336). Promotion skips them, so they
   *  are counted here rather than as due, and each one waits for Coilbox to
   *  upload it again. */
  missing: number | null;
  /** Staging objects promoted and not deleted yet. */
  leftover: number | null;
  /** Rows moved to the durable tier in the last 30 days. */
  promotedRecently: number | null;
  /** The most recent move, or null when there has never been one. */
  lastPromotedAt: string | null;
}

/**
 * Where the staging tier stands. Wants the secret key, for the reason
 * {@link fetchPromotable} gives.
 *
 * The page shows this so that a job which has stopped moving pictures is visible
 * without opening the assets repo's Actions tab. Every count comes from
 * Postgres, which is the same place the job decides from.
 */
export async function fetchPromotionStatus(
  supabase: SupabaseClient,
  now: Date = new Date(),
): Promise<PromotionStatus> {
  const cutoff = promotionCutoff(now);
  const since = new Date(now.getTime() - 30 * 24 * 60 * 60 * 1000).toISOString();

  const count = async (query: PromiseLike<{ count: number | null; error: unknown }>) => {
    const { count: rows, error } = await query;
    return error ? null : (rows ?? 0);
  };
  const assets = () => supabase.from("asset").select("id", { count: "exact", head: true });

  const [waiting, due, oldestDue, pending, missing, leftover, promotedRecently, lastPromoted] =
    await Promise.all([
      count(
        assets()
          .eq("tier", "bucket")
          .eq("moderation", "approved")
          .is("blob_path", null)
          .is("bytes_missing_at", null)
          .gt("updated_at", cutoff),
      ),
      count(
        assets()
          .eq("tier", "bucket")
          .eq("moderation", "approved")
          .is("blob_path", null)
          .is("bytes_missing_at", null)
          .lte("updated_at", cutoff),
      ),
      supabase
        .from("asset")
        .select("updated_at")
        .eq("tier", "bucket")
        .eq("moderation", "approved")
        .is("blob_path", null)
        .is("bytes_missing_at", null)
        .lte("updated_at", cutoff)
        .order("updated_at", { ascending: true })
        .limit(1),
      count(assets().eq("tier", "bucket").eq("moderation", "pending")),
      count(assets().not("bytes_missing_at", "is", null)),
      count(assets().not("blob_path", "is", null)),
      count(assets().gte("promoted_at", since)),
      supabase
        .from("asset")
        .select("promoted_at")
        .not("promoted_at", "is", null)
        .order("promoted_at", { ascending: false })
        .limit(1),
    ]);

  const oldest = oldestDue.error
    ? null
    : ((oldestDue.data?.[0] as { updated_at: string } | undefined)?.updated_at ?? null);
  const dueSince = oldest
    ? new Date(new Date(oldest).getTime() + PROMOTION_AGE_DAYS * 24 * 60 * 60 * 1000).toISOString()
    : null;

  return {
    waiting,
    due,
    dueSince,
    stalled:
      dueSince !== null &&
      now.getTime() - new Date(dueSince).getTime() > PROMOTION_STALL_HOURS * 60 * 60 * 1000,
    pending,
    missing,
    leftover,
    promotedRecently,
    lastPromotedAt: lastPromoted.error
      ? null
      : ((lastPromoted.data?.[0] as { promoted_at: string } | undefined)?.promoted_at ?? null),
  };
}

/**
 * Where a row's bytes go in the durable tier, or null when the identity cannot
 * be spelled as a path.
 *
 * Null should be unreachable: the upload route derives the same path from the
 * same columns and refuses the upload when it comes back null. It is handled
 * anyway, because a row written before a rule changed would otherwise be
 * committed under a path built out of `null`.
 */
export function durablePath(row: PromotableRow): string | null {
  return assetObjectPath(rowIdentity(row), row.hash, row.mime);
}

/**
 * The rows due to move, oldest approval first.
 *
 * Not a row marked as holding bytes the store lost (#336). Reading it would
 * only fail, and if a run kept trying it, enough marked rows would fill every
 * batch and nothing staged since would ever move.
 *
 * The hub works out the moderation hold ({@link PROMOTION_AGE_DAYS}) itself,
 * so the job's token cannot ask for a picture approved a minute ago.
 */
export async function fetchPromotable(
  store: PromotionStore,
  limit: number = PROMOTION_BATCH,
): Promise<PromotableRow[]> {
  try {
    return await store.due(limit);
  } catch (error) {
    throw new Error(`Could not read what is due for promotion: ${message(error)}`);
  }
}

/**
 * Which of these rows are still approved and still on the staging tier.
 *
 * Asked immediately before the push, because the push is permanent. Reading
 * the bytes for a batch takes as long as it takes, and a moderator rejecting
 * something in the middle of it should not have their decision overtaken by a
 * commit to a public history that cannot be rewritten.
 *
 * It narrows the window rather than closing it. A rejection landing between
 * this read and the push still commits the object, and nothing short of doing
 * the two in one transaction with git would change that. What is closed
 * afterwards is the rest of it: `promote_assets` asks the same question again
 * inside the statement that moves the rows, so a rejected row is never moved
 * and its staging copy is never deleted.
 */
export async function stillPromotable(
  store: PromotionStore,
  ids: string[],
): Promise<Set<string>> {
  if (ids.length === 0) return new Set();

  try {
    return new Set(await store.stillDue(ids));
  } catch (error) {
    throw new Error(`Could not re-check the batch before pushing: ${message(error)}`);
  }
}

/** A staging object whose row has already moved, and where that row points
 *  now. */
export interface PendingDeletion {
  id: string;
  /** On a `static` row this is the durable path, which has to be serving
   *  before the staging copy goes. On a `bucket` row a newer archive has
   *  replaced the bytes since, and this is the replacement's staging path. */
  path: string;
  tier: string;
  /** The staging pathname to delete. */
  blob_path: string;
}

/**
 * Staging objects left over from a previous run, whether it was interrupted
 * between moving the rows and deleting them or simply could not reach the
 * bucket.
 *
 * This is the whole reason `blob_path` is a column. `path` has been overwritten
 * with the durable path by then, so without this the object would be one
 * the database cannot name, and #113 finds orphans by enumerating from it.
 */
export async function fetchPendingDeletions(store: PromotionStore): Promise<PendingDeletion[]> {
  try {
    return await store.pendingDeletions();
  } catch (error) {
    throw new Error(`Could not read the pending deletions: ${message(error)}`);
  }
}

/** Move the rows and answer with the ones that actually moved, each with the
 *  staging path it is now the only record of. */
export async function promoteRows(
  store: PromotionStore,
  batch: Promotable[],
): Promise<PendingDeletion[]> {
  if (batch.length === 0) return [];

  let moved: { id: string; blob_path: string }[];
  try {
    moved = await store.promote(
      batch.map((item) => item.row.id),
      batch.map((item) => item.durable),
    );
  } catch (error) {
    throw new Error(`Could not move the rows to the durable tier: ${message(error)}`);
  }

  const durable = new Map(batch.map((item) => [item.row.id, item.durable]));

  return moved.map((row) => ({
    id: row.id,
    path: durable.get(row.id) ?? "",
    tier: "static",
    blob_path: row.blob_path,
  }));
}

/** Forget staging objects that have been deleted. */
export async function clearPendingDeletions(
  store: PromotionStore,
  ids: string[],
): Promise<number> {
  if (ids.length === 0) return 0;

  try {
    return await store.clearPromoted(ids);
  } catch (error) {
    throw new Error(`Could not clear the pending deletions: ${message(error)}`);
  }
}

/**
 * Everything the run does outside Postgres, as one set of injected calls.
 *
 * A port per side effect rather than the real thing, because the guarantee
 * this module is for is about the order these happen in and about what a
 * half-finished run leaves behind. Faking them is the only way to kill a run
 * between two of them and look at the state, and the alternative is spending
 * real storage operations and writing test pictures into a git history that
 * is permanent.
 */
export interface PromotionPorts {
  /** The bytes at a staged path. Throws {@link StagingReadError} with 404
   *  when nothing is there, and with the store's status for any other
   *  refusal. */
  readStaged(path: string): Promise<Uint8Array>;
  /** Whether the durable checkout already holds this path. Content addressed,
   *  so if it does, it holds the same bytes and there is nothing to write. */
  held(path: string): Promise<boolean>;
  /** Put the bytes in the durable checkout. */
  write(path: string, bytes: Uint8Array): Promise<void>;
  /** Take a file out of the durable checkout, so the next publish deletes it
   *  from the durable tier. Safe to repeat, and for a path never committed. */
  remove(path: string): Promise<void>;
  /** Commit and push everything written or removed. Returning means it is on
   *  the default branch of the assets repo. */
  publish(paths: string[]): Promise<void>;
  /** Which of these the durable tier is actually serving, having waited a
   *  while for the ones it is not. The gate on every deletion, and the reason
   *  no deletion rests on a push having been followed by a deploy that worked. */
  serving(paths: string[]): Promise<string[]>;
  /** Remove staged objects. Safe to repeat. Only ever called on paths
   *  `reserve_staged_deletions` has reserved. */
  discardStaged(paths: string[]): Promise<void>;
  say(message: string): void;
}

/**
 * The store answered a read with a status rather than the bytes.
 *
 * Its own class so a caller can tell a 404, which the game picture pass reads
 * as "not on the staging tier", from everything else.
 */
export class StagingReadError extends Error {
  constructor(
    readonly status: number,
    url: string,
  ) {
    super(`${status} reading ${url}`);
    this.name = "StagingReadError";
  }
}

export interface PromotionResult {
  /** Staging objects a previous run left behind and this one deleted. */
  drained: number;
  /** Rows moved to the durable tier. */
  promoted: number;
  /** Rows the run read but did not move, each of which was said out loud. */
  skipped: number;
  /** Staging objects this run deleted for rows it promoted itself. */
  deleted: number;
  /** Of the skipped rows, the ones whose bytes the store would not return. A
   *  run that finishes with any of these finished, and still needs a person to
   *  look, so the job fails on it after everything else has run. */
  unreadable: number;
}

function message(error: unknown): string {
  return error instanceof Error ? error.message : String(error);
}

/**
 * Delete the staging objects for rows that have already moved, once the
 * durable tier is confirmed to be serving them.
 *
 * The confirmation is the point, and it is the only place in this file that
 * deletion happens. Deletion is the one irreversible step, so it asks the
 * durable tier itself rather than trusting that a push earlier in this run, or
 * in a run days ago, was followed by a deploy that worked.
 *
 * A row that is back on the staging tier is not gated on the durable tier,
 * because there is nothing to gate on: a newer archive has replaced the bytes
 * and `path` names the replacement.
 *
 * It is gated on the second question, and so is everything else here. Since
 * #132 an upload whose bytes are already in the staging store reuses the object
 * instead of writing it again, so the row that put an object there is not the
 * only row that can be serving it. `blob_path` says this row has finished with
 * the object and says nothing about anybody else, and deleting on that alone
 * would take the picture off a row that is still pointing at it. So every
 * pathname is checked against the table first, which is the same rule
 * `lib/assets/orphan.ts` sweeps by and the same function.
 *
 * Anything the durable tier is not serving yet is left alone and said out
 * loud. It stays in both tiers, which is the safe direction, and the next run
 * asks again.
 *
 * An upload can reuse a bucket object at any moment, so a path is reserved
 * under a lock the upload also takes, and deleted only if the reservation
 * holds (`deleteStagedObjects` in `./orphan`).
 */
async function deletePromoted(
  store: PromotionStore,
  ports: PromotionPorts,
  pending: PendingDeletion[],
): Promise<number> {
  if (pending.length === 0) return 0;

  const live = new Set(
    await ports.serving(pending.filter((row) => row.tier === "static").map((row) => row.path)),
  );

  const ready: PendingDeletion[] = [];
  for (const row of pending) {
    if (row.tier !== "static" || live.has(row.path)) {
      ready.push(row);
    } else {
      ports.say(`keep ${row.blob_path}: the durable tier is not serving ${row.path} yet.`);
    }
  }

  const keepShared = (row: PendingDeletion) =>
    ports.say(`keep ${row.blob_path}: another row is still serving that object.`);

  let deleted = 0;

  // A newer archive with the same encoded bytes put the row back on the bucket
  // at the very path it had queued. The row is serving that object again, so
  // the entry is settled without a delete. Left alone, the row's own claim
  // would keep the object and the entry would keep the row from promoting.
  const reclaimed = ready.filter((row) => row.tier === "bucket" && row.path === row.blob_path);
  if (reclaimed.length > 0) {
    for (const row of reclaimed) {
      ports.say(`keep ${row.blob_path}: its row was replaced with the same bytes and serves it again.`);
    }
    await clearPendingDeletions(
      store,
      reclaimed.map((row) => row.id),
    );
  }

  const toDelete = ready.filter((row) => !reclaimed.includes(row));
  if (toDelete.length > 0) {
    const gone = await deleteStagedObjects(
      store,
      (paths) => ports.discardStaged(paths),
      toDelete.map((row) => row.blob_path),
      false,
    );
    const going = toDelete.filter((row) => gone.has(row.blob_path));
    toDelete.filter((row) => !gone.has(row.blob_path)).forEach(keepShared);

    if (going.length > 0) {
      await clearPendingDeletions(
        store,
        going.map((row) => row.id),
      );
      deleted += going.length;
    }
  }

  return deleted;
}

/**
 * One run.
 *
 * Reads the numbered order at the top of this file. Nothing is reordered for
 * convenience, and every `await` between two steps is load bearing.
 */
export async function runPromotion(
  store: PromotionStore,
  ports: PromotionPorts,
  options: { limit?: number } = {},
): Promise<PromotionResult> {
  // 1. Whatever a previous run left in both tiers. A failure here is not a
  // reason to stop: every leftover is still named in `blob_path`, so the next
  // run drains it, and the rows due today have nothing to do with it.
  let drained = 0;
  try {
    drained = await deletePromoted(store, ports, await fetchPendingDeletions(store));
    if (drained > 0) ports.say(`Deleted ${drained} staging object(s) left by an earlier run.`);
  } catch (error) {
    ports.say(`Could not drain what an earlier run left, so it waits for the next: ${message(error)}`);
  }

  // 2. What is due.
  const rows = await fetchPromotable(store, options.limit ?? PROMOTION_BATCH);
  if (rows.length === 0) {
    ports.say("Nothing is due for promotion.");
    return { drained, promoted: 0, skipped: 0, deleted: 0, unreadable: 0 };
  }

  // 3. The bytes, into the checkout, at the path the identity and hash name.
  const batch: Promotable[] = [];
  let skipped = 0;
  let unreadable = 0;

  for (const row of rows) {
    const durable = durablePath(row);
    if (!durable) {
      ports.say(`skip ${row.id}: its identity and hash do not make a storable path.`);
      skipped++;
      continue;
    }

    if (await ports.held(durable)) {
      // Either an earlier run pushed it and died before moving the row, or
      // another row is the same picture. Content addressed, so the bytes there
      // are these bytes, and overwriting would be a change to a file that is
      // already published.
      batch.push({ row, durable });
      continue;
    }

    // One object the store will not return is that row's problem, not the
    // batch's. Skipping it leaves the row on the staging tier and the object
    // named, so nothing is lost and the next run tries again.
    let bytes: Uint8Array;
    try {
      bytes = await ports.readStaged(row.path);
    } catch (error) {
      ports.say(`skip ${row.id}: the store would not return its bytes: ${message(error)}`);
      skipped++;
      unreadable++;
      continue;
    }

    // The durable tier's history cannot be rewritten, so a short read or an
    // error page has to be caught before the commit rather than after it. The
    // upload route checks the body against this same number before it stores
    // anything, so a row that disagrees is a row about bytes that are not
    // there any more.
    if (bytes.byteLength !== row.bytes) {
      ports.say(
        `skip ${row.id}: the store returned ${bytes.byteLength} bytes and the row says ${row.bytes}.`,
      );
      skipped++;
      continue;
    }

    await ports.write(durable, bytes);
    batch.push({ row, durable });
  }

  if (batch.length === 0) {
    return { drained, promoted: 0, skipped, deleted: 0, unreadable };
  }

  // 4. Last look before the permanent bit, then one commit and one push.
  const surviving = await stillPromotable(
    store,
    batch.map((item) => item.row.id),
  );
  const pushing = batch.filter((item) => surviving.has(item.row.id));
  skipped += batch.length - pushing.length;

  if (pushing.length === 0) {
    ports.say("Every row in the batch changed state while its bytes were being read.");
    return { drained, promoted: 0, skipped, deleted: 0, unreadable };
  }

  await ports.publish(pushing.map((item) => item.durable));

  // 5. Not "we pushed", but "the durable tier is serving it". Fatal rather
  // than a skip: the rows must not say `static` while the tier 404s, and the
  // objects are all still in the bucket, so stopping here loses nothing.
  const live = new Set(await ports.serving(pushing.map((item) => item.durable)));
  const missing = pushing.filter((item) => !live.has(item.durable));
  if (missing.length > 0) {
    throw new Error(
      `Pushed ${pushing.length} object(s) and the durable tier is serving ${
        pushing.length - missing.length
      }. Nothing has been moved. First missing: ${missing[0].durable}`,
    );
  }

  // 6. All of them or none, and the staging paths come back out.
  const moved = await promoteRows(store, pushing);
  skipped += pushing.length - moved.length;

  // 7. The only irreversible step, and the last one. It asks the durable tier
  // a second time, which step 5 has already answered, and that repetition is
  // deliberate: every deletion in this file goes through one function that
  // checks for itself, rather than some of them inheriting a check made
  // earlier by a caller.
  const deleted = await deletePromoted(store, ports, moved);

  return { drained, promoted: moved.length, skipped, deleted, unreadable };
}

/**
 * Batches of {@link runPromotion}, one after another, until nothing more is
 * due or the time budget is spent.
 *
 * A bulk approval can make thousands of rows due on one day, far more than one
 * batch. Each batch is still one push and one wait for the durable tier, so a
 * failure loses at most the batch in flight, and the batches before it stay
 * moved.
 *
 * The budget is checked before a batch starts, not during one. The caller has
 * to leave room after it for one more batch at its slowest.
 *
 * Every row a batch reads is either promoted or skipped, so a batch that read
 * fewer rows than the limit has emptied the queue and is the last. So is a
 * batch that moved nothing. Skipped rows stay due and head every later batch,
 * which still moves the rest, so a run stops early only when nothing but
 * skipped rows is left.
 */
export async function runPromotionBatches(
  store: PromotionStore,
  ports: PromotionPorts,
  options: { limit?: number; budgetMs: number; now: () => number },
): Promise<PromotionResult & { batches: number }> {
  const limit = options.limit ?? PROMOTION_BATCH;
  const start = options.now();
  const total = { batches: 0, drained: 0, promoted: 0, skipped: 0, deleted: 0, unreadable: 0 };

  while (total.batches === 0 || options.now() - start < options.budgetMs) {
    let result: PromotionResult;
    try {
      result = await runPromotion(store, ports, { limit });
    } catch (error) {
      if (total.batches > 0) {
        ports.say(
          `Before the failure, ${total.batches} batch(es) moved ${total.promoted} row(s) and deleted ${total.deleted}.`,
        );
      }
      throw error;
    }

    total.batches++;
    total.drained += result.drained;
    total.promoted += result.promoted;
    total.skipped += result.skipped;
    total.deleted += result.deleted;
    total.unreadable += result.unreadable;

    if (result.promoted === 0 || result.promoted + result.skipped < limit) break;
  }

  return total;
}
