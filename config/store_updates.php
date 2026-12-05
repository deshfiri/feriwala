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

    /*
    | Stores updated at the same time by staff and by a release (D51): one by one
    | unless told otherwise. A partner's own update never waits behind them.
    */
    'at_once' => (int) env('STORE_UPDATE_AT_ONCE', 1),

    // A sending stops by itself when this many stores in a row have trouble.
    'stop_in_a_row' => (int) env('STORE_UPDATE_STOP_IN_A_ROW', 3),

    // Times a partner may start an update of their own store in an hour.
    'partner_per_hour' => 6,

    // Minutes without a scheduler run, or a queued ask nobody picked up, before
    // the page says the background work is not running.
    'quiet_minutes' => 3,

    // Minutes a store may be silent in the middle before it counts as failed.
    'silence' => 45,

    // Times a store that never answers is asked, one minute apart.
    'asks' => 10,

    // Times a store that turns the ask away (an HTTP error, or no connection at
    // all) is asked before it counts as unreachable: the next store need not wait.
    'refused_asks' => 3,

    // Seconds Banij waits on the line while a store (1.4.2 and later) works,
    // so nothing is left for the store to run after its answer: shared hosting
    // may stop that. Keep it under the queue worker's own timeout.
    'ask_wait' => (int) env('STORE_UPDATE_ASK_WAIT', 40),

    // The queue stores are asked from. "default" unless every worker is known to
    // listen to another one.
    'queue' => env('STORE_UPDATE_QUEUE', 'default'),

    // Times a store is asked in one try, however busy it says it is.
    'most_asks' => 60,

];
