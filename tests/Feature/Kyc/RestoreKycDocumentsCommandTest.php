<?php

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Kyc\Actions\BuildBatchDefinition;
use App\Domain\Kyc\Actions\PublishKycBatchVersion;
use App\Domain\Kyc\Enums\KycAudience;
use App\Domain\Kyc\Enums\KycCompletionRule;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycBatchGroup;
use App\Domain\Kyc\Models\KycDocumentType;

/*
 * Putting back the documents a requirement set's draft lost (Project Owner,
 * 2026-12-18: "add the three documents back and publish it").
 */

/** A published Vendor set whose identity group offers three documents. */
function restoreDocsBatch(): KycBatch
{
    $batch = KycBatch::create(['key' => 'vendors', 'name' => 'Identity Verification (Vendors)', 'audience' => KycAudience::Supplier, 'is_active' => true]);

    $group = KycBatchGroup::create([
        'kyc_batch_id' => $batch->id, 'key' => 'identity', 'name' => 'Personal Information Verification',
        'completion_rule' => KycCompletionRule::Any, 'sort_order' => 0,
    ]);

    foreach (['nid' => 'NID Verification', 'passport' => 'Passport Verification', 'licence' => 'Driving License Verification'] as $key => $name) {
        $type = KycDocumentType::factory()->key('vendors_'.$key)->create(['name' => $name, 'audience' => KycAudience::Supplier, 'kyc_batch_id' => $batch->id]);
        $type->slots()->create([
            'key' => 'front', 'label' => 'Front', 'is_required' => true, 'evidence_type' => 'image',
            'accepted_mime_types' => ['image/jpeg'], 'max_size_kb' => 2048, 'sort_order' => 0,
        ]);
        $group->items()->create(['kyc_document_type_id' => $type->id, 'is_required' => $key !== 'nid', 'sort_order' => count($group->items()->get())]);
    }

    app(PublishKycBatchVersion::class)->handle($batch);

    // What the builder does when the three are taken out: their places in the
    // group go, and the documents are archived. The step is renamed too.
    $group->items()->delete();
    KycDocumentType::query()->where('kyc_batch_id', $batch->id)->update(['archived_at' => now(), 'is_active' => false]);
    $group->forceFill(['name' => 'Identity Verification'])->save();

    return $batch->refresh();
}

it('says what it would restore and changes nothing without --apply', function () {
    $batch = restoreDocsBatch();

    $this->artisan('kyc:restore-documents', ['set' => 'Identity Verification (Vendors)'])
        ->expectsOutputToContain('Passport Verification')
        ->expectsOutputToContain('3 to restore from version 1')
        ->assertSuccessful();

    expect($batch->groups()->sole()->items()->count())->toBe(0);
});

it('puts the three back as the published version had them, then publishes with the rename', function () {
    $batch = restoreDocsBatch();

    $this->artisan('kyc:restore-documents', ['set' => 'vendors', '--apply' => true])->assertSuccessful();

    $requirements = app(BuildBatchDefinition::class)->handle($batch->refresh())['groups'][0]['requirements'];

    expect(array_column($requirements, 'key'))->toBe(['vendors_nid', 'vendors_passport', 'vendors_licence'])
        ->and(array_column($requirements, 'required'))->toBe([false, true, true])
        ->and(AuditLog::query()->where('action', 'kyc.batch_documents_restored')->count())->toBe(1);

    // A repeat finds nothing to restore.
    $this->artisan('kyc:restore-documents', ['set' => 'vendors', '--apply' => true])
        ->expectsOutputToContain('Nothing to restore')
        ->assertSuccessful();

    // Now the only change waiting is the rename, and it publishes.
    $this->artisan('kyc:publish-set', ['set' => 'vendors'])
        ->expectsOutputToContain('name: "Personal Information Verification" → "Identity Verification"')
        ->doesntExpectOutputToContain('requirements')
        ->assertSuccessful();

    $this->artisan('kyc:publish-set', ['set' => 'vendors', '--apply' => true])->assertSuccessful();

    $latest = $batch->refresh()->latestVersion()->definition['groups'][0];
    expect($batch->published_version)->toBe(2)
        ->and($latest['name'])->toBe('Identity Verification')
        ->and($latest['requirements'])->toHaveCount(3);
});
