<?php

return [
    'title' => 'Delivery settings',

    'tabs' => [
        'charges' => 'Charges',
        'areas' => 'Areas',
        'districts' => 'Districts',
        'shipments' => 'Shipping rules',
    ],

    'zone' => 'Delivery zone',
    'all_zones' => 'All zones',
    'all_districts' => 'All districts',
    'any_status' => 'On or off',
    'chosen' => ':count chosen',
    'choose_all' => 'Choose all on this page',
    'choose_found' => 'Choose all :count found',
    'move_to' => 'Move to zone…',
    'move' => 'Move',
    'same_as_district' => 'Same as its district',

    'charges' => [
        'since' => 'Since',
        'example' => 'Example: an order of :subtotal',
    ],

    'weight' => [
        'title' => 'Extra charge per kg',
        'description' => 'Added to the zone\'s charge when the products in an order are heavy. Every kilogram started past the free weight counts as a whole one.',
        'included' => 'Weight already covered',
        'included_help' => 'In kg. The zone\'s charge covers this much.',
        'default_item' => 'Weight of a product with no weight',
        'default_item_help' => 'In kg, for one piece. Enter 0 to count nothing for it.',
        'per_kg' => ':zone, per extra kg',
        'per_kg_help' => 'In Taka. Enter 0 for no extra charge.',
        'kg' => ':kg kg',
        'none' => 'No extra charge',
    ],

    'districts' => [
        'title' => 'Districts',
        'description' => 'The areas of a district follow its zone, unless you put them in another.',
        'search' => 'Search districts',
        'apart' => ':count in another zone',
    ],

    'areas' => [
        'title' => 'Areas',
        'description' => 'Every area customers can choose, and the zone that decides its delivery charge.',
        'search' => 'Search areas or districts',
        'add' => 'Add area',
        'edit' => 'Edit area',
        'form_help' => 'Orders already placed keep the area, zone and charge they were placed with.',
        'name_en' => 'Name in English',
        'name_bn' => 'Name in Bangla',
        'status' => 'Status',
        'status_help' => 'An area that is off cannot be chosen for a new order.',
        'failed' => 'The areas could not be loaded. Please try again.',
        'page' => 'Page :page of :pages (:total areas)',
        'previous' => 'Previous',
        'next' => 'Next',
    ],

    'checks' => [
        'all' => 'Anything to check',
        'accept' => 'These are right',
        'duplicate' => 'May be listed twice',
        'district' => 'May be in the wrong district',
        'spelling' => 'Similar spelling',
        'zone' => 'Zone to confirm',
        'ambiguous' => 'Same name in another district',
        'why' => [
            'duplicate' => 'This name is in the district twice.',
            'district' => 'This place may belong to :district.',
            'spelling' => 'Spelled much like: :names.',
            'zone' => 'Far from the city. Confirm its zone.',
            'ambiguous' => 'Another district has an area with this name.',
        ],
    ],

    'flash' => [
        'weight_saved' => 'Extra charge per kg saved. It applies to new orders.',
        'districts_moved' => 'Districts moved: :count',
        'areas_moved' => 'Areas moved: :count',
        'area_added' => 'Area added.',
        'area_saved' => 'Area saved.',
        'accepted' => 'Marked as right.',
    ],

    'errors' => [
        'district' => 'Choose a district from the list.',
        'name_taken' => 'This district already has an area with that name.',
    ],
];
