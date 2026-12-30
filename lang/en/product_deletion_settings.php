<?php

return [
    'title' => 'Product deletion',
    'description' => 'Deleted products go to Trash and can be restored.',
    'saved' => 'Product deletion setting saved.',

    'scope' => [
        'title' => 'Statuses that can be deleted',
        'description' => 'For everyone who can delete products. The rest can still be archived.',
        'any_status' => 'All statuses',
        'any_status_help' => 'Whatever the product’s status',
        'drafts_only' => 'Draft only',
        'drafts_only_help' => 'No other status can be deleted.',
    ],

    'drafts_only_notice' => 'Only draft products can be deleted right now.',
    'read_only' => 'You can view this setting but not change it.',
];
