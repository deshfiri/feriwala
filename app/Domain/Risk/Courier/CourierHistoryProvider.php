<?php

namespace App\Domain\Risk\Courier;

/**
 * A service that can be asked about a customer's parcels by mobile number (D47),
 * with Banij's own account there.
 */
interface CourierHistoryProvider
{
    public function code(): string;

    /** Whether the details it needs have been entered. */
    public function isConfigured(): bool;

    /**
     * @param  string  $mobile  eleven digits, 01…
     * @return list<CourierRecord>
     *
     * @throws CourierHistoryUnavailable
     */
    public function lookup(string $mobile): array;
}
