<?php

/*
|--------------------------------------------------------------------------
| Supported countries
|--------------------------------------------------------------------------
|
| ISO 3166-1 alpha-2 code => English name.
|
| Every country, from the one list in `config/dialling_codes.php`: a partner may
| live anywhere, and what a person can choose at registration a KYC rule (§7.2)
| or an address (§5.2) must be able to name. Pickers are searchable and put
| Bangladesh, the home market and the default, first.
|
|--------------------------------------------------------------------------
| Codes are permanent
|--------------------------------------------------------------------------
|
| A code that has ever been stored must stay resolvable. Addresses, KYC scope
| rules, courier zones and historical records all persist the code, so deleting
| one does not remove a market — it turns every row that names it into
| data nothing can read, silently and without an error anywhere.
|
| To stop selling into a market, take it out of `supported` and name it in
| `retired` below. It then:
|
|   - disappears from every picker, so nothing new can be scoped to it;
|   - stays resolvable, so an existing address still renders its name and an
|     existing KYC rule still matches the accounts it was written for.
|
| Renaming is likewise not a deletion: change the label freely, never the code.
|
*/

return [

    'default' => 'BD',

    /*
     * Selectable now.
     */
    'supported' => array_map(
        fn (array $country): string => $country[1],
        require __DIR__.'/dialling_codes.php',
    ),

    /*
     * No longer offered, still readable.
     *
     * Markets Banij has stopped serving. Nothing new may be scoped to one,
     * and everything already scoped to one keeps working — which is the whole
     * point of retiring a code rather than deleting it.
     */
    'retired' => [
        // 'XX' => 'Former market',
    ],

];
