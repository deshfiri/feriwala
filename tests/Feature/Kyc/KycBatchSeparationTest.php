<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Kyc\Actions\PublishKycBatchVersion;
use App\Domain\Kyc\Actions\SplitSharedKycBatches;
use App\Domain\Kyc\Batch\AssignKycBatch;
use App\Domain\Kyc\Enums\KycAudience;
use App\Domain\Kyc\Enums\KycCompletionRule;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycBatchGroup;
use App\Domain\Kyc\Models\KycDocumentType;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;

/*
 * Partner KYC and vendor KYC are separate batches: a batch is for one side or
 * the other, each side has its own default, and a batch made earlier for both
 * is split into a partners' batch and a vendors' copy without changing what
 * anybody is asked for.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
});

function separationBatch(string $key, KycAudience $audience, array $attributes = []): KycBatch
{
    $type = KycDocumentType::factory()->key($key.'_nid')->create(['audience' => $audience]);
    $type->slots()->create([
        'key' => 'front', 'label' => 'Front', 'is_required' => true, 'evidence_type' => 'image',
        'accepted_mime_types' => ['image/jpeg'], 'max_size_kb' => 2048, 'sort_order' => 0,
    ]);
    $type->forceFill(['kyc_batch_id' => null])->save();

    $batch = KycBatch::create(['key' => $key, 'name' => ucfirst($key), 'audience' => $audience]);
    $type->forceFill(['kyc_batch_id' => $batch->id])->save();

    $group = KycBatchGroup::create([
        'kyc_batch_id' => $batch->id, 'key' => 'identity', 'name' => 'Identity',
        'completion_rule' => KycCompletionRule::All, 'is_required' => true, 'sort_order' => 0,
    ]);
    $group->items()->create(['kyc_document_type_id' => $type->id, 'sort_order' => 0]);

    app(PublishKycBatchVersion::class)->handle($batch);
    $batch->refresh()->forceFill(['is_active' => true, ...$attributes])->save();

    return $batch->refresh();
}

it('builds a batch for partners or for vendors, never for both', function () {
    $this->actingAs($this->admin)
        ->post(route('admin.kyc.batch-builder.store'), ['name' => 'Everyone', 'audience' => 'both', 'selfie_mode' => 'disabled', 'selfie_allows_upload' => 0])
        ->assertSessionHasErrors('audience');

    $this->actingAs($this->admin)
        ->post(route('admin.kyc.batch-builder.store'), ['name' => 'Partners', 'audience' => 'account', 'selfie_mode' => 'disabled', 'selfie_allows_upload' => 0])
        ->assertSessionHasNoErrors();

    $this->actingAs($this->admin)
        ->get(route('admin.kyc.batch-builder.index'))
        ->assertInertia(fn ($page) => $page->where('audiences', fn ($audiences) => collect($audiences)->pluck('value')->all() === ['account', 'supplier']));
});

it('gives each side only its own default', function () {
    $partners = separationBatch('partners', KycAudience::Account, ['is_default' => true]);

    $assign = app(AssignKycBatch::class);

    expect($assign->defaultFor(KycAudience::Account)?->id)->toBe($partners->id)
        ->and($assign->defaultFor(KycAudience::Supplier))->toBeNull();

    $vendors = separationBatch('vendors', KycAudience::Supplier, ['is_default' => true]);

    expect($assign->defaultFor(KycAudience::Supplier)?->id)->toBe($vendors->id)
        ->and($assign->defaultFor(KycAudience::Account)?->id)->toBe($partners->id);
});

it('splits a shared batch into a partners\' batch and a vendors\' copy, keeping it on and the default', function () {
    $shared = separationBatch('standard', KycAudience::Both, ['is_default' => true]);

    expect(app(SplitSharedKycBatches::class)->handle())->toBe(1);

    $partners = $shared->refresh();
    $vendors = KycBatch::query()->where('audience', KycAudience::Supplier->value)->sole();

    expect($partners->audience)->toBe(KycAudience::Account)
        ->and($partners->is_default)->toBeTrue()
        ->and($partners->types()->pluck('audience')->unique()->map(fn ($a) => $a->value)->all())->toBe(['account'])
        ->and($vendors->name)->toBe('Standard (Vendors)')
        ->and($vendors->is_active)->toBeTrue()
        ->and($vendors->is_default)->toBeTrue()
        ->and($vendors->published_version)->toBe(1)
        ->and($vendors->groups()->count())->toBe($partners->groups()->count())
        ->and($vendors->types()->pluck('audience')->unique()->map(fn ($a) => $a->value)->all())->toBe(['supplier'])
        ->and(KycBatch::query()->where('audience', KycAudience::Both->value)->exists())->toBeFalse()
        ->and(DB::table('audit_logs')->where('action', 'kyc.batch_split')->exists())->toBeTrue();

    $assign = app(AssignKycBatch::class);
    expect($assign->defaultFor(KycAudience::Account)?->id)->toBe($partners->id)
        ->and($assign->defaultFor(KycAudience::Supplier)?->id)->toBe($vendors->id);
});

it('leaves a side\'s own default in place when splitting, and keeps a switched-off batch off', function () {
    $vendorDefault = separationBatch('vendor_own', KycAudience::Supplier, ['is_default' => true]);
    $shared = separationBatch('shared', KycAudience::Both, ['is_default' => true]);
    $off = separationBatch('draft', KycAudience::Both, ['is_active' => false]);

    app(SplitSharedKycBatches::class)->handle();

    $sharedCopy = KycBatch::query()->where('name', 'Shared (Vendors)')->sole();
    $offCopy = KycBatch::query()->where('name', 'Draft (Vendors)')->sole();

    expect($vendorDefault->refresh()->is_default)->toBeTrue()
        ->and($shared->refresh()->is_default)->toBeTrue()
        ->and($sharedCopy->is_default)->toBeFalse()
        ->and($sharedCopy->is_active)->toBeTrue()
        ->and($off->refresh()->audience)->toBe(KycAudience::Account)
        ->and($offCopy->is_active)->toBeFalse()
        ->and($offCopy->published_version)->toBe(0);
});
