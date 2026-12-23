<?php

return [

    /*
     * Whether the wholesale minimum order rules (D116) are on before anybody
     * has saved Admin → Settings → Wholesale order settings. Once saved, the
     * saved settings decide. On in production; the test suite turns it off,
     * so tests that are not about minimums are not held to them.
     */
    'minimum_order_enabled_by_default' => (bool) env('WHOLESALE_MINIMUM_ORDER_DEFAULT', true),

];
