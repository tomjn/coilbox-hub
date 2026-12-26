<?php

return [

    'channels' => [

        // Where `php artisan jobs:test` reports, whatever LOG_LEVEL hides.
        'queue-test' => [
            'driver' => 'single',
            'path' => storage_path('logs/queue-test.log'),
            'level' => 'debug',
            'replace_placeholders' => true,
        ],

    ],

];
