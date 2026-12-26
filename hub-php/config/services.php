<?php

return [

    // The hub's own sign in with each provider (#602). Each app has
    // https://hub.coilbox.org/auth/<provider>/callback registered.
    'discord' => [
        'client_id' => env('DISCORD_CLIENT_ID'),
        'client_secret' => env('DISCORD_CLIENT_SECRET'),
        // A channel webhook that gets a post for each new map, game facts and replay. Unset sends nothing.
        'firehose_webhook' => env('DISCORD_FIREHOSE_WEBHOOK_URL'),
    ],

    'github' => [
        'client_id' => env('GITHUB_CLIENT_ID'),
        'client_secret' => env('GITHUB_CLIENT_SECRET'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
    ],

    'twitch' => [
        'client_id' => env('TWITCH_CLIENT_ID'),
        'client_secret' => env('TWITCH_CLIENT_SECRET'),
    ],

];
