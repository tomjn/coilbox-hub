<?php

return [
    // Where promoted pictures are published (the coilbox-assets repository on
    // GitHub Pages). Always ends in exactly one slash.
    'asset_cdn_base' => rtrim((string) env('ASSET_CDN_BASE', 'https://tomjn.github.io/coilbox-assets/'), '/').'/',

    // Hub mirrors. The secret key signs upload tokens and the catalogue. It
    // comes from bin/keygen.php in the mirror repository and is never committed.
    // The next key is set only while rotating keys. The window is the spec's
    // 5 minute start-by time and the reservation is its 24 hour upload limit,
    // both in seconds, from the time limits table.
    'mirrors' => [
        'secret_key' => (string) env('HUB_MIRROR_SECRET_KEY', ''),
        'next_secret_key' => (string) env('HUB_MIRROR_NEXT_SECRET_KEY', ''),
        'token_window' => (int) env('HUB_MIRROR_TOKEN_WINDOW', 300),
        'reservation' => (int) env('HUB_MIRROR_RESERVATION', 86400),
    ],

    // The daily promotion job in tomjn/coilbox-assets calls /api/v1/promotion
    // with a bearer token (#616). Only the token's SHA-256 hash is kept here.
    // `php artisan promotion:token` makes a token and its hash. The next hash
    // is set only while rotating, so the old and new tokens both work.
    'promotion' => [
        'token_hash' => strtolower(trim((string) env('PROMOTION_TOKEN_HASH', ''))),
        'next_token_hash' => strtolower(trim((string) env('PROMOTION_NEXT_TOKEN_HASH', ''))),
    ],

    // The hub's own tokens for Coilbox, matching what Supabase Auth gave it:
    // `jwt_expiry` for access tokens, and `refresh_token_reuse_interval` for
    // how long a spent refresh token still works. Refresh tokens do not expire, but change on every use. A sign in
    // has as long as Supabase's PKCE flow state had, 300 seconds in GoTrue's
    // `defaultFlowStateExpiryDuration`, to come back and swap its code.
    'tokens' => [
        'access_seconds' => (int) env('HUB_ACCESS_TOKEN_SECONDS', 3600),
        'refresh_reuse_seconds' => (int) env('HUB_REFRESH_REUSE_SECONDS', 10),
        'sign_in_seconds' => (int) env('HUB_SIGN_IN_SECONDS', 300),
    ],

    'runners' => [
        // The versions the hub wants every analysis and track to be from: Coilbox's LOGGER_VERSION and RECORDER_VERSION
        // on its main. Raise them by pull request when Coilbox's main raises its own.
        'logger_version' => 10,
        'recorder_version' => 10,
        // The oldest versions the hub still takes work from. A runner below either is answered `outdated`.
        // These are the released runner-v0.1.0's. Raise them by pull request only after a newer runner is released.
        'min_logger_version' => 9,
        'min_recorder_version' => 5,
        // Coilbox's STATS_VERSION, raised when Coilbox's main raises it. A runner more than one behind it is `outdated`.
        'stats_version' => 8,
        // The lowest recorder version whose track carries the unit type facts a runner needs to make a stats file without the engine.
        // Recorder 6 adds them (tomjn/coilbox#5634). Older tracks are replaced as newer_track first.
        'stats_recorder_version' => 6,
        // Choices about how the queue behaves, not measurements.
        'lease_seconds' => (int) env('HUB_RUNNER_LEASE_SECONDS', 900),
        'open_claims' => (int) env('HUB_RUNNER_OPEN_CLAIMS', 4),
        'idle_seconds' => (int) env('HUB_RUNNER_IDLE_SECONDS', 300),
        // Choices about how a runner signs in from its terminal (#892), not measurements.
        // How long the device code and user code last.
        'login_seconds' => (int) env('HUB_RUNNER_LOGIN_SECONDS', 900),
        // How long a runner waits between asking for the answer.
        'login_interval' => (int) env('HUB_RUNNER_LOGIN_INTERVAL', 5),
        // Logins one address may start in five minutes. The auth-authorize limit.
        'login_starts' => (int) env('HUB_RUNNER_LOGIN_STARTS', 30),
        // Codes one account may type on /add-runner in five minutes. The auth-code limit.
        'login_codes' => (int) env('HUB_RUNNER_LOGIN_CODES', 30),
    ],

    // The Coilbox desktop app's website.
    'coilbox_url' => 'https://coilbox.org/',
];
