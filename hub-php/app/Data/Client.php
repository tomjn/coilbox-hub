<?php

namespace App\Data;

use App\Data\GameFunctions;
use App\Data\ItemFunctions;
use App\Data\LocalException;
use App\Data\MapFunctions;
use App\Data\MirrorFunctions;
use App\Data\PictureFunctions;
use App\Data\Rest;
use App\Data\StagedObjects;
use App\Data\Tables;

/**
 * One caller's way into the hub's data in MariaDB. The hub's code was ported
 * from supabase-js, so it still asks in that shape: {@see from()} for tables
 * and {@see rpc()} for functions. {@see Rest} and the function classes answer
 * them, applying the row level security the caller would have met in Postgres.
 *
 * - {@see Data::anon()}: nobody signed in. Use it for anything cached and shared.
 * - {@see Data::forUser()}: a signed in account.
 * - {@see Data::admin()}: past every grant and policy. Server only.
 */
class Client
{
    public function __construct(
        private readonly ?string $userId = null,
        private readonly ?string $sessionAal = null,
        private readonly bool $admin = false,
    ) {}

    /** `service_role`, `authenticated` or `anon`, as row level security sees the caller. */
    public function role(): string
    {
        if ($this->admin) {
            return 'service_role';
        }

        return $this->sessionAal !== null ? 'authenticated' : 'anon';
    }

    /** The caller's authenticator level, `aal1` or `aal2`. */
    public function aal(): string
    {
        return $this->sessionAal ?? 'aal1';
    }

    /** The signed in user's id, or null for nobody and the admin client. */
    public function knownUserId(): ?string
    {
        return $this->userId;
    }

    public function from(string $table): Query
    {
        return new Query($this, $table);
    }

    /**
     * Call one of the hub's functions, as supabase-js's `.rpc()`. Returns
     * whatever the function returns: a list of rows, one row, a scalar or null.
     *
     * @param  array<string, mixed>  $args
     */
    public function rpc(string $function, array $args = []): mixed
    {
        foreach ([GameFunctions::class, PictureFunctions::class, MapFunctions::class, MirrorFunctions::class, ItemFunctions::class] as $functions) {
            if ($functions::handles($function)) {
                return $functions::call($this, $function, $args);
            }
        }

        throw new LocalException('Could not find the function public.'.$function, 404, 'PGRST202');
    }

    /**
     * Download one object from a storage bucket. Returns null when the object
     * does not exist.
     */
    public function downloadObject(string $bucket, string $path): ?string
    {
        self::checkBucket($bucket);

        return StagedObjects::download($path);
    }

    /**
     * Upload one object. Throws a {@see DataException} with status 409
     * when it exists and `$upsert` is false.
     */
    public function uploadObject(string $bucket, string $path, string $bytes, string $contentType, bool $upsert = false): void
    {
        self::checkBucket($bucket);
        StagedObjects::upload($path, $bytes, $contentType, $upsert);
    }

    /** @param list<string> $paths */
    public function removeObjects(string $bucket, array $paths): void
    {
        if ($paths === []) {
            return;
        }
        self::checkBucket($bucket);
        StagedObjects::remove($paths);
    }

    /**
     * @internal Used by {@see Query}.
     *
     * @param  array<string, string>  $headers
     * @return array{rows: list<array<string, mixed>>, count: int|null}
     */
    public function rest(string $method, string $table, string $query, mixed $body, array $headers): array
    {
        if (! Tables::handles($table)) {
            throw new LocalException('Could not find the table public.'.$table, 404, 'PGRST205');
        }

        return Rest::handle($this, $method, $table, $query, $body, $headers);
    }

    /** The staged picture bucket is the only one the hub has. */
    private static function checkBucket(string $bucket): void
    {
        if ($bucket !== StagedObjects::BUCKET) {
            throw new LocalException('Bucket not found', 404, 'NoSuchBucket');
        }
    }
}
