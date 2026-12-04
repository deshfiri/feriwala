<?php

/*
 * Banij's own details, printed on everything Banij sends under its own name:
 * wholesale invoices and shipping labels, and the "Powered by" line on a
 * Partner's store paperwork. The name and logo come from the app name and
 * Admin → Branding; these are the contact lines beneath them.
 */
return [
    'address' => env('COMPANY_ADDRESS'),
    'phone' => env('COMPANY_PHONE'),
    'email' => env('COMPANY_EMAIL'),
    'website' => env('COMPANY_WEBSITE'),
];
