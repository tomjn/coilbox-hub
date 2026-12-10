<?php

namespace App\Domain\Mirrors;

use App\Domain\Replays\ReplayListing;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Builds, signs, stores and reads the catalogue. Only the hub's own code
 * calls this. No visitor reaches it except through the catalogue endpoints,
 * which serve what is stored.
 */
final class CatalogueStore
{
    public function __construct(
        private readonly ?HubKeys $keys,
    ) {}

    /**
     * The stored body and signature, read from one row so they always belong together.
     *
     * @return array{body: string, sig: string}|null
     */
    public function current(): ?array
    {
        $row = DB::table('catalogue_state')->where('id', true)->first(['body', 'sig']);
        if ($row === null || ! is_string($row->body) || ! is_string($row->sig)) {
            return null;
        }

        return ['body' => $row->body, 'sig' => $row->sig];
    }

    /** True when nothing is stored, a change has landed since the build, or the next key changed. */
    public function isStale(): bool
    {
        $row = DB::table('catalogue_state')->where('id', true)->first(['body', 'changes', 'built_changes', 'next_key_public']);
        if ($row === null || ! is_string($row->body)) {
            return true;
        }
        if ((int) $row->changes > (int) $row->built_changes) {
            return true;
        }

        return $row->next_key_public !== ($this->keys?->nextKey()['public_key'] ?? null);
    }

    /** Builds and stores a new catalogue. Returns false without a key or when the database fails. */
    public function rebuild(): bool
    {
        if ($this->keys === null) {
            return false;
        }

        try {
            $source = self::source();
            $generatedAt = time();
            $nextKey = $this->keys->nextKey();
            $body = Catalogue::encode($source, $generatedAt, $nextKey);
            $sig = B64::encode(Signing::sign(Signing::CTX_CATALOGUE, $body, $this->keys->secretKey()));

            self::store((int) $source['seq'], (int) $source['changes'], $generatedAt, $body, $sig, $nextKey['public_key'] ?? null);
        } catch (QueryException|CatalogueMissing $e) {
            Log::warning('Catalogue rebuild failed: '.$e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Rebuilds when stale, then returns what is stored.
     *
     * @return array{body: string, sig: string}|null
     */
    public function refresh(): ?array
    {
        try {
            if ($this->isStale()) {
                $this->rebuild();
            }

            return $this->current();
        } catch (QueryException $e) {
            Log::warning('Catalogue read failed: '.$e->getMessage());

            return null;
        }
    }

    /**
     * What the next catalogue lists, with the next sequence number. Taken
     * under the state row's lock, so the stored change count never runs
     * ahead of the data it was built from. Was `catalogue_source`.
     *
     * @return array<string, mixed>
     *
     * @throws CatalogueMissing when the state row is missing
     */
    public static function source(): array
    {
        return DB::transaction(function () {
            $state = DB::table('catalogue_state')->where('id', true)->lockForUpdate()->first();
            if ($state === null) {
                throw new CatalogueMissing('The catalogue state row is missing');
            }
            DB::table('catalogue_state')->where('id', true)->update(['next_seq' => (int) $state->next_seq + 1]);

            $mirrors = DB::table('mirror')->where('enabled', true)->orderBy('id')->get(['id', 'base_url', 'public_key'])
                ->map(fn ($m) => ['id' => $m->id, 'base_url' => $m->base_url, 'public_key' => $m->public_key])->all();
            $archives = DB::table('archive')->where('state', 'listed')->where('kind', '!=', 'engine')->orderBy('listed_at')->orderBy('id')->get()
                ->map(fn ($a) => [
                    'kind' => $a->kind, 'size' => (int) $a->size, 'author' => $a->author, 'sha256' => $a->sha256,
                    'version' => $a->version, 'filename' => $a->filename, 'shortname' => $a->shortname,
                    'description' => $a->description, 'internal_name' => $a->internal_name,
                ])->all();
            $engines = DB::table('archive')->where('state', 'listed')->where('kind', 'engine')->orderBy('listed_at')->orderBy('id')->get()
                ->map(fn ($a) => [
                    'filename' => $a->filename, 'sha256' => $a->sha256, 'size' => (int) $a->size,
                    'version' => $a->version, 'platform' => $a->platform, 'note' => $a->description,
                ])->all();
            $removed = DB::table('archive')->where('state', 'removed')->orderBy('removed_at')->orderBy('id')->get()
                ->map(fn ($a) => [
                    'reason' => $a->removal_reason ?? 'removed', 'sha256' => $a->sha256, 'filename' => $a->filename,
                    'removed_at' => $a->removed_at === null ? null : (int) floor((float) CatalogueChanges::epoch($a->removed_at)),
                ])->all();

            return [
                'seq' => (int) $state->next_seq, 'changes' => (int) $state->changes,
                'mirrors' => $mirrors, 'removed' => [...$removed, ...ReplayListing::removals()],
                'archives' => $archives, 'engines' => $engines, 'replays' => ReplayListing::listed(),
                'tracks' => ReplayListing::listedTracks(),
            ];
        });
    }

    /**
     * Stores a signed catalogue. A lower sequence never replaces a higher
     * one. Answers whether this one is now served. Was `store_catalogue`.
     */
    public static function store(int $seq, int $changes, int $generatedAt, string $body, string $sig, ?string $nextKey): bool
    {
        return DB::transaction(function () use ($seq, $changes, $generatedAt, $body, $sig, $nextKey) {
            $state = DB::table('catalogue_state')->where('id', true)->lockForUpdate()->first();
            if ($state === null) {
                return false;
            }
            $written = $state->seq === null || $seq > (int) $state->seq;
            $set = ['built_changes' => max((int) $state->built_changes, $changes)];
            if ($written) {
                $set += ['seq' => $seq, 'generated_at' => $generatedAt, 'body' => $body, 'sig' => $sig];
                // Only a catalogue that is now served may say which next key mirrors have seen.
                if ($nextKey !== $state->next_key_public) {
                    $set += ['next_key_public' => $nextKey, 'next_key_since_seq' => $nextKey === null ? null : $seq];
                }
            }
            DB::table('catalogue_state')->where('id', true)->update($set);

            return $written;
        });
    }
}
