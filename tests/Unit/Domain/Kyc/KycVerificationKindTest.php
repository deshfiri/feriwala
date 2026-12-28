<?php

use App\Domain\Kyc\Batch\KycRoundDefinition;

/*
 * What each group of a round verifies, for the icon beside it. A group keeps
 * the key of the name it was first given, so the key alone cannot say.
 */

/** @param  array<string, mixed>  $group */
function kindOfGroup(array $group): string
{
    $group += ['name' => 'Documents', 'name_bn' => null, 'rule' => 'all', 'requirements' => []];

    return (new KycRoundDefinition(['groups' => [$group]], 1, 1))->kindOf($group);
}

it('knows identity by the choice of one document, whatever the group was first named', function () {
    expect(kindOfGroup(['key' => 'personal_information', 'name' => 'Personal information', 'rule' => 'any']))->toBe('identity')
        ->and(kindOfGroup(['key' => 'documents', 'name' => 'Documents', 'rule' => 'any']))->toBe('identity');
});

it('knows business by its key or its name', function () {
    expect(kindOfGroup(['key' => 'business_verification', 'name' => 'Company papers']))->toBe('business')
        ->and(kindOfGroup(['key' => 'group_2', 'name' => 'Business Verification']))->toBe('business')
        ->and(kindOfGroup(['key' => 'group_2', 'name' => 'Trade licence']))->toBe('business');
});

it('leaves any other group as other, not by letters inside a word', function () {
    expect(kindOfGroup(['key' => 'bank_details', 'name' => 'Bank details']))->toBe('other')
        ->and(kindOfGroup(['key' => 'meeting_notes', 'name' => 'Combined meeting notes']))->toBe('other');
});
