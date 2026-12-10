<?php

namespace App\Data;

/**
 * One caller's way into the hub's data in MariaDB. The hub's code was ported
 * from supabase-js, so it still asks in that shape: {@see from()} for tables.
 * {@see Rest} answers, applying the row level security the caller would have
 * met in Postgres.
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
     * Download one object from a storage bucket. Returns null when the object
     * does not exist.
     */
    public function downloadObject(string $bucket, string $path): ?string
    {
        $this->checkBucket($bucket);

        return StagedObjects::download($path);
    }

    /**
     * Upload one object. Throws a {@see DataException} with status 409
     * when it exists and `$upsert` is false.
     */
    public function uploadObject(string $bucket, string $path, string $bytes, string $contentType, bool $upsert = false): void
    {
        $this->checkBucket($bucket);
        StagedObjects::upload($path, $bytes, $contentType, $upsert);
    }

    /** @param list<string> $paths */
    public function removeObjects(string $bucket, array $paths): void
    {
        if ($paths === []) {
            return;
        }
        $this->checkBucket($bucket);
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

    /** The staged picture bucket is the only one the hub has, and it is private. */
    private function checkBucket(string $bucket): void
    {
        if (! $this->admin) {
            throw new LocalException('new row violates row-level security policy', 403, 'Unauthorized');
        }
        if ($bucket !== StagedObjects::BUCKET) {
            throw new LocalException('Bucket not found', 404, 'NoSuchBucket');
        }
    }
}
