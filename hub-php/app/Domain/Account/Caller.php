<?php

namespace App\Domain\Account;

/**
 * Who is asking (#1013): nobody, a signed in account with its authenticator
 * level, or the hub's own server code. Domain code reads it to decide what the
 * caller may do. {@see Capabilities} counts the second factor from it.
 *
 * - {@see nobody()}: nobody signed in. Use it for anything cached and shared.
 * - {@see account()}: a signed in account, built by `HubSession` and `Bearer`.
 * - {@see server()}: the hub's own code, for work no visitor may ask for, such
 *   as reading the staged pictures. It is nobody's account and holds no
 *   capability.
 */
final class Caller
{
    private function __construct(
        private readonly ?string $userId,
        private readonly ?string $sessionAal,
        private readonly bool $server,
    ) {}

    public static function nobody(): self
    {
        return new self(null, null, false);
    }

    /** A signed in account: its id and authenticator level, `aal1` or `aal2`. */
    public static function account(string $userId, string $aal): self
    {
        return new self($userId, $aal, false);
    }

    public static function server(): self
    {
        return new self(null, null, true);
    }

    /** The signed in account's id, or null for nobody and the server. */
    public function userId(): ?string
    {
        return $this->userId;
    }

    /** The account's authenticator level, `aal1` or `aal2`. */
    public function aal(): string
    {
        return $this->sessionAal ?? 'aal1';
    }

    public function isServer(): bool
    {
        return $this->server;
    }
}
