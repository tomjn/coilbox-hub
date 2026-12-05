<?php

namespace App\Data;

use App\Data\Client;

/**
 * Who is asking, as row level security would see them: the role, the user id
 * behind a token and whether they moderate. The last two are worked out only
 * when a rule needs them. The client's creator says who the user is: the hub
 * no longer asks Supabase Auth who a token belongs to (#636).
 */
final class Caller
{
    private ?string $userId;

    private ?bool $moderator = null;

    /** Inside a `security definer` function: past every privilege and policy, still knowing who called. */
    private bool $definer = false;

    public function __construct(public readonly Client $client)
    {
        $this->userId = $client->knownUserId();
    }

    public function role(): string
    {
        return $this->definer ? 'service_role' : $this->client->role();
    }

    /**
     * This caller as a `security definer` function sees them: the function's
     * writes pass every grant and policy, and `auth.uid()` is still theirs.
     */
    public function definer(): self
    {
        $this->userId();
        $definer = clone $this;
        $definer->definer = true;

        return $definer;
    }

    public function isService(): bool
    {
        return $this->role() === 'service_role';
    }

    /** `auth.uid()`: null for anon and the service role. */
    public function userId(): ?string
    {
        return $this->userId;
    }

    /** `public.is_moderator()` for this caller. */
    public function isModerator(): bool
    {
        if ($this->moderator === null) {
            $this->moderator = $this->role() === 'authenticated'
                && ItemFunctions::capabilityAccess($this, 'can_moderate') === 'granted';
        }

        return $this->moderator;
    }
}
