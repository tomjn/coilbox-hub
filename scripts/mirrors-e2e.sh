#!/usr/bin/env bash
# Local end to end run of upload and sync across two mirrors.
#
# It starts two copies of the mirror from ~/dev/coilbox-mirror and the hub in hub-php/,
# registers the mirrors in the local database, uploads a test map as a signed-in user,
# syncs both mirrors and checks the file and the signed catalogue. Then it sends a
# mismatch report, withdraws the upload, and checks both mirrors delete the file.
#
# Usage: scripts/mirrors-e2e.sh [--keep]
#
# Needs the local MariaDB already running, started with scripts/local-services.sh up mariadb,
# and its tables made with php artisan migrate in hub-php/. It only touches that local
# database. With --keep the temp folder and its logs are left in place. The servers and
# database rows are always cleaned up.
# The last line printed is "e2e ok" and the exit status is 0 when every check passes.

set -euo pipefail

KEEP=0
case "${1:-}" in
  --keep) KEEP=1 ;;
  "") ;;
  *)
    echo "usage: scripts/mirrors-e2e.sh [--keep]" >&2
    exit 2
    ;;
esac

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
MIRROR_REPO="${COILBOX_MIRROR_REPO:-$HOME/dev/coilbox-mirror}"
HUB_PORT=8201
MIRROR_A_PORT=8202
MIRROR_B_PORT=8203
HUB_URL="http://127.0.0.1:$HUB_PORT"
PHP84_BIN="$(brew --prefix php@8.4)/bin"

TMP=""
DB_CONTAINER=""
USER_ID=""
OTHER_MIRRORS=""
MIRRORS_INSERTED=0
STARTED_PORTS=()
# The local MariaDB that scripts/local-services.sh up mariadb starts.
DB_CONTAINER_NAME="coilbox-hub-mariadb"
HUB_DB_ENV=(DB_CONNECTION=mariadb DB_HOST=127.0.0.1 DB_PORT=3307 DB_DATABASE=hub DB_USERNAME=hub DB_PASSWORD=hub)

die() {
  echo "e2e FAILED: $*" >&2
  exit 1
}

# Mirror code needs PHP 8.4. The hub and these scripts use the default php.
php84() {
  PATH="$PHP84_BIN:$PATH" php "$@"
}

# Runs SQL from stdin in the local database container. Output has no headers or
# column padding, and a failed statement stops the run.
sql() {
  docker exec -i "$DB_CONTAINER" mariadb -uhub -phub hub -N -B
}

# Runs PHP in the hub's artisan tinker against the local database. Prints what it echoes.
hub_tinker() {
  (cd "$REPO/hub-php" && env "${HUB_DB_ENV[@]}" php artisan tinker --execute="$1")
}

# Reads one key from a JSON object on stdin. Fails if the key is missing or not text.
json_get() {
  php -r '$j = json_decode(stream_get_contents(STDIN), true); $v = is_array($j) ? ($j[$argv[1]] ?? null) : null; if (!is_string($v)) { exit(1); } echo $v;' "$1"
}

cleanup() {
  local status=$?
  trap - EXIT ERR
  set +e
  if [[ $status -ne 0 && -n "$TMP" && -d "$TMP" ]]; then
    for log in "$TMP"/*.log; do
      [[ -f "$log" ]] || continue
      echo "--- $(basename "$log") (last lines) ---" >&2
      tail -n 20 "$log" >&2
    done
  fi

  # Stop what this run started. The ports were free at the start, so anything
  # listening on them now is ours. This includes the child that artisan serve spawns.
  for port in "${STARTED_PORTS[@]:-}"; do
    [[ -n "$port" ]] || continue
    pids="$(lsof -ti "tcp:$port" -sTCP:LISTEN 2>/dev/null)"
    [[ -z "$pids" ]] || kill $pids 2>/dev/null
  done

  if [[ -n "$DB_CONTAINER" ]]; then
    if [[ $MIRRORS_INSERTED -eq 1 ]]; then
      # Archives first, because archive.upload_mirror_id points at the mirrors.
      # archive_mirror rows go with them by cascade.
      printf "delete from archive where internal_name like 'E2E Map v1.0 %%' or upload_mirror_id in ('e2e-a', 'e2e-b');\ndelete from map where map_name like 'E2E Map v1.0 %%';\ndelete from mirror where id in ('e2e-a', 'e2e-b');\n" | sql >/dev/null
      # The stored catalogue lists the test mirrors and is signed with the test key.
      # Counting a change makes the hub build a new one when next asked.
      echo "update catalogue_state set changes = changes + 1;" | sql >/dev/null
    fi
    if [[ -n "$OTHER_MIRRORS" ]]; then
      echo "update mirror set enabled = true where id in ($OTHER_MIRRORS);" | sql >/dev/null
    fi
    if [[ -n "$USER_ID" ]]; then
      # Refresh tokens and linked providers go with the account by cascade. Access
      # tokens, the profile and points have no such link.
      printf "delete from personal_access_tokens where tokenable_id = '%s';\ndelete from community_point where user_id = '%s';\ndelete from profile where user_id = '%s';\ndelete from auth_user where id = '%s';\n" "$USER_ID" "$USER_ID" "$USER_ID" "$USER_ID" | sql >/dev/null
    fi
  fi

  if [[ -n "$TMP" && -d "$TMP" ]]; then
    if [[ $KEEP -eq 1 ]]; then
      echo "kept $TMP"
    else
      rm -rf "$TMP"
    fi
  fi
  exit $status
}
trap cleanup EXIT
trap 'echo "e2e FAILED: command failed at line $LINENO: $BASH_COMMAND" >&2' ERR

# --- Checks before anything starts ---

[[ -d "$MIRROR_REPO" ]] || die "mirror repository not found at $MIRROR_REPO"
for port in $HUB_PORT $MIRROR_A_PORT $MIRROR_B_PORT
do
  if lsof -ti "tcp:$port" -sTCP:LISTEN >/dev/null 2>&1
  then
    die "port $port is already in use"
  fi
done

DB_CONTAINER="$(docker ps --filter "name=^$DB_CONTAINER_NAME\$" --format '{{.Names}}' | head -n 1)"
[[ -n "$DB_CONTAINER" ]] || die "the local MariaDB container is not running, run scripts/local-services.sh up mariadb"

TMP="$(mktemp -d "${TMPDIR:-/tmp}/mirrors-e2e.XXXXXX")"
echo "temp folder $TMP"

# --- 1. Two mirrors, each with its own key pair ---

# The same exclude list as the mirror plan's deploy step, so each copy holds only
# what a real mirror gets.
RSYNC_EXCLUDES=(
  --exclude .git --exclude vendor --exclude tests --exclude fixtures
  --exclude composer.json --exclude composer.lock --exclude phpunit.xml.dist
  --exclude 'maps/*.sd*' --exclude 'games/*.sd*'
  --exclude private/config.php --exclude private/state
  --exclude '.partial/upload-*' --exclude '.partial/sync-*'
  --exclude /catalogue.json --exclude /catalogue.sig --exclude /listing.json
  --exclude .phpunit.cache --exclude README.md --exclude PROTOCOL.md
)

# Hub test key pair, as base64url with no padding.
read -r HUB_SECRET HUB_PUBLIC <<<"$(php -r '$kp = sodium_crypto_sign_keypair(); $v = SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING; echo sodium_bin2base64(sodium_crypto_sign_secretkey($kp), $v), " ", sodium_bin2base64(sodium_crypto_sign_publickey($kp), $v);')"

declare -A MIRROR_PUBLIC
for id in a b
do
  dir="$TMP/mirror-$id"
  mkdir -p "$dir"
  rsync -a "${RSYNC_EXCLUDES[@]}" "$MIRROR_REPO/" "$dir/"
  mkdir -p "$dir/maps" "$dir/games" "$dir/.partial" "$dir/private"

  # keygen.php prints the secret key on a line holding 'secret_key' and the public
  # key on a line of its own.
  keygen_out="$(cd "$MIRROR_REPO" && php84 bin/keygen.php)"
  secret="$(sed -n "s/.*'secret_key' => '\\([A-Za-z0-9_-]*\\)'.*/\\1/p" <<<"$keygen_out")"
  public="$(grep -E '^[A-Za-z0-9_-]{43}$' <<<"$keygen_out")"
  [[ -n "$secret" && -n "$public" ]] || die "could not read the key pair from bin/keygen.php"
  MIRROR_PUBLIC[$id]="$public"

  cat >"$dir/private/config.php" <<PHP
<?php
return [
    'mirror_id' => 'e2e-$id',
    'secret_key' => '$secret',
    'hub_url' => '$HUB_URL',
    'hub_keys' => ['$HUB_PUBLIC'],
    'partial_lifetime' => 86400,
    'sync_time_limit' => 0,
];
PHP
  chmod 600 "$dir/private/config.php"
  unset secret
done

# --- 2. Register the mirrors in the local database ---

echo "select 1;" | sql >/dev/null || die "cannot run SQL in $DB_CONTAINER"
# Random, so a rerun does not collide with rows a failed cleanup left behind.
MAP_SUFFIX="$(openssl rand -hex 4)"
MIRRORS_INSERTED=1
sql >/dev/null <<SQL
delete from archive where internal_name like 'E2E Map v1.0 %' or upload_mirror_id in ('e2e-a', 'e2e-b');
delete from map where map_name like 'E2E Map v1.0 %';
delete from mirror where id in ('e2e-a', 'e2e-b');
insert into mirror (id, name, base_url, public_key, enabled, healthy, created_at) values
  ('e2e-a', 'E2E mirror A', 'http://127.0.0.1:$MIRROR_A_PORT', '${MIRROR_PUBLIC[a]}', true, true, utc_timestamp(6)),
  ('e2e-b', 'E2E mirror B', 'http://127.0.0.1:$MIRROR_B_PORT', '${MIRROR_PUBLIC[b]}', true, true, utc_timestamp(6));
SQL
# The hub takes a map's archive only once it has the map's facts, which Coilbox sends first.
sql >/dev/null <<SQL
insert into map (id, map_name, slug, width_elmos, height_elmos, world_height_min, world_height_max, appearance, curated_tags,
  source_hash, source_archive, catalog_version, facts_digest, seen_at, created_at, updated_at) values
  (uuid(), 'E2E Map v1.0 $MAP_SUFFIX', 'e2e-map-$MAP_SUFFIX', 1024, 1024, 0, 100, '{}', '[]',
  'e2e', 'e2e', 1, 'e2e', utc_timestamp(6), utc_timestamp(6), utc_timestamp(6));
SQL
# The hub picks any healthy mirror for an upload, so every other mirror is switched
# off for the run. Cleanup turns the ones that were on back on.
OTHER_MIRRORS="$(echo "select coalesce(group_concat(quote(id)), '') from mirror where enabled and id not in ('e2e-a', 'e2e-b');" | sql)"
if [[ -n "$OTHER_MIRRORS" ]]
then
  echo "update mirror set enabled = false where id in ($OTHER_MIRRORS);" | sql >/dev/null
fi

# --- 3. Start the mirrors and the hub ---

start_mirror() {
  local id="$1" port="$2"
  STARTED_PORTS+=("$port")
  # Workers are required. The hub health-checks a mirror while that mirror is
  # still waiting on its own upload report to the hub.
  (cd "$TMP/mirror-$id" && PHP_CLI_SERVER_WORKERS=4 PATH="$PHP84_BIN:$PATH" \
    nohup php -S "127.0.0.1:$port" -t "$TMP/mirror-$id" "$MIRROR_REPO/tests/Support/mirror-router.php" \
    >"$TMP/mirror-$id-server.log" 2>&1 &)
}
start_mirror a $MIRROR_A_PORT
start_mirror b $MIRROR_B_PORT

STARTED_PORTS+=("$HUB_PORT")
(
  cd "$REPO/hub-php"
  export "${HUB_DB_ENV[@]}"
  export HUB_MIRROR_SECRET_KEY="$HUB_SECRET" HUB_MIRROR_NEXT_SECRET_KEY=""
  export CACHE_STORE=array SESSION_DRIVER=array PHP_CLI_SERVER_WORKERS=4
  nohup php artisan serve --host=127.0.0.1 --port=$HUB_PORT --no-reload >"$TMP/hub.log" 2>&1 &
)

# curl retries a refused connection, so this waits for each server without a sleep loop.
for url in "http://127.0.0.1:$MIRROR_A_PORT/limits.php" "http://127.0.0.1:$MIRROR_B_PORT/limits.php" "$HUB_URL/api/v1/catalogue"
do
  curl -s -o /dev/null --retry 20 --retry-connrefused --retry-delay 1 --max-time 30 "$url" || die "$url did not come up"
done
echo "mirrors and hub are up"

# --- 4. A local test user and its access token ---

EMAIL="e2e-$(openssl rand -hex 6)@example.test"
# The id is chosen here, so cleanup can remove the account even if a later step fails.
USER_ID="$(uuidgen | tr 'A-Z' 'a-z')"
# Makes the account the way the hub's tests do, then starts a session for it. The
# last line printed is the access token.
E2E_ACCESS_TOKEN="$(hub_tinker '
Illuminate\Support\Facades\DB::table("auth_user")->insert([
  "id" => "'"$USER_ID"'", "email" => "'"$EMAIL"'", "app_metadata" => "{}", "user_metadata" => "{}",
  "is_anonymous" => false, "created_at" => gmdate("Y-m-d H:i:s.u"), "copied_at" => gmdate("Y-m-d H:i:s.u"), "copy_hash" => "",
]);
echo "token:", App\Auth\HubTokens::start("'"$USER_ID"'")["access_token"], "\n";
' | sed -n 's/^token://p' | tail -n 1)"
[[ -n "$E2E_ACCESS_TOKEN" ]] || die "could not make the test user and its token"
export E2E_ACCESS_TOKEN
echo "test user signed in"

# --- 5. Upload as Coilbox ---

mkdir -p "$TMP/client"
upload_out="$(php "$REPO/scripts/mirrors-e2e-upload.php" "$HUB_URL" "$TMP/client" "E2E Map v1.0 $MAP_SUFFIX")" || die "the upload client failed"
unset E2E_ACCESS_TOKEN
upload_json="$(tail -n 1 <<<"$upload_out")"
FILENAME="$(json_get filename <<<"$upload_json")"
SHA256="$(json_get sha256 <<<"$upload_json")"
ARCHIVE_ID="$(json_get id <<<"$upload_json")"
INTERNAL_NAME="$(json_get internal_name <<<"$upload_json")"
echo "hub lists archive $ARCHIVE_ID ($FILENAME)"

# --- 6. Sync both mirrors, then check the files and the catalogue ---

# The mirror the hub picked holds the file from the upload. The other has to fetch it.
for id in a b
do
  echo "sync mirror $id"
  (cd "$TMP/mirror-$id" && php84 sync.php --verbose) || die "sync.php failed on mirror $id"
done

for id in a b
do
  file="$TMP/mirror-$id/maps/$FILENAME"
  [[ -f "$file" ]] || die "mirror $id has no maps/$FILENAME"
  actual="$(shasum -a 256 "$file" | cut -d' ' -f1)"
  [[ "$actual" == "$SHA256" ]] || die "mirror $id holds the file with sha256 $actual, expected $SHA256"
  echo "mirror $id holds the file with the right sha256"
done

for name in catalogue catalogue.sig
do
  code="$(curl -sS --max-time 30 -o "$TMP/$name" -w '%{http_code}' "$HUB_URL/api/v1/$name")"
  [[ "$code" == "200" ]] || die "GET /api/v1/$name answered $code"
done

# Verify the signature over the exact catalogue bytes, then look for the archive and
# both mirrors in it.
php -- "$TMP/catalogue" "$TMP/catalogue.sig" "$HUB_PUBLIC" "$SHA256" "$FILENAME" "$INTERNAL_NAME" <<'PHP' || die "catalogue check failed"
<?php
[, $bodyFile, $sigFile, $publicKey, $sha256, $filename, $internalName] = $argv;
$v = SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING;
$body = file_get_contents($bodyFile);
$sig = sodium_base642bin(file_get_contents($sigFile), $v);
$public = sodium_base642bin($publicKey, $v);
if (!sodium_crypto_sign_verify_detached($sig, "coilbox-mirror/catalogue/v1\n".$body, $public)) {
    fwrite(STDERR, "catalogue.sig does not verify against the hub public key\n");
    exit(1);
}
$catalogue = json_decode($body, true);
$found = null;
foreach ($catalogue['archives'] ?? [] as $archive) {
    if (($archive['sha256'] ?? null) === $sha256) {
        $found = $archive;
    }
}
if ($found === null) {
    fwrite(STDERR, "the catalogue does not list the test archive\n");
    exit(1);
}
if ($found['filename'] !== $filename || $found['internal_name'] !== $internalName || $found['size'] !== 2048) {
    fwrite(STDERR, "the catalogue entry differs from what was uploaded: ".json_encode($found, JSON_UNESCAPED_UNICODE)."\n");
    exit(1);
}
$ids = array_column($catalogue['mirrors'] ?? [], 'id');
foreach (['e2e-a', 'e2e-b'] as $id) {
    if (!in_array($id, $ids, true)) {
        fwrite(STDERR, "the catalogue does not list mirror $id\n");
        exit(1);
    }
}
echo "catalogue seq {$catalogue['seq']} verifies and lists the archive\n";
PHP

# The hub should also know that both mirrors hold the file, from their reports.
holders="$(echo "select count(*) from archive_mirror where archive_id = '$ARCHIVE_ID' and mirror_id in ('e2e-a', 'e2e-b');" | sql)"
[[ "$holders" == "2" ]] || die "the hub records $holders mirrors holding the archive, expected 2"
echo "hub records both mirrors as holding the archive"

# --- 7. A player reports that the archive is not what the hub says ---

mismatch_code="$(curl -sS --max-time 30 -o "$TMP/mismatch.json" -w '%{http_code}' -X POST \
  -H 'Content-Type: application/json' \
  -d "{\"sha256\":\"$SHA256\",\"found\":{\"internal_name\":\"Something Else\"}}" \
  "$HUB_URL/api/v1/archives/mismatch")"
[[ "$mismatch_code" == "202" ]] || die "POST /api/v1/archives/mismatch answered $mismatch_code: $(<"$TMP/mismatch.json")"
echo "hub took a mismatch report"

# --- 8. The uploader withdraws it, and both mirrors delete it ---

# As the test user, with the same call the uploads page makes.
removed="$(hub_tinker '
echo "removed:", App\Domain\Mirrors\Removal::removeArchive(App\Domain\Account\Caller::account("'"$USER_ID"'", "aal1"), "'"$ARCHIVE_ID"'", "withdrawn", null), "\n";
' | sed -n 's/^removed://p' | tail -n 1)"
[[ "$removed" == "removed" ]] || die "withdrawing the archive answered $removed"
echo "uploader withdrew the archive"

open_reports="$(echo "select count(*) from archive_mismatch where archive_id = '$ARCHIVE_ID' and (not (handled_how <=> 'removed') or ip is not null);" | sql)"
[[ "$open_reports" == "0" ]] || die "$open_reports mismatch reports are still open or keep an address after removal"

for id in a b
do
  echo "sync mirror $id"
  (cd "$TMP/mirror-$id" && php84 sync.php --verbose) || die "sync.php failed on mirror $id"
  [[ ! -e "$TMP/mirror-$id/maps/$FILENAME" ]] || die "mirror $id still holds maps/$FILENAME after removal"
  echo "mirror $id deleted the file"
done

curl -sS --max-time 30 -o "$TMP/catalogue" "$HUB_URL/api/v1/catalogue" || die "GET /api/v1/catalogue failed"
php -- "$TMP/catalogue" "$SHA256" <<'PHP' || die "the catalogue does not list the archive as removed"
<?php
[, $bodyFile, $sha256] = $argv;
$catalogue = json_decode(file_get_contents($bodyFile), true);
foreach ($catalogue['archives'] ?? [] as $archive) {
    if (($archive['sha256'] ?? null) === $sha256) {
        fwrite(STDERR, "the catalogue still lists the archive\n");
        exit(1);
    }
}
foreach ($catalogue['removed'] ?? [] as $removed) {
    if (($removed['sha256'] ?? null) === $sha256 && ($removed['reason'] ?? null) === 'withdrawn') {
        echo "catalogue seq {$catalogue['seq']} lists the archive as removed\n";
        exit(0);
    }
}
fwrite(STDERR, "the removed list does not hold the archive\n");
exit(1);
PHP

echo "e2e ok"
