<?php

namespace App\Domain\Supplier;

use App\Domain\Account\OnboardingApplication;
use App\Domain\Address\Actions\SaveSharedAddress;
use App\Domain\Address\Enums\AddressOwnerType;
use App\Domain\Address\Enums\AddressStatus;
use App\Domain\Address\Enums\SupplierAddressType;
use App\Domain\Address\Models\SharedAddress;
use App\Domain\Location\AddressPlaceInput;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Location\Queries\AddressDirectory;
use App\Domain\Supplier\Models\Supplier;
use Illuminate\Validation\ValidationException;

/**
 * A vendor's business and warehouse address in the Banij address format
 * (D128): a district and an area from the address list, the detailed address
 * and the postcode, kept in the vendor's own address book — the business
 * address as its registered address, the warehouse as its pickup address.
 *
 * The profile's text columns stay, written from the address as Banij writes
 * it out, because the mobile app, documents and older screens read them. An
 * older vendor's free-text address is shown until a Banij address replaces it.
 */
class SupplierPlaces
{
    /** The form's address blocks, and the address-book type each one is. */
    public const BLOCKS = [
        'business_address' => SupplierAddressType::Registered,
        'warehouse_address' => SupplierAddressType::Pickup,
    ];

    public function __construct(
        protected SaveSharedAddress $save,
        protected AddressPlaceInput $places,
    ) {}

    /**
     * Each block as a form opens it: the saved address, or null.
     *
     * @return array<string, array<string, mixed>|null>
     */
    public function forms(Supplier $supplier): array
    {
        $application = app(OnboardingApplication::class);

        return array_map(
            fn (SupplierAddressType $type) => ($address = $this->current($supplier, $type)) === null ? null : $application->addressForm($address),
            self::BLOCKS,
        );
    }

    /**
     * The blocks a form sent, checked, as the address each will be: a block
     * left out (or sent empty when it is optional) is not there.
     *
     * @param  array<string, mixed>  $input  the request, with `{block}_place` arrays
     * @param  list<string>  $required  the blocks that must be given
     * @return array<string, array<string, mixed>>
     *
     * @throws ValidationException
     */
    public function read(array $input, array $required = []): array
    {
        $given = [];

        foreach (array_keys(self::BLOCKS) as $block) {
            $place = $input[$block.'_place'] ?? null;
            $filled = is_array($place) && array_filter($place, fn ($value) => filled($value)) !== [];

            if (! $filled && ! in_array($block, $required, true)) {
                continue;
            }

            $validator = validator(is_array($place) ? $place : [], [
                ...AddressPlaceInput::rules(),
                'detailed_address' => ['required', 'string', 'max:500'],
                'postcode' => ['nullable', 'string', 'regex:/^\d{4}$/'],
            ]);

            if ($validator->fails()) {
                $errors = [];

                foreach ($validator->errors()->messages() as $field => $messages) {
                    $errors[$block.'_place.'.$field] = $messages;
                }

                throw ValidationException::withMessages($errors);
            }

            $validated = $validator->validated();
            $resolved = $this->places->resolve($validated);
            $postcode = filled($validated['postcode'] ?? null) ? (string) $validated['postcode'] : null;

            $given[$block] = [
                ...$resolved,
                'detailed_address' => trim((string) $validated['detailed_address']),
                // As the address book keeps it: the area's own when none is given.
                'postcode' => $postcode ?? ($resolved['area_id'] === null ? null : AddressArea::query()->whereKey($resolved['area_id'])->value('postal_code')),
            ];
        }

        return $given;
    }

    /**
     * Keeps the addresses read by {@see read()} in the vendor's address book
     * and says how each is written out, for the profile's text column.
     *
     * @param  array<string, array<string, mixed>>  $places
     * @return array<string, string> block => the address as text
     */
    public function save(Supplier $supplier, array $places): array
    {
        $texts = [];

        foreach ($places as $block => $place) {
            $address = $this->save->handle(
                ownerType: AddressOwnerType::Supplier,
                ownerId: $supplier->id,
                type: self::BLOCKS[$block]->value,
                contactName: $supplier->contact_person_name,
                contactMobile: (string) $supplier->mobile,
                divisionId: (int) $place['division_id'],
                districtId: (int) $place['district_id'],
                upazilaId: $place['upazila_id'] === null ? null : (int) $place['upazila_id'],
                unionId: $place['union_id'] === null ? null : (int) $place['union_id'],
                detailedAddress: (string) $place['detailed_address'],
                landmark: null,
                postcode: $place['postcode'],
                existing: $this->current($supplier, self::BLOCKS[$block]),
                areaId: $place['area_id'] === null ? null : (int) $place['area_id'],
            );

            $texts[$block] = implode("\n", $address->lines());
        }

        return $texts;
    }

    /**
     * How an address will be written out before it is kept, so the profile
     * edit can check and audit the text along with everything else.
     *
     * @param  array<string, mixed>  $place
     */
    public function preview(array $place): string
    {
        $address = new SharedAddress([
            'detailed_address' => $place['detailed_address'],
            'postcode' => $place['postcode'],
        ]);
        $address->location_snapshot = app(SaveSharedAddress::class)->snapshotFor(
            (int) $place['division_id'],
            (int) $place['district_id'],
            $place['upazila_id'] === null ? null : (int) $place['upazila_id'],
            $place['union_id'] === null ? null : (int) $place['union_id'],
            $place['area_id'] === null ? null : (int) $place['area_id'],
        );

        return implode("\n", $address->lines());
    }

    /**
     * A block a draft kept, as the form reopens it: only once an area was
     * chosen, since that is what the fields open on.
     *
     * @return array<string, mixed>|null
     */
    public function draftForm(mixed $place): ?array
    {
        if (! is_array($place) || ! is_string($place['area_id'] ?? null) || $place['area_id'] === '') {
            return null;
        }

        $area = app(AddressDirectory::class)->find($place['area_id']);

        if ($area === null) {
            return null;
        }

        $district = BdLocation::query()->find($area->district_id);

        return [
            'detailed_address' => is_string($place['detailed_address'] ?? null) ? $place['detailed_address'] : '',
            'postcode' => is_string($place['postcode'] ?? null) ? $place['postcode'] : null,
            'location' => [
                'district' => $district === null ? null : [
                    'id' => $district->id,
                    'source_id' => $district->source_id,
                    'name_en' => $district->name_en,
                    'name_bn' => $district->name_bn,
                ],
                'upazila' => null,
                'area' => $area->toOption(),
            ],
        ];
    }

    /**
     * The blocks as a draft keeps them: what was typed, as text.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, array<string, string>>
     */
    public function forDraft(array $input): array
    {
        $kept = [];

        foreach (array_keys(self::BLOCKS) as $block) {
            $place = $input[$block.'_place'] ?? null;

            if (is_array($place)) {
                $kept[$block.'_place'] = array_map(
                    fn ($value) => mb_substr((string) $value, 0, 500),
                    array_filter(
                        array_intersect_key($place, array_flip(['area_id', 'detailed_address', 'postcode'])),
                        fn ($value) => is_string($value) && $value !== '',
                    ),
                );
            }
        }

        return array_filter($kept);
    }

    protected function current(Supplier $supplier, SupplierAddressType $type): ?SharedAddress
    {
        /** @var SharedAddress|null $address */
        $address = SharedAddress::query()
            ->where('owner_type', AddressOwnerType::Supplier->value)
            ->where('owner_id', $supplier->id)
            ->where('type', $type->value)
            ->where('status', AddressStatus::Active->value)
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->first();

        return $address;
    }
}
