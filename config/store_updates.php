<?php

/*
| Updates of the partner storefronts (D49).
*/

return [

    /*
    | The public halves of the keys that sign a storefront version: the same ones
    | the storefronts carry in their config/updates.php. The private half is kept
    | outside Banij. With none, Banij takes no version.
    */
    'public_keys' => array_values(array_filter(array_map('trim', explode(',', (string) env('STORE_UPDATE_PUBLIC_KEYS', ''))))),

    // Where the packages are kept.
    'disk' => env('STORE_UPDATE_DISK', 'local'),
    'folder' => 'store-releases',

    // Stores in the first group and the second; the third is all the rest.
    'groups' => [10, 100],

    // Minutes without trouble before the next group begins.
    'waits' => [60, 180],

    // Stores working at the same time.
    'at_once' => 20,

    // The update stops by itself at this many troubled stores, or this share of
    // those that tried, whichever is more.
    'stop_at' => 2,
    'stop_at_percent' => 10,

    // Minutes a store may be silent in the middle before it counts as failed.
    'silence' => 45,

    // Times a store that never answers is asked, one minute apart.
    'asks' => 30,

    // Times a store is asked in one try, however busy it says it is.
    'most_asks' => 60,

];
