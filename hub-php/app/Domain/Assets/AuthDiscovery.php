<?php

namespace App\Domain\Assets;

use App\Auth\HubSignIn;

/**
 * The body of `GET /api/v1/auth`, `lib/api/auth.ts` with
 * `lib/assets/vocabularyDigest.ts` and `lib/maps/catalogDigest.ts` in the Next
 * app.
 *
 * Tells the desktop app where the hub's sign in endpoints are, and carries
 * digests of the two vendored files so a shipped build can tell it is behind.
 * Advisory only: the upload route still checks the bytes.
 *
 * The Supabase project's address and key went in #594. Copies of Coilbox
 * from before the hub's endpoints fail their discovery check and say to
 * update. `version` stays 1, because released copies refuse anything higher.
 */
final class AuthDiscovery
{
    public const FORMAT = 'coilbox-hub-auth';

    public const VERSION = 1;

    /** The hub has no email and password sign in, as Supabase did not here. */
    public const EMAIL_PASSWORD_ENABLED = false;

    /**
     * The sha256 of the vendored file's bytes, the definition both sides agree
     * on with no canonical form needed. The Next app stored it in `source.json`.
     * The file here is a byte copy, so it is computed.
     */
    public static function digest(string $vendorFile): string
    {
        return 'sha256:'.hash_file('sha256', resource_path('vendor/'.$vendorFile));
    }

    /** @return array<string, mixed> */
    public static function body(): array
    {
        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'asset_vocabulary' => self::digest('asset-vocabulary.json'),
            'map_catalog' => self::digest('map-catalog.json'),
            'providers' => array_keys(HubSignIn::offered()),
            'email_password' => self::EMAIL_PASSWORD_ENABLED,
            'endpoints' => self::ENDPOINTS,
        ];
    }

    /**
     * The hub's own sign in endpoints, as paths on the hub. A new field rather
     * than a version bump, because released copies of Coilbox refuse a version
     * above 1 and ignore fields they do not know.
     */
    public const ENDPOINTS = [
        'authorize' => '/api/v1/auth/authorize',
        'token' => '/api/v1/auth/token',
        'logout' => '/api/v1/auth/logout',
    ];
}
