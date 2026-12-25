<?php

namespace App\Domain\Kyc\Queries;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Batch\KycRoundPresenter;
use App\Domain\Kyc\Batch\PartnerKycRound;
use App\Domain\Kyc\Batch\SupplierKycRound;
use App\Domain\Kyc\KycDocumentStore;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierKycDocument;
use App\Domain\Supplier\SupplierKycDocumentStore;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Everything a partner or a vendor sent for verification, as the account page
 * shows it (D129): the latest round that holds anything, group by group, each
 * document opened and downloaded only through the routes that authorise and
 * record every access, each secret value masked until it is revealed the same
 * recorded way. Read-only: nothing here is judged; the review page decides.
 */
class SubmittedKyc
{
    public function __construct(
        private readonly KycRoundPresenter $presenter,
        private readonly KycDocumentStore $partnerStore,
        private readonly SupplierKycDocumentStore $supplierStore,
    ) {}

    /**
     * @return array{round: string, submitted_at: string|null, batch: array<string, mixed>|null, facts: array{id_document: string|null, id_number: array{label: string, preview: string|null, requirement: string, slot: string}|null, date_of_birth: string|null, trade_licence_number: array{label: string, preview: string|null, requirement: string, slot: string}|null, tin_number: array{label: string, preview: string|null, requirement: string, slot: string}|null, bin_number: array{label: string, preview: string|null, requirement: string, slot: string}|null}, documents: array<int, array<string, mixed>>, fields: array<int, array<string, mixed>>}|null
     */
    public function forPartner(BusinessAccount $account, User $viewer): ?array
    {
        $round = KycSubmission::query()
            ->where('business_account_id', $account->id)
            ->where(fn ($query) => $query->has('documents')->orHas('fields'))
            ->orderByDesc('round')
            ->with(['documents.documentType', 'fields.documentType', 'requirements'])
            ->first();

        if ($round === null) {
            return null;
        }

        $mayOpen = $viewer->can(PermissionCatalogue::name(PermissionModule::Kyc, PermissionAction::ViewKycDocuments));
        $grouped = $this->presenter->present(new PartnerKycRound($round, $this->partnerStore));

        return [
            'round' => $round->public_id,
            'submitted_at' => $round->submitted_at?->toIso8601String(),
            'batch' => $grouped === null ? null : $this->readOnly($grouped, $mayOpen, $viewer),
            'facts' => $this->facts($grouped),
            // A round from before batches keeps its flat lists.
            'documents' => $grouped !== null ? [] : $round->documents->map(fn ($document) => [
                'id' => $document->public_id,
                'label' => $document->documentType?->name,
                'original_name' => $document->original_name,
                'size_bytes' => $document->size_bytes,
                'image' => str_starts_with((string) $document->mime_type, 'image/'),
            ])->values()->all(),
            'fields' => $grouped !== null ? [] : $round->fields->map(fn ($field) => [
                'label' => $field->documentType?->name,
                'value' => $mayOpen ? (string) $field->value : $field->masked(),
            ])->values()->all(),
        ];
    }

    /**
     * @return array{round: string, submitted_at: string|null, batch: array<string, mixed>|null, facts: array{id_document: string|null, id_number: array{label: string, preview: string|null, requirement: string, slot: string}|null, date_of_birth: string|null, trade_licence_number: array{label: string, preview: string|null, requirement: string, slot: string}|null, tin_number: array{label: string, preview: string|null, requirement: string, slot: string}|null, bin_number: array{label: string, preview: string|null, requirement: string, slot: string}|null}, documents: array<int, array<string, mixed>>, fields: array<int, array<string, mixed>>}|null
     */
    public function forSupplier(Supplier $supplier, User $viewer): ?array
    {
        $round = $supplier->kycSubmissions()
            ->where(fn ($query) => $query->has('documents')->orHas('fields'))
            ->with(['documents', 'requirements', 'fields'])
            ->first();

        if ($round === null) {
            return null;
        }

        // Whoever may see the vendor may open its documents; the route
        // authorises and records each opening, as on the review page.
        $mayOpen = Gate::forUser($viewer)->allows('view', $supplier);
        $grouped = $this->presenter->present(new SupplierKycRound($round, $this->supplierStore));

        return [
            'round' => $round->public_id,
            'submitted_at' => $round->submitted_at?->toIso8601String(),
            'batch' => $grouped === null ? null : $this->readOnly($grouped, $mayOpen, $viewer),
            'facts' => $this->facts($grouped),
            'documents' => $grouped !== null ? [] : $round->documents->map(fn (SupplierKycDocument $document) => [
                'id' => $document->public_id,
                'label' => $round->requirements->firstWhere('key', $document->document_type)->name ?? $document->document_type,
                'original_name' => $document->original_name,
                'size_bytes' => $document->size_bytes,
                'image' => str_starts_with((string) $document->mime_type, 'image/'),
            ])->values()->all(),
            'fields' => $grouped !== null ? [] : $round->fields->map(fn ($field) => [
                'label' => $round->requirements->firstWhere('key', $field->key)->name ?? $field->key,
                'value' => (string) $field->value,
            ])->values()->all(),
        ];
    }

    /** The number each identity document is asked for (D106). */
    protected const ID_NUMBERS = ['nid_number', 'national_id_number', 'passport_number', 'licence_number'];

    /**
     * The facts the account page's cards show from the round (D129): the
     * identity document's number and the date of birth given with it, and the
     * business documents' numbers (trade licence, TIN, BIN). A number is only ever its masked preview
     * here; the full value is revealed through the recorded route.
     *
     * @param  array<string, mixed>|null  $grouped
     * @return array{id_document: string|null, id_number: array{label: string, preview: string|null, requirement: string, slot: string}|null, date_of_birth: string|null, trade_licence_number: array{label: string, preview: string|null, requirement: string, slot: string}|null, tin_number: array{label: string, preview: string|null, requirement: string, slot: string}|null, bin_number: array{label: string, preview: string|null, requirement: string, slot: string}|null}
     */
    protected function facts(?array $grouped): array
    {
        $facts = ['id_document' => null, 'id_number' => null, 'date_of_birth' => null, 'trade_licence_number' => null, 'tin_number' => null, 'bin_number' => null];

        /** @var list<array<string, mixed>> $groups */
        $groups = $grouped['groups'] ?? [];

        foreach ($groups as $group) {
            /** @var list<array<string, mixed>> $options */
            $options = $group['options'] ?? [];

            foreach ($options as $option) {
                /** @var list<array<string, mixed>> $slots */
                $slots = $option['slots'] ?? [];

                foreach ($slots as $slot) {
                    /** @var array<string, mixed>|null $current */
                    $current = $slot['current'] ?? null;

                    if ($current === null || ($current['kind'] ?? null) !== 'value') {
                        continue;
                    }

                    $fact = [
                        'label' => (string) $slot['label'],
                        'preview' => isset($current['value_preview']) ? (string) $current['value_preview'] : null,
                        'requirement' => (string) $option['key'],
                        'slot' => (string) $slot['key'],
                    ];

                    if (in_array($slot['key'], self::ID_NUMBERS, true) && $facts['id_number'] === null) {
                        $facts['id_number'] = $fact;
                        $facts['id_document'] = (string) $option['name'];
                    } elseif ($slot['key'] === 'date_of_birth' && $facts['date_of_birth'] === null) {
                        $facts['date_of_birth'] = $fact['preview'];
                    } elseif ($slot['key'] === 'trade_licence_number' && $facts['trade_licence_number'] === null) {
                        $facts['trade_licence_number'] = $fact;
                    } elseif (in_array($slot['key'], ['tin', 'tin_number'], true) && $facts['tin_number'] === null) {
                        $facts['tin_number'] = $fact;
                    } elseif (in_array($slot['key'], ['bin', 'bin_number'], true) && $facts['bin_number'] === null) {
                        $facts['bin_number'] = $fact;
                    }
                }
            }
        }

        return $facts;
    }

    /**
     * The round as the review page shows it, with every way of deciding off.
     *
     * @param  array<string, mixed>  $grouped
     * @return array<string, mixed>
     */
    protected function readOnly(array $grouped, bool $mayOpen, User $viewer): array
    {
        return [
            ...$grouped,
            'review' => [
                'problems' => [],
                'corrections' => [],
                'awaits_review' => false,
                'can_open_documents' => $mayOpen,
                'can_judge' => false,
                'can_view_sensitive' => $viewer->can('viewSensitive', KycBatch::class),
            ],
        ];
    }
}
