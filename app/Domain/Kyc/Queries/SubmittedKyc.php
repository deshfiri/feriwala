<?php

namespace App\Domain\Kyc\Queries;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Batch\KycEvidenceItem;
use App\Domain\Kyc\Batch\KycRound;
use App\Domain\Kyc\Batch\KycRoundDefinition;
use App\Domain\Kyc\Batch\KycRoundPresenter;
use App\Domain\Kyc\Batch\PartnerKycRound;
use App\Domain\Kyc\Batch\SupplierKycRound;
use App\Domain\Kyc\Enums\KycValueFormat;
use App\Domain\Kyc\IdentityDocuments;
use App\Domain\Kyc\KycDocumentStore;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Kyc\Models\StaffEnteredDetail;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierKycDocument;
use App\Domain\Supplier\SupplierKycDocumentStore;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Everything a partner or a vendor sent for verification, as the account page
 * shows it (D130): the latest round that holds anything, group by group, each
 * document opened and downloaded only through the routes that authorise and
 * record every access, each secret value masked until it is revealed the same
 * recorded way. Read-only: nothing here is judged; the review page decides.
 *
 * @phpstan-type PersonalAddress array{text: string|null, hidden: array{label: string, preview: string, requirement: string, slot: string}|null, documents: list<array{id: string, label: string, original_name: string|null, size_bytes: int|null, image: bool}>, can_open: bool}
 */
class SubmittedKyc
{
    public function __construct(
        private readonly KycRoundPresenter $presenter,
        private readonly KycDocumentStore $partnerStore,
        private readonly SupplierKycDocumentStore $supplierStore,
    ) {}

    /**
     * @return array{round: string, submitted_at: string|null, batch: array<string, mixed>|null, facts: array{id_document: string|null, id_number: array{label: string, preview: string|null, requirement: string, slot: string}|null, date_of_birth: string|null, trade_licence_number: array{label: string, preview: string|null, requirement: string, slot: string}|null, tin_number: array{label: string, preview: string|null, requirement: string, slot: string}|null, bin_number: array{label: string, preview: string|null, requirement: string, slot: string}|null}, address: PersonalAddress|null, documents: array<int, array<string, mixed>>, fields: array<int, array<string, mixed>>}|null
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
        $given = new PartnerKycRound($round, $this->partnerStore);
        $grouped = $this->presenter->present($given);

        return [
            'round' => $round->public_id,
            'submitted_at' => $round->submitted_at?->toIso8601String(),
            'batch' => $grouped === null ? null : $this->readOnly($grouped, $mayOpen, $viewer),
            'facts' => $this->facts($grouped),
            'address' => $this->personalAddress($given, $mayOpen),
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

    /** The KYC numbers a card may fill in (D133). */
    public const CARD_FIELDS = ['id_number', 'date_of_birth', 'trade_licence_number', 'tin_number', 'bin_number'];

    /**
     * The numbers staff may correct although the KYC holds them (D164). The
     * KYC keeps what the partner gave; the correction is kept beside it.
     */
    public const CORRECTABLE = ['trade_licence_number'];

    /** What each card field is asked as, by slot key (D133). */
    protected const FIELD_SLOTS = [
        'trade_licence_number' => ['trade_licence_number'],
        'tin_number' => ['tin', 'tin_number'],
        'bin_number' => ['bin', 'bin_number'],
    ];

    /**
     * Where staff may fill in a partner's missing KYC numbers from the account
     * page (D133): each field's place in the current round, and whether that
     * round is still open. Read-only: looking never opens a round.
     *
     * @return array{open: bool, targets: array<string, string>, documents: list<array{key: string, name: string, number_label: string, number: string|null, dob: string|null}>, document: string|null, holds: list<string>, modes: array<string, string>}
     */
    public function targetsForPartner(BusinessAccount $account): array
    {
        $round = KycSubmission::query()->where('business_account_id', $account->id)->orderByDesc('round')->first();
        $given = $this->givenByPartner($account);

        return $this->withModes(
            $this->targets($round === null ? null : new PartnerKycRound($round, $this->partnerStore), $round?->status->isEditable() ?? false),
            $this->facts($given === null ? null : $this->presenter->present($given)),
            self::CORRECTABLE,
        );
    }

    /** The latest round that holds anything a partner gave. */
    protected function givenByPartner(BusinessAccount $account): ?PartnerKycRound
    {
        $given = KycSubmission::query()
            ->where('business_account_id', $account->id)
            ->where(fn ($query) => $query->has('documents')->orHas('fields'))
            ->orderByDesc('round')
            ->first();

        return $given === null ? null : new PartnerKycRound($given, $this->partnerStore);
    }

    /**
     * The whole number a partner's KYC holds for a card field, for the server
     * to compare a correction with (D164); never sent to a page.
     */
    public function heldByPartner(BusinessAccount $account, string $field): ?string
    {
        $given = $this->givenByPartner($account);
        $fact = $given === null ? null : ($this->facts($this->presenter->present($given))[$field] ?? null);

        return is_array($fact) ? $given->revealValue($fact['requirement'], $fact['slot']) : null;
    }

    /** Whether a number staff typed in corrects the one the KYC holds now (D164). */
    protected function isCorrection(BusinessAccount|Supplier $subject, StaffEnteredDetail $detail): bool
    {
        return $subject instanceof BusinessAccount
            && in_array($detail->field, self::CORRECTABLE, true)
            && $detail->corrects !== null
            && $detail->corrects === $this->heldByPartner($subject, $detail->field);
    }

    /**
     * {@see targetsForPartner()} for a vendor.
     *
     * @return array{open: bool, targets: array<string, string>, documents: list<array{key: string, name: string, number_label: string, number: string|null, dob: string|null}>, document: string|null, holds: list<string>, modes: array<string, string>}
     */
    public function targetsForSupplier(Supplier $supplier): array
    {
        $round = $supplier->kycSubmissions()->first();
        $given = $supplier->kycSubmissions()->where(fn ($query) => $query->has('documents')->orHas('fields'))->first();

        return $this->withModes(
            $this->targets($round === null ? null : new SupplierKycRound($round, $this->supplierStore), $round?->status->isEditable() ?? false),
            $this->facts($given === null ? null : $this->presenter->present(new SupplierKycRound($given, $this->supplierStore))),
        );
    }

    /**
     * Each field's target (`slot:{requirement}:{slot}`), as the round asks it.
     * The identity number and date of birth come from the document chosen, or
     * the National ID when none is yet.
     *
     * @return array{open: bool, targets: array<string, string>, documents: list<array{key: string, name: string, number_label: string, number: string|null, dob: string|null}>, document: string|null}
     */
    protected function targets(?KycRound $round, bool $open): array
    {
        $definition = $round?->definition();

        if ($definition === null) {
            return ['open' => false, 'targets' => [], 'documents' => [], 'document' => null];
        }

        $chosen = array_keys(array_filter(
            $round->evidence(),
            fn ($item) => ! $item->isRejected(),
        ));
        $targets = [];
        $identity = null;
        $documents = [];

        foreach ($definition->groups() as $group) {
            foreach ($group['requirements'] as $requirement) {
                $keys = array_column($requirement['slots'], 'key');
                $number = array_values(array_intersect($keys, self::ID_NUMBERS))[0] ?? null;

                if ($number !== null) {
                    // Every identity document it asks for, so staff say which one (D133).
                    $label = $number;

                    foreach ($requirement['slots'] as $each) {
                        if ($each['key'] === $number) {
                            $label = (string) $each['label'];
                        }
                    }

                    $documents[] = [
                        'key' => (string) $requirement['key'],
                        'name' => (string) $requirement['name'],
                        'number_label' => (string) $label,
                        'number' => 'slot:'.$requirement['key'].':'.$number,
                        'dob' => in_array('date_of_birth', $keys, true) ? 'slot:'.$requirement['key'].':date_of_birth' : null,
                    ];

                    $given = array_filter($chosen, fn (string $key) => str_starts_with($key, $requirement['key'].'|') || str_starts_with($key, $requirement['key'].':'));
                    $better = $given !== [] || ($identity === null && $requirement['name'] === IdentityDocuments::NATIONAL_ID);

                    if ($identity === null || $better) {
                        $identity = ['requirement' => $requirement['key'], 'number' => $number, 'dob' => in_array('date_of_birth', $keys, true)];
                    }
                }

                foreach (self::FIELD_SLOTS as $field => $slots) {
                    $slot = array_values(array_intersect($keys, $slots))[0] ?? null;

                    if ($slot !== null && ! isset($targets[$field])) {
                        $targets[$field] = 'slot:'.$requirement['key'].':'.$slot;
                    }
                }
            }
        }

        if ($identity !== null) {
            $targets['id_number'] = 'slot:'.$identity['requirement'].':'.$identity['number'];

            if ($identity['dob']) {
                $targets['date_of_birth'] = 'slot:'.$identity['requirement'].':date_of_birth';
            }
        }

        return ['open' => $open, 'targets' => $targets, 'documents' => $documents, 'document' => $identity['requirement'] ?? null];
    }

    /**
     * The places an identity number and its date of birth go, for the document
     * staff chose; the one already given, or the National ID, when none is.
     *
     * @param  array{open: bool, targets: array<string, string>, documents: list<array{key: string, name: string, number_label: string, number: string|null, dob: string|null}>, document: string|null, holds?: list<string>, modes?: array<string, string>}  $round
     * @return array{number: string|null, dob: string|null}|null null for a document the round does not ask for
     */
    public static function identityTargets(array $round, ?string $document): ?array
    {
        $key = filled($document) ? $document : $round['document'];

        foreach ($round['documents'] as $each) {
            if ($each['key'] === $key && $each['number'] !== null) {
                return ['number' => $each['number'], 'dob' => $each['dob']];
            }
        }

        return filled($document) ? null : ['number' => $round['targets']['id_number'] ?? null, 'dob' => $round['targets']['date_of_birth'] ?? null];
    }

    /**
     * What each card field may do (D134): go into the KYC while its round is
     * open and asks for it; stay as it is when the KYC already holds it and
     * cannot take a change, unless staff may correct it (D164); otherwise be kept as typed in by staff, so a
     * number the KYC never asked for, or typed after activation, still has
     * its place. Every identity document is offered, asked for or not.
     *
     * @param  array{open: bool, targets: array<string, string>, documents: list<array{key: string, name: string, number_label: string, number: string|null, dob: string|null}>, document: string|null}  $round
     * @param  array<string, mixed>  $facts
     * @param  list<string>  $correctable
     * @return array{open: bool, targets: array<string, string>, documents: list<array{key: string, name: string, number_label: string, number: string|null, dob: string|null}>, document: string|null, holds: list<string>, modes: array<string, string>}
     */
    protected function withModes(array $round, array $facts, array $correctable = []): array
    {
        $names = array_column($round['documents'], 'name');

        foreach ([IdentityDocuments::NATIONAL_ID, IdentityDocuments::PASSPORT, IdentityDocuments::DRIVING_LICENCE] as $name) {
            if (! in_array($name, $names, true)) {
                $round['documents'][] = ['key' => $name, 'name' => $name, 'number_label' => self::numberLabel($name), 'number' => null, 'dob' => null];
            }
        }

        $holds = array_values(array_filter(self::CARD_FIELDS, fn (string $field) => ($facts[$field] ?? null) !== null));
        $modes = [];

        foreach (self::CARD_FIELDS as $field) {
            $target = $round['targets'][$field] ?? null;
            $takes = $round['open'] && $target !== null;
            $modes[$field] = $takes ? 'kyc' : (in_array($field, $holds, true) && ! in_array($field, $correctable, true) ? 'locked' : 'manual');
        }

        return [...$round, 'holds' => $holds, 'modes' => $modes];
    }

    /** What an identity document's number is called, in the current language. */
    public static function numberLabel(string $document): string
    {
        foreach (IdentityDocuments::slots($document) as $slot) {
            if (($slot['evidence'] ?? null) === 'value') {
                return (string) (app()->getLocale() === 'bn' ? $slot['label_bn'] : $slot['label']);
            }
        }

        return __('account.profile_edit.facts.id_number');
    }

    /**
     * The KYC numbers typed into an Edit pop-up, split by where each goes
     * (D133, D134): into the open round that asks for it, or kept as typed
     * in by staff. One the KYC already holds and cannot change is refused,
     * unless staff may correct it (D164).
     *
     * @param  array{open: bool, targets: array<string, string>, documents: list<array{key: string, name: string, number_label: string, number: string|null, dob: string|null}>, document: string|null, holds?: list<string>, modes?: array<string, string>}  $round
     * @param  array<string, mixed>  $input  the request's `kyc` block
     * @return array{kyc: list<array{field: string, target: string, value: string}>, manual: array<string, string>, document: string|null}
     *
     * @throws ValidationException
     */
    public static function typed(array $round, array $input, ?string $document): array
    {
        $identity = self::identityTargets($round, $document);
        $key = filled($document) ? $document : $round['document'];
        $name = null;

        foreach ($round['documents'] as $each) {
            if ($each['key'] === $key) {
                $name = $each['name'];
            }
        }

        if (filled($document) && $name === null) {
            throw ValidationException::withMessages(['kyc.id_document' => __('validation.in', ['attribute' => 'id document'])]);
        }

        $kyc = [];
        $manual = [];

        foreach (self::CARD_FIELDS as $field) {
            $value = trim(is_scalar($input[$field] ?? null) ? (string) $input[$field] : '');

            if ($value === '') {
                continue;
            }

            if (mb_strlen($value) > 255) {
                throw ValidationException::withMessages(['kyc.'.$field => __('validation.max.string', ['attribute' => $field, 'max' => 255])]);
            }

            $target = match ($field) {
                'id_number' => $identity['number'] ?? null,
                'date_of_birth' => $identity['dob'] ?? null,
                default => $round['targets'][$field] ?? null,
            };

            if ($round['open'] && $target !== null) {
                $kyc[] = ['field' => $field, 'target' => $target, 'value' => $value];

                continue;
            }

            if (in_array($field, $round['holds'] ?? [], true) && ($round['modes'][$field] ?? null) !== 'manual') {
                throw ValidationException::withMessages(['kyc.'.$field => __('account.profile_edit.kyc.given')]);
            }

            if ($field === 'date_of_birth' && (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1 || strtotime($value) === false || $value >= now()->toDateString())) {
                throw ValidationException::withMessages(['kyc.date_of_birth' => __('validation.before', ['attribute' => __('account.profile_edit.facts.date_of_birth'), 'date' => __('validation.attributes.today')])]);
            }

            $manual[$field] = $value;
        }

        return ['kyc' => $kyc, 'manual' => $manual, 'document' => $name ?? IdentityDocuments::NATIONAL_ID];
    }

    /**
     * The facts the cards show (D130, D134): what the KYC holds first; where
     * it holds nothing, or staff corrected what it holds (D164), what staff
     * typed in by hand, masked, each with the recorded route that reveals it.
     *
     * @param  array<string, mixed>|null  $facts  the KYC's own facts, or null
     * @return array<string, mixed>
     */
    public function cardFacts(BusinessAccount|Supplier $subject, ?array $facts): array
    {
        $facts ??= ['id_document' => null, 'id_number' => null, 'date_of_birth' => null, 'trade_licence_number' => null, 'tin_number' => null, 'bin_number' => null];

        $details = StaffEnteredDetail::query()
            ->where($subject instanceof BusinessAccount ? 'business_account_id' : 'supplier_id', $subject->id)
            ->get()
            ->keyBy('field');

        foreach ($details as $field => $detail) {
            if (($facts[$field] ?? null) !== null && ! $this->isCorrection($subject, $detail)) {
                continue;
            }

            if ($field === 'date_of_birth') {
                $facts['date_of_birth'] = $detail->value;

                continue;
            }

            $facts[$field] = [
                'label' => match ($field) {
                    'id_number' => self::numberLabel((string) $detail->document),
                    'trade_licence_number' => __('account.profile_edit.facts.trade_licence'),
                    'tin_number' => __('account.profile_edit.facts.tin'),
                    default => __('account.profile_edit.facts.bin'),
                },
                'preview' => $detail->masked(),
                'entered_at' => $detail->updated_at?->getTimestamp(),
                'requirement' => 'entered',
                'slot' => $field,
                'url' => $subject instanceof BusinessAccount
                    ? route('admin.accounts.entered-detail', ['account' => $subject, 'field' => $field])
                    : route('admin.suppliers.entered-detail', ['supplier' => $subject, 'field' => $field]),
            ];

            if ($field === 'id_number') {
                $facts['id_document'] = $detail->document;
            }
        }

        return $facts;
    }

    /**
     * The facts the account page's cards show from the round (D130): the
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

    /** Words that make an address the business's, not the person's. */
    protected const BUSINESS_WORDS = '/\b(business|company|trade|shop|store|office|warehouse)\b/i';

    /** Words that make it the person's, wherever the set puts it. */
    protected const PERSONAL_WORDS = '/\b(personal|home|residential|present|permanent|current)\b/i';

    /**
     * The home address given for verification. Staff build the set, so it is
     * found by what it is called ("Personal Address", "Address proof"), and may
     * be typed, a document, or both. Typed text marked sensitive stays masked,
     * as does any for a viewer who may not open what was sent.
     *
     * @return PersonalAddress|null null when none was given
     */
    protected function personalAddress(KycRound $round, bool $mayOpen): ?array
    {
        $evidence = $round->evidence();
        $lines = [];
        $hidden = null;
        $documents = [];

        foreach ($round->definition()?->groups() ?? [] as $group) {
            $section = KycRoundDefinition::localized($group, 'name', 'en');

            foreach ($group['requirements'] as $requirement) {
                $name = KycRoundDefinition::localized($requirement, 'name', 'en');

                if ($this->isBusinessAddress($section, $name)) {
                    continue;
                }

                $named = $this->saysAddress($name);
                $typed = [];

                foreach ($requirement['slots'] as $slot) {
                    $item = $evidence[KycEvidenceItem::keyFor((string) $requirement['key'], (string) $slot['key'])] ?? null;

                    if ($item === null) {
                        continue;
                    }

                    if ($item->kind === KycEvidenceItem::FILE) {
                        if ($item->documentId !== null && ($named || $this->saysAddress($section))) {
                            $documents[] = [
                                'id' => $item->documentId,
                                'label' => KycRoundDefinition::localized($requirement, 'name'),
                                'original_name' => $item->name,
                                'size_bytes' => $item->sizeBytes,
                                'image' => str_starts_with((string) $item->mime, 'image/'),
                            ];
                        }

                        continue;
                    }

                    if ($slot['evidence'] !== 'value' || KycValueFormat::of($slot) !== KycValueFormat::Text
                        || ! ($named || $this->saysAddress(KycRoundDefinition::localized($slot, 'label', 'en')))) {
                        continue;
                    }

                    if ($slot['sensitive'] || ! $mayOpen) {
                        $hidden ??= [
                            'label' => KycRoundDefinition::localized($slot, 'label'),
                            'preview' => (string) $item->maskedValue,
                            'requirement' => (string) $requirement['key'],
                            'slot' => (string) $slot['key'],
                        ];

                        continue;
                    }

                    $typed[] = trim((string) $round->revealValue((string) $requirement['key'], (string) $slot['key']));
                }

                // The first one typed: a present address before a permanent one.
                $lines = $lines === [] ? array_values(array_filter($typed)) : $lines;
            }
        }

        if ($lines === [] && $hidden === null && $documents === []) {
            return null;
        }

        return [
            'text' => $lines === [] ? null : implode(', ', $lines),
            'hidden' => $lines === [] ? $hidden : null,
            'documents' => $documents,
            'can_open' => $mayOpen,
        ];
    }

    /** An address to live at, not an email or a website. */
    protected function saysAddress(string $words): bool
    {
        return preg_match('/\baddress\b/i', $words) === 1 && preg_match('/\b(e-?mail|web|website|ip)\b/i', $words) !== 1;
    }

    /** What the item itself is called counts before the section it sits in. */
    protected function isBusinessAddress(string $section, string $name): bool
    {
        if (preg_match(self::BUSINESS_WORDS, $name) === 1) {
            return true;
        }

        return preg_match(self::PERSONAL_WORDS, $name) !== 1 && preg_match(self::BUSINESS_WORDS, $section) === 1;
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
