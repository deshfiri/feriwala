<?php

return [
    'title' => 'Account verification',
    'description' => 'Which identity checks a newly registering owner must complete before their business can be activated.',
    'nav' => 'Account verification',
    'saved' => 'Verification settings saved.',

    'mobile' => [
        'title' => 'Mobile number verification',
        'description' => 'Required by default. Switching this off removes the step entirely — nobody is left waiting on a code they cannot receive.',
        'enabled' => 'Require mobile number verification',
        'off_notice' => 'Mobile verification is switched off. New registrations skip this step and move straight to the next one.',
    ],

    'domains' => [
        'title' => 'Preferred domain extensions',
        'description' => 'The extensions a partner may choose their preferred domain from at business setup. There is no live availability check: staff check and buy the domain by hand during review.',
        'label' => 'Extensions offered',
        'help' => 'Separate with commas, e.g. .com, .shop, .store',
    ],
];
