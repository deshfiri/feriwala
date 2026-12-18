<?php

use App\Domain\Kyc\Actions\PublishKycBatchVersion;
use App\Domain\Kyc\Enums\KycAudience;
use App\Domain\Kyc\Enums\KycCompletionRule;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycBatchGroup;
use App\Domain\Kyc\Models\KycDocumentType;

/*
 * Publishing a requirement set from the server (Project Owner, 2026-12-18:
 * "publish the vendor set too"): what is waiting, in words, and then the
 * version.
 */

/** A published Vendor set with one identity group, then edited. */
function publishSetBatch(): KycBatch
{
    $batch = KycBatch::create(['key' => 'vendor_set', 'name' => 'Identity Verification (Vendors)', 'audience' => KycAudience::Supplier, 'is_active' => true]);

    $type = KycDocumentType::factory()->key('vendor_set_passport')->create(['name' => 'Passport', 'audience' => KycAudience::Supplier]);
    $type->slots()->create([
        'key' => 'bio_page', 'label' => 'Bio page', 'is_required' => true, 'evidence_type' => 'image',
        'accepted_mime_types' => ['image/jpeg'], 'max_size_kb' => 2048, 'sort_order' => 0,
    ]);

    $group = KycBatchGroup::create([
        'kyc_batch_id' => $batch->id, 'key' => 'identity', 'name' => 'Identity Verification',
        'completion_rule' => KycCompletionRule::Any, 'sort_order' => 0,
    ]);
    $group->items()->create(['kyc_document_type_id' => $type->id, 'sort_order' => 0]);

    app(PublishKycBatchVersion::class)->handle($batch);

    // Staff edits not yet published.
    $group->forceFill(['description' => 'Choose one way to prove who you are.'])->save();
    $batch->forceFill(['selfie_mode' => 'optional'])->save();

    return $batch->refresh();
}

it('lists the sets with changes waiting', function () {
    publishSetBatch();

    $this->artisan('kyc:publish-set')
        ->expectsOutputToContain('Identity Verification (Vendors)')
        ->assertSuccessful();
});

it('says what is waiting, line by line, and changes nothing without --apply', function () {
    $batch = publishSetBatch();

    $this->artisan('kyc:publish-set', ['set' => 'Identity Verification (Vendors)'])
        ->expectsOutputToContain('groups › Identity Verification › description: (empty) → "Choose one way to prove who you are."')
        ->expectsOutputToContain('batch › selfie › mode: "disabled" → "optional"')
        ->expectsOutputToContain('Would be published as version 2')
        ->assertSuccessful();

    expect($batch->refresh()->published_version)->toBe(1);
});

it('publishes with --apply, and a repeat finds nothing to do', function () {
    $batch = publishSetBatch();

    $this->artisan('kyc:publish-set', ['set' => 'vendor_set', '--apply' => true])->assertSuccessful();

    $batch->refresh();
    expect($batch->published_version)->toBe(2)
        ->and($batch->latestVersion()->definition['groups'][0]['description'])->toBe('Choose one way to prove who you are.');

    $this->artisan('kyc:publish-set', ['set' => 'vendor_set', '--apply' => true])
        ->expectsOutputToContain('Nothing to do')
        ->assertSuccessful();
    expect($batch->refresh()->published_version)->toBe(2);
});

it('refuses a set nobody could complete', function () {
    $batch = publishSetBatch();
    $batch->groups()->sole()->items()->delete();
    $batch->forceFill(['selfie_mode' => 'disabled'])->save();

    $this->artisan('kyc:publish-set', ['set' => 'vendor_set', '--apply' => true])->assertFailed();

    expect($batch->refresh()->published_version)->toBe(1);
});
