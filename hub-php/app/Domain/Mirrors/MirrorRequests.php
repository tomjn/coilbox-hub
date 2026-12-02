<?php

namespace App\Domain\Mirrors;

use App\Supabase\Client;
use App\Supabase\Supabase;
use App\Supabase\SupabaseException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Requests to add a mirror. A signed in user asks from the link the mirror's
 * setup page gives them, and a moderator approves or rejects the request on
 * `/moderation/mirrors`. The hub stores a request only once the mirror has
 * proved it holds its key, and checks again on approval.
 *
 * A decided request stays, marked approved or rejected, so the person who
 * asked can see the outcome. Only waiting requests are the moderators' queue.
 *
 * Callers check who may approve and reject. Approval adds the mirror through
 * `Registry::add`, which checks the moderator again.
 */
final class MirrorRequests
{
    public const WAITING = 'waiting';

    public const REASON_MAX = 1000;

    private const MESSAGES = [
        'requested' => 'Your request was sent. A hub moderator will review it, and the mirror starts syncing once they approve it.',
        'approved' => 'Approved. It gets no downloads until its first report passes the hub\'s check.',
        'rejected' => 'Request rejected.',
        'checked' => 'The mirror proved it holds the key the hub has for it.',
        'bad_reason' => 'Give the person who asked a reason, up to 1000 characters.',
        'not_found' => 'That request no longer exists.',
        'bad_id' => 'The ID can only use lowercase letters, digits and hyphens, and must start with a letter or digit. At most 64 characters.',
        'bad_name' => 'The name must be between 1 and 128 characters, with no control characters.',
        'bad_key' => 'The public key must be the 43 character key the mirror\'s setup page shows.',
        'id_taken' => 'Another mirror already has that ID.',
        'key_taken' => 'A mirror with that public key is already on the hub.',
        'unavailable' => 'The hub could not check its mirrors just now. Try again.',
    ];

    /** The form field each refusal is about, so the form can mark it. */
    private const FIELDS = [
        'bad_id' => 'id', 'id_taken' => 'id', 'wrong_id' => 'id',
        'bad_name' => 'name',
        'bad_url' => 'url', 'private_address' => 'url', 'unreachable' => 'url', 'bad_answer' => 'url', 'wrong_url' => 'url',
        'bad_key' => 'key', 'key_taken' => 'key', 'wrong_key' => 'key', 'bad_signature' => 'key',
    ];

    /**
     * A refusal names the field it is about in `field`, when there is one.
     *
     * @return array{ok: bool, message: string, field?: string}
     */
    public static function submit(string $userId, string $id, string $name, string $url, string $key, Identity $identity): array
    {
        $invalid = self::invalid($id, $name, $url, $key);
        if ($invalid !== null) {
            return self::refuse($invalid);
        }

        $taken = self::taken($id, $key);
        if ($taken !== null) {
            return $taken;
        }

        $failed = $identity->check($url, $id, $key);
        if ($failed !== null) {
            return self::refuse($failed);
        }

        // Approval holds this row's lock while it adds the mirror. Waiting for the lock and
        // then looking again means a request approved in the meantime is never put back to waiting.
        return DB::transaction(function () use ($userId, $id, $name, $url, $key) {
            $existing = DB::table('mirror_request')->where('public_key', $key)->lockForUpdate()->first();
            $taken = self::taken($id, $key);
            if ($taken !== null) {
                return $taken;
            }
            if ($existing !== null && $existing->state === 'approved') {
                return self::refuse('key_taken');
            }

            $now = self::now();
            DB::table('mirror_request')->upsert(
                [
                    'public_key' => $key, 'mirror_id' => $id, 'name' => $name, 'base_url' => $url, 'requested_by' => $userId, 'requested_at' => $now, 'checked_at' => $now,
                    'state' => self::WAITING, 'decided_at' => null, 'decided_by' => null, 'rejection_reason' => null,
                ],
                ['public_key'],
            );

            return self::answer(true, 'requested');
        });
    }

    /**
     * The refusal for an ID or key a mirror on the hub already has, or null when neither is taken.
     *
     * @return array{ok: bool, message: string, field?: string}|null
     */
    private static function taken(string $id, string $key): ?array
    {
        try {
            $mirrors = Supabase::admin()->from('mirror')->select('id,public_key')->get();
        } catch (SupabaseException) {
            return self::answer(false, 'unavailable');
        }
        foreach (is_array($mirrors) ? $mirrors : [] as $mirror) {
            if (($mirror['id'] ?? null) === $id) {
                return self::refuse('id_taken');
            }
            if (($mirror['public_key'] ?? null) === $key) {
                return self::refuse('key_taken');
            }
        }

        return null;
    }

    /**
     * Waiting requests, newest first, with the requester's display name when they have one.
     *
     * @return list<array{public_key: string, mirror_id: string, name: string, base_url: string, requested_by: string, requester: ?string, requested_at: string, checked_at: string}>
     */
    public static function pending(): array
    {
        return DB::table('mirror_request')
            ->leftJoin('profile', 'profile.user_id', '=', 'mirror_request.requested_by')
            ->where('mirror_request.state', self::WAITING)
            ->orderByDesc('mirror_request.requested_at')
            ->get(['mirror_request.*', 'profile.display_name as requester'])
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    /**
     * A person's own requests, newest first, whatever their state.
     *
     * @return list<array{public_key: string, mirror_id: string, name: string, base_url: string, requested_at: string, state: string, decided_at: ?string, rejection_reason: ?string}>
     */
    public static function mine(string $userId): array
    {
        return DB::table('mirror_request')
            ->where('requested_by', $userId)
            ->orderByDesc('requested_at')
            ->get(['public_key', 'mirror_id', 'name', 'base_url', 'requested_at', 'state', 'decided_at', 'rejection_reason'])
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    /** @return array{ok: bool, message: string} */
    public static function approve(Client $moderator, string $moderatorId, string $key, Identity $identity): array
    {
        $request = self::waiting($key)->first();
        if ($request === null) {
            return self::answer(false, 'not_found');
        }

        $failed = $identity->check($request->base_url, $request->mirror_id, $request->public_key);
        if ($failed !== null) {
            return self::answer(false, $failed);
        }

        // The row stays locked until the mirror is added and the request marked, so a
        // rejection or a new request for the same key waits and then finds it decided.
        return DB::transaction(function () use ($moderator, $moderatorId, $key, $request) {
            $locked = self::waiting($key)->lockForUpdate()->first();
            if ($locked === null || $locked->requested_at !== $request->requested_at) {
                return self::answer(false, 'not_found');
            }

            $added = Registry::add($moderator, $locked->mirror_id, $locked->name, $locked->base_url, $locked->public_key);
            if (! $added['ok']) {
                self::waiting($key)->update(['checked_at' => self::now()]);

                return $added;
            }
            self::waiting($key)->update(['checked_at' => self::now(), 'state' => 'approved', 'decided_at' => self::now(), 'decided_by' => $moderatorId]);

            return self::answer(true, 'approved');
        });
    }

    /**
     * The reason is what the person who asked reads, so it cannot be empty.
     *
     * @return array{ok: bool, message: string}
     */
    public static function reject(string $moderatorId, string $key, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > self::REASON_MAX || ! mb_check_encoding($reason, 'UTF-8')) {
            return self::answer(false, 'bad_reason');
        }

        return self::waiting($key)->update(['state' => 'rejected', 'decided_at' => self::now(), 'decided_by' => $moderatorId, 'rejection_reason' => $reason]) > 0
            ? self::answer(true, 'rejected')
            : self::answer(false, 'not_found');
    }

    private static function waiting(string $key): Builder
    {
        return DB::table('mirror_request')->where('public_key', $key)->where('state', self::WAITING);
    }

    /**
     * Asks a mirror already on the hub to prove it holds the key on record.
     *
     * @param  array{id: string, base_url: string, public_key: string}  $mirror
     * @return array{ok: bool, message: string}
     */
    public static function checkMirror(array $mirror, Identity $identity): array
    {
        $failed = $identity->check($mirror['base_url'], $mirror['id'], $mirror['public_key']);

        return $failed === null ? self::answer(true, 'checked') : self::answer(false, $failed);
    }

    /** The reason the fields cannot make a mirror, or null when they can. */
    private static function invalid(string $id, string $name, string $url, string $key): ?string
    {
        if (preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/', $id) !== 1) {
            return 'bad_id';
        }
        $length = mb_strlen($name);
        if (! mb_check_encoding($name, 'UTF-8') || $length < 1 || $length > 128 || preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $name) === 1) {
            return 'bad_name';
        }
        if (Identity::parse($url) === null) {
            return 'bad_url';
        }
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/', $key) !== 1 || strlen((string) B64::decode($key)) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return 'bad_key';
        }

        return null;
    }

    private static function now(): string
    {
        return now()->format('Y-m-d H:i:s.u');
    }

    /** @return array{ok: bool, message: string, field?: string} */
    private static function refuse(string $code): array
    {
        $answer = self::answer(false, $code);

        return isset(self::FIELDS[$code]) ? $answer + ['field' => self::FIELDS[$code]] : $answer;
    }

    /** @return array{ok: bool, message: string} */
    private static function answer(bool $ok, string $code): array
    {
        return ['ok' => $ok, 'message' => self::MESSAGES[$code] ?? Identity::MESSAGES[$code]];
    }
}
