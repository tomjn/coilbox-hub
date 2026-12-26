<?php

return [

    'stores' => [

        // The whole store, for its lock_path. Laravel does not merge inside a store.
        'file' => [
            'driver' => 'file',
            'path' => storage_path('framework/cache/data'),
            'lock_path' => storage_path('framework/cache/locks'),
        ],

    ],

    // Without this Laravel rebuilds any PHP class it finds in the cache.
    'serializable_classes' => false,

];
