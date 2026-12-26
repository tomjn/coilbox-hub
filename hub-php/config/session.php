<?php

use Illuminate\Support\Str;

return [

    // Laravel's own fallback name has an underscore. Changing the name signs everyone out.
    'cookie' => env(
        'SESSION_COOKIE',
        Str::slug((string) env('APP_NAME', 'laravel')).'-session'
    ),

    // Laravel uses "php" when this is missing, which lets the session hold PHP objects.
    'serialization' => 'json',

];
