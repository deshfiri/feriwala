<?php

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Kyc\Actions\ManageKycDocumentTypes;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\Models\KycDocumentType;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Kyc\Models\KycSubmissionRequirement;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;

/*
 * The KYC requirement catalogue (P1-20, §7.2).
 *
 * The rule that shapes everything: a type a submission has referenced is never
 * deleted. Removing it would leave a reviewed round describing a requirement
 * nobody can name, and a decision that cannot be read cannot be defended.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
});

/**
 * Somebody who configures the catalogue but is not Super Admin.
 *
 * Super Admin passes every policy through `Gate::before`, so a policy guard
 * cannot be observed through one — see the action test below.
 */
function typeTestConfigurer(): User
{
    $user = User::factory()->staff()->create();
    $user->givePermissionTo(PermissionCatalogue::name(
        PermissionModule::Kyc,
        PermissionAction::ManageSettings,
    ));

    return $user;
}

/** A type that a round has actually been opened against. */
function typeTestReferencedType(): KycDocumentType
{
    $type = KycDocumentType::factory()->create();
    $account = testBusinessAccount();

    $submission = KycSubmission::create([
        'business_account_id' => $account->id,
        'status' => KycStatus::Approved,
        'round' => 1,
    ]);

    $submission->requirements()->create(
        KycSubmissionRequirement::snapshotOf($type, true)
    );

    return $type;
}

describe('creating and editing', function () {
    it('creates a type with every configurable field', function () {
        $type = app(ManageKycDocumentTypes::class)->create([
            'key' => 'trade_licence',
            'name' => 'Trade licence',
            'instructions' => 'Current year only.',
            'is_required' => true,
            'is_active' => true,
            'requires_file' => true,
            'requires_value' => false,
            'accepted_mime_types' => ['application/pdf'],
            'max_size_kb' => 2048,
        ], $this->admin);

        expect($type->key)->toBe('trade_licence')
            ->and($type->max_size_kb)->toBe(2048)
            ->and($type->accepted_mime_types)->toBe(['application/pdf']);

        $this->assertDatabaseHas('audit_logs', ['action' => 'kyc.document_type_created']);
    });

    it('appends a new type to the end of the order', function () {
        KycDocumentType::factory()->create(['sort_order' => 7]);

        $type = app(ManageKycDocumentTypes::class)->create([
            'key' => 'later',
            'name' => 'Later',
            'is_required' => false,
            'is_active' => true,
            'requires_file' => true,
            'requires_value' => false,
            'accepted_mime_types' => ['application/pdf'],
            'max_size_kb' => 1024,
        ], $this->admin);

        expect($type->sort_order)->toBe(8);
    });

    it('reorders in one transaction', function () {
        // A half-applied reorder leaves two types claiming a position, and the
        // form silently falls back to insertion order.
        $first = KycDocumentType::factory()->create(['sort_order' => 0]);
        $second = KycDocumentType::factory()->create(['sort_order' => 1]);

        app(ManageKycDocumentTypes::class)->reorder(
            [$second->public_id, $first->public_id],
            $this->admin,
        );

        expect($second->refresh()->sort_order)->toBe(0)
            ->and($first->refresh()->sort_order)->toBe(1);
    });
});

describe('pausing, archiving and deleting', function () {
    it('pauses a type without retiring it', function () {
        $type = KycDocumentType::factory()->create();

        app(ManageKycDocumentTypes::class)->setActive($type, false, $this->admin);

        expect($type->refresh()->is_active)->toBeFalse()
            ->and($type->isArchived())->toBeFalse();
    });

    it('resumes a paused type', function () {
        $type = KycDocumentType::factory()->inactive()->create();

        app(ManageKycDocumentTypes::class)->setActive($type, true, $this->admin);

        expect($type->refresh()->is_active)->toBeTrue();
    });

    it('deactivates as it archives, so the two cannot disagree', function () {
        $type = KycDocumentType::factory()->create();

        app(ManageKycDocumentTypes::class)->archive($type, $this->admin);

        expect($type->refresh()->isArchived())->toBeTrue()
            ->and($type->is_active)->toBeFalse();
    });

    it('will not resurrect an archived type', function () {
        $type = KycDocumentType::factory()->archived()->create();

        expect(fn () => app(ManageKycDocumentTypes::class)->setActive($type, true, $this->admin))
            ->toThrow(InvalidArgumentException::class, 'cannot be reactivated');
    });

    it('will not edit an archived type', function () {
        // It is part of a historical record. Editing it would change what past
        // rounds appear to have asked for.
        $type = KycDocumentType::factory()->archived()->create();

        expect(fn () => app(ManageKycDocumentTypes::class)->update($type, ['name' => 'New'], $this->admin))
            ->toThrow(InvalidArgumentException::class, 'archived');
    });

    it('deletes a type nothing has ever referenced', function () {
        $type = KycDocumentType::factory()->create();

        app(ManageKycDocumentTypes::class)->delete($type, $this->admin);

        $this->assertDatabaseMissing('kyc_document_types', ['id' => $type->id]);
    });

    it('refuses to delete one a submission has referenced', function () {
        $type = typeTestReferencedType();

        expect(fn () => app(ManageKycDocumentTypes::class)->delete($type, $this->admin))
            ->toThrow(InvalidArgumentException::class, 'Archive it instead');

        $this->assertDatabaseHas('kyc_document_types', ['id' => $type->id]);
    });

    it('archives a referenced type instead, keeping the record readable', function () {
        $type = typeTestReferencedType();

        app(ManageKycDocumentTypes::class)->archive($type, $this->admin);

        expect($type->refresh()->isArchived())->toBeTrue();

        // The round still names it, and still knows what it asked for.
        $this->assertDatabaseHas('kyc_submission_requirements', [
            'kyc_document_type_id' => $type->id,
        ]);
    });
});

describe('who may configure it', function () {
    it('is manage-settings, not approve', function () {
        // Shaping the catalogue decides what every future applicant provides;
        // reviewing decides one case.
        $reviewer = testPlatformStaff(PlatformRole::KycManager);
        $type = KycDocumentType::factory()->create();

        expect($reviewer->can('viewAny', KycDocumentType::class))->toBeTrue()
            ->and(User::factory()->staff()->create()->can('update', $type))->toBeFalse();
    });

    it('never offers deletion of a referenced type', function () {
        $type = typeTestReferencedType();

        expect(typeTestConfigurer()->can('delete', $type))->toBeFalse();
    });

    it('never offers editing of an archived type', function () {
        $type = KycDocumentType::factory()->archived()->create();

        expect(typeTestConfigurer()->can('update', $type))->toBeFalse();
    });

    it('refuses even a Super Admin at the action', function () {
        /*
         * Super Admin passes every policy through `Gate::before`, which is
         * deliberate — the grant must not drift out of step with the
         * catalogue. So "a referenced type is never deleted" cannot live in a
         * policy alone: it is an invariant of the record, and the action holds
         * it whatever the caller is permitted to do.
         */
        $type = typeTestReferencedType();

        expect($this->admin->can('delete', $type))->toBeTrue()
            ->and(fn () => app(ManageKycDocumentTypes::class)->delete($type, $this->admin))
            ->toThrow(InvalidArgumentException::class, 'Archive it instead');
    });
});
