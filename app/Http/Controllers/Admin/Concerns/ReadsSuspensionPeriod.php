<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Restriction\Enums\RestrictionLength;
use App\Domain\Restriction\Exceptions\RestrictionRefused;
use App\Domain\Supplier\Models\Supplier;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * For how long staff suspend a partner or vendor (D149), chosen from the same
 * lengths as a restriction (D137). Left out, it is until they lift it.
 */
trait ReadsSuspensionPeriod
{
    /**
     * @return array<string, list<mixed>>
     */
    protected function suspensionPeriodRules(): array
    {
        return [
            'length' => ['nullable', Rule::enum(RestrictionLength::class)],
            'ends_at' => ['nullable', 'required_if:length,'.RestrictionLength::Custom->value, 'date'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    protected function suspensionEnd(array $validated): ?CarbonImmutable
    {
        $length = RestrictionLength::from($validated['length'] ?? RestrictionLength::UntilRemoved->value);
        $custom = $validated['ends_at'] ?? null;

        try {
            return $length->resolve(
                CarbonImmutable::now(),
                // As staff picked it, in Banij's time zone.
                filled($custom) ? CarbonImmutable::parse($custom, (string) config('app.timezone')) : null,
                'ends_at',
            );
        } catch (RestrictionRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }
    }

    /**
     * What the page needs to show a suspension and to choose the length of one.
     *
     * @return array{suspended: bool, until: string|null, lengths: list<array{value: string, label: string}>}
     */
    protected function suspensionProps(BusinessAccount|Supplier $holder): array
    {
        return [
            'suspended' => $holder->isSuspended(),
            'until' => $holder->suspensionEndsAt()?->toIso8601String(),
            'lengths' => RestrictionLength::options(),
        ];
    }
}
