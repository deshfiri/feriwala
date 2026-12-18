<?php

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Kyc\Actions\PublishKycBatchVersion;
use App\Domain\Kyc\Enums\KycAudience;
use App\Domain\Kyc\Enums\KycCompletionRule;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycBatchGroup;
use App\Domain\Kyc\Models\KycDocumentType;

/*
 * The identity step once called "Personal Information Verification" is renamed
 * "Identity Verification" (Project Owner, 2026-12-18), and published only where
 * that is the only change waiting.
 */

/** A published batch whose identity step carries the old name. */
function renameStepBatch(string $key, ?string $bangla = 'ব্যক্তিগত তথ্য যাচাই'): KycBatch
{
    $batch = KycBatch::create(['key' => $key, 'name' => 'Set '.$key, 'audience' => KycAudience::Account, 'is_active' => true]);

    $type = KycDocumentType::factory()->key($key.'_passport')->create(['name' => 'Passport', 'audience' => KycAudience::Account]);
    $type->slots()->create([
        'key' => 'bio_page', 'label' => 'Bio page', 'is_required' => true, 'evidence_type' => 'image',
        'accepted_mime_types' => ['image/jpeg'], 'max_size_kb' => 2048, 'sort_order' => 0,
    ]);

    $group = KycBatchGroup::create([
        'kyc_batch_id' => $batch->id, 'key' => 'personal_information_verification',
        'name' => 'Personal Information Verification', 'name_bn' => $bangla,
        'completion_rule' => KycCompletionRule::Any, 'sort_order' => 0,
    ]);
    $group->items()->create(['kyc_document_type_id' => $type->id, 'sort_order' => 0]);

    app(PublishKycBatchVersion::class)->handle($batch);

    return $batch->refresh();
}

it('only reports without --apply', function () {
    $batch = renameStepBatch('report');

    $this->artisan('kyc:rename-identity-step')->assertSuccessful();

    expect($batch->groups()->sole()->name)->toBe('Personal Information Verification')
        ->and($batch->refresh()->published_version)->toBe(1);
});

it('renames the step and publishes it where nothing else is waiting', function () {
    $batch = renameStepBatch('clean');

    $this->artisan('kyc:rename-identity-step', ['--apply' => true])->assertSuccessful();

    $group = $batch->groups()->sole();
    $batch->refresh();

    expect($group->name)->toBe('Identity Verification')
        ->and($group->name_bn)->toBe('পরিচয় যাচাই')
        // The key rounds already hold is untouched.
        ->and($group->key)->toBe('personal_information_verification')
        ->and($batch->published_version)->toBe(2)
        ->and($batch->latestVersion()->definition['groups'][0]['name'])->toBe('Identity Verification')
        ->and(AuditLog::query()->where('action', 'kyc.batch_group_renamed')->count())->toBe(1);

    // A repeat finds nothing to do.
    $this->artisan('kyc:rename-identity-step', ['--apply' => true])->assertSuccessful();
    expect($batch->refresh()->published_version)->toBe(2);
});

it('renames but does not publish a set with other edits waiting', function () {
    $batch = renameStepBatch('waiting', bangla: null);
    // An unpublished edit staff are still working on.
    $batch->groups()->sole()->forceFill(['description' => 'Still being written.'])->save();

    $this->artisan('kyc:rename-identity-step', ['--apply' => true])->assertSuccessful();

    $group = $batch->groups()->sole();

    expect($group->name)->toBe('Identity Verification')
        ->and($group->name_bn)->toBeNull()
        ->and($batch->refresh()->published_version)->toBe(1);
});
