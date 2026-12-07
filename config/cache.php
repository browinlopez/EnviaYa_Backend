<?php

use Illuminate\Support\Str;

return [

    /* Sin la base, dos entornos con un Redis se mienten: medido, 3 franjas y contestaba 5. */
    'prefix' => env('CACHE_PREFIX', Str::slug((string) env('APP_NAME', 'laravel'))
        .'-'.Str::slug((string) (env('DB_V3_DATABASE') ?: env('DB_DATABASE', 'base')))
        .'-cache-'),

];
