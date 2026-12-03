<?php

namespace App\Domain\Risk\Courier;

use App\Integrations\Courier\Steadfast\SteadfastClient;
use App\Integrations\Courier\Steadfast\SteadfastCredentials;
use App\Integrations\Courier\Steadfast\SteadfastException;
use App\Integrations\Courier\Steadfast\SteadfastFailureKind;

/**
 * Steadfast's fraud check, with the keys Banij books parcels with.
 *
 * It answers a delivery rate and a band, not counts, and no rate at all for a
 * customer with no finished parcel.
 */
class SteadfastHistory implements CourierHistoryProvider
{
    public function __construct(
        protected SteadfastClient $client,
        protected SteadfastCredentials $credentials,
    ) {}

    public function code(): string
    {
        return CourierHistorySettings::STEADFAST;
    }

    public function isConfigured(): bool
    {
        return $this->credentials->areConfigured();
    }

    public function lookup(string $mobile): array
    {
        try {
            $answer = $this->client->customerScore($mobile);
        } catch (SteadfastException $exception) {
            throw match (true) {
                $exception->httpStatus === 429 => new CourierHistoryUnavailable(CourierHistoryUnavailable::BUSY),
                in_array($exception->kind, [SteadfastFailureKind::Authentication, SteadfastFailureKind::NotConfigured], true) => new CourierHistoryUnavailable(CourierHistoryUnavailable::CREDENTIALS),
                in_array($exception->kind, [SteadfastFailureKind::Timeout, SteadfastFailureKind::Unreachable], true) => new CourierHistoryUnavailable(CourierHistoryUnavailable::UNREACHABLE),
                default => new CourierHistoryUnavailable(CourierHistoryUnavailable::UNEXPECTED),
            };
        }

        $ratio = $answer['delivery_ratio'] ?? null;
        $band = $answer['volume_band'] ?? null;
        $reports = $answer['total_reports'] ?? 0;

        return [new CourierRecord(
            courier: 'steadfast',
            successRate: is_numeric($ratio) ? max(0, min(100, (int) round((float) $ratio))) : null,
            rating: in_array($band, ['none', 'low', 'medium', 'high', 'very_high'], true) ? 'volume_'.$band : null,
            reports: is_numeric($reports) ? max(0, (int) $reports) : 0,
        )];
    }
}
