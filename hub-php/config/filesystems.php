<?php

return [

    'disks' => [

        // Keep this entry. Laravel's own local disk adds the storage/{path} routes.
        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'throw' => false,
            'report' => false,
        ],

        // Staged pictures (#598).
        // Under `storage/`, which each release links to `shared/storage`.
        'staged' => [
            'driver' => 'local',
            'root' => storage_path('app/staged-pictures'),
            // Laravel makes a new root 0700 by default. PHP-FPM runs as
            // www-data, so the root must be group readable and writable.
            'directory_visibility' => 'public',
            'permissions' => ['dir' => ['public' => 0775]],
            'throw' => true,
            'report' => false,
        ],

    ],

];
