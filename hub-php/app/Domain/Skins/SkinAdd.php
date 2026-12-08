<?php

namespace App\Domain\Skins;

use App\Domain\Games\Download;
use App\Domain\Widgets\WidgetAdd;
use App\Support\HubCache;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Adding a skin listing from its GitHub repo (#974). A refusal carries the HTTP
 * status the API answers with and, when another listing has the repo, that
 * listing.
 */
final class SkinAdd
{
    public function __construct(private readonly SkinSource $source) {}

    /**
     * The `owner/name` in what a person typed into the web form, which is that
     * or the address of the repo or of a page in it. Null when it is neither.
     */
    public static function repoOf(mixed $input): ?string
    {
        $input = is_string($input) ? trim($input) : '';
        if (preg_match('~^(?:https?://)?(?:www\.)?github\.com/([^/?#]+/[^/?#]+)(?:[/?#].*)?$~i', $input, $match) === 1) {
            $input = preg_replace('/\.git$/i', '', $match[1]);
        }

        return preg_match(Download::REPO, $input) === 1 ? $input : null;
    }

    /**
     * Checks the repo's name and whether it is taken, then fetches its
     * `skin.json` once.
     *
     * @return array{ok: true, repo: string, fetch: array<string, mixed>}|array<string, mixed>
     */
    public function check(mixed $repo): array
    {
        $repo = is_string($repo) ? trim($repo) : '';
        // A "." or ".." part would change the address the hub fetches.
        if (strlen($repo) > WidgetAdd::MAX_URL || preg_match(Download::REPO, $repo) !== 1
            || array_intersect(explode('/', $repo), ['.', '..']) !== []) {
            return self::refuse('invalid', 'Give the skin\'s GitHub repo as "owner/name", not a full address.', 400);
        }
        $taken = self::taken($repo);
        if ($taken !== null) {
            return $taken;
        }
        $fetch = $this->source->check($repo);
        if (! $fetch['ok']) {
            return $fetch + ['status' => $fetch['reason'] === 'invalid' ? 400 : 422];
        }

        return ['ok' => true, 'repo' => $repo, 'fetch' => $fetch];
    }

    /**
     * Writes the listing from a {@see check()} that passed.
     *
     * @param  array<string, mixed>  $checked
     * @return array{ok: true, id: string}|array<string, mixed>
     */
    public static function save(array $checked): array
    {
        $id = (string) Str::uuid();
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        $fetch = $checked['fetch'];
        try {
            DB::table('skin')->insert($fetch['details'] + [
                'id' => $id,
                'source_repo' => $checked['repo'],
                'source_key' => self::key($checked['repo']),
                // Adding a listing gives no ownership.
                'owner_user_id' => null,
                'state' => 'listed',
                'sha256' => $fetch['sha256'],
                'size' => $fetch['size'],
                'etag' => $fetch['etag'],
                'fetched_at' => $fetch['fetched_at'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Somebody added the same repo since the check.
            return self::taken($checked['repo']) ?? self::refuse('duplicate', 'Another listing already has that repo.', 409);
        }
        HubCache::invalidate([HubCache::skin($id)]);

        return ['ok' => true, 'id' => $id];
    }

    private static function key(string $repo): string
    {
        return hash('sha256', strtolower($repo));
    }

    /** The refusal when a listing, listed or removed, already has the repo. */
    private static function taken(string $repo): ?array
    {
        $row = DB::table('skin')->where('source_key', self::key($repo))->first(['id', 'state']);
        if ($row === null) {
            return null;
        }
        if ($row->state !== 'listed') {
            return self::refuse('taken_down', 'A listing with that repo was taken down, so it cannot be added again.', 409);
        }

        return self::refuse('duplicate', 'Another listing already has that repo.', 409) + ['skin' => Skins::find((string) $row->id)];
    }

    /** @return array{ok: false, reason: string, message: string, status: int} */
    private static function refuse(string $reason, string $message, int $status): array
    {
        return ['ok' => false, 'reason' => $reason, 'message' => $message, 'status' => $status];
    }
}
