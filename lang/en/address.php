<?php

return [
    'nav' => [
        'title' => 'Addresses',
    ],

    'columns' => [
        'contact' => 'Contact',
        'type' => 'Type',
        'address' => 'Address',
    ],

    'client' => [
        'search' => 'Search by name, mobile or address',
        'all_types' => 'All types',
        'no_match' => 'No addresses match',
        'title' => 'Addresses',
        'description' => 'Your business and operational addresses.',
        'empty_title' => 'No addresses yet',
        'empty_description' => 'Add a business or operational address to get started.',
    ],

    'supplier' => [
        'title' => 'Addresses',
        'description' => 'Your registered, pickup and return addresses.',
        'empty_title' => 'No addresses yet',
        'empty_description' => 'Add a registered, pickup or return address to get started.',
    ],

    'types' => [
        'business' => 'Business address',
        'operational' => 'Operational address',
        'registered' => 'Registered address',
        'pickup' => 'Pickup address',
        'return' => 'Return address',
        'residential' => 'Residential address',
    ],

    'postcode' => [
        'line' => 'Postcode :postcode',
        'none' => 'not known',
        'change' => 'Change',
        'use_suggested' => 'Use :postcode',
    ],
    'banij' => [
        'current' => 'Address on record (typed before the Banij format)',
        'detailed_placeholder' => 'House, road, block or market',
    ],

    'fields' => [
        'type' => 'Address type',
        'contact_name' => 'Contact name',
        'contact_mobile' => 'Contact mobile',
        'division' => 'Division',
        'district' => 'District',
        'area' => 'Area',
        'upazila' => 'Thana / Upazila',
        'union' => 'Union',
        'detailed_address' => 'Detailed address',
        'landmark' => 'Landmark',
        'postcode' => 'Postcode',
    ],

    'errors' => [
        'area' => 'Choose an area from the list.',
    ],

    'select' => [
        'district' => 'Choose a district',
        'area' => 'Choose an area',
        'search' => 'Type to search…',
        'nothing' => 'Nothing found',
        'loading' => 'Loading…',
        'district_first' => 'Choose the district first',
        'placeholder' => 'Select…',
        'none' => 'None',
    ],

    'form_description' => 'Fill in the address details below.',

    'actions' => [
        'add' => 'Add address',
        'edit' => 'Edit',
        'archive' => 'Archive',
        'delete' => 'Delete',
        'set_default' => 'Set as default',
        'save' => 'Save',
        'cancel' => 'Cancel',
    ],

    'status' => [
        'default' => 'Default',
        'archived' => 'Archived',
    ],

    'archive_confirm' => 'Archive this address? It will no longer be usable or shown as default.',
    'delete_confirm' => 'Delete this address? It will be removed from your saved addresses.',

    'flash' => [
        'created' => 'Address added.',
        'updated' => 'Address updated.',
        'default_set' => 'Default address updated.',
        'archived' => 'Address archived.',
        'deleted' => 'Address deleted.',
    ],
];
