<?php

namespace App\Integrations\Courier\Webhooks;

use App\Domain\Courier\Enums\CourierProviderCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * One status callback from Pathao, RedX or Carrybee, read into the same shape:
 * the courier's parcel id, Banij's invoice (the order reference), the status
 * word and the courier's time for it.
 *
 * What each sends (their merchant panels and published plugins):
 *  - Pathao: `consignment_id`, `merchant_order_id`, `event` (`order.delivered`)
 *    or `order_status`, `updated_at`. The secret comes in `X-Pathao-Signature`.
 *    Pathao first checks the link with a `webhook_integration` call and wants
 *    202 with its integration header back.
 *  - Carrybee: like Pathao. The secret comes in `X-Carrybee-Webhook-Signature`
 *    (some panels say `X-CB-Webhook-Integration-Header`).
 *  - RedX: `tracking_number`, `invoice_number`, `status`, `timestamp`. RedX
 *    signs nothing, so the secret is in the link itself (`?token=`).
 *
 * Any courier may also send the secret as `Authorization: Bearer` or `?token=`.
 */
final class CourierCallback
{
    /** Bytes. A status push is a few hundred. */
    public const MAX_BODY = 16384;

    /** The answers Pathao and Carrybee expect, proving the link is theirs to use. */
    public const PATHAO_HANDSHAKE = ['X-Pathao-Merchant-Webhook-Integration-Secret' => 'f3992ecc-59da-4cbe-a049-a13da2018d51'];

    public const CARRYBEE_HANDSHAKE = ['X-CB-Webhook-Integration-Header' => '40489fe0-9386-4fc9-8e92-2b2fcb9d451c'];

    private const SECRET_HEADERS = [
        'pathao' => ['X-Pathao-Signature'],
        'carrybee' => ['X-Carrybee-Webhook-Signature', 'X-CB-Webhook-Integration-Header'],
        'redx' => [],
    ];

    public function __construct(
        public readonly string $parcelId,
        public readonly ?string $invoice,
        public readonly string $status,
        public readonly string $time,
    ) {}

    /**
     * Pathao's and Carrybee's "is this link working?" call. It changes nothing,
     * so it is answered before the secret is checked: Pathao may send it before
     * the secret is saved on its side.
     *
     * @param  array<mixed>  $payload
     */
    public static function isHandshake(CourierProviderCode $courier, array $payload): bool
    {
        if ($courier === CourierProviderCode::Redx) {
            return false;
        }

        $event = is_string($payload['event'] ?? null) ? CourierStatusMap::normalise($payload['event']) : '';

        return $event === 'webhook-integration' || ($event === '' && ! isset($payload['consignment_id']) && ! isset($payload['order_status']));
    }

    /**
     * The status in the body, or the names of the fields that are wrong.
     *
     * @param  array<mixed>  $payload
     * @return self|list<string>
     */
    public static function read(CourierProviderCode $courier, array $payload): self|array
    {
        $redx = $courier === CourierProviderCode::Redx;

        $parcel = $payload[$redx ? 'tracking_number' : 'consignment_id'] ?? null;
        $invoice = $payload[$redx ? 'invoice_number' : 'merchant_order_id'] ?? null;
        $status = $redx ? ($payload['status'] ?? null) : ($payload['event'] ?? $payload['order_status'] ?? null);
        $time = $payload[$redx ? 'timestamp' : 'updated_at'] ?? $payload['timestamp'] ?? $payload['updated_at'] ?? '';

        $wrong = [];

        if (! is_scalar($parcel) || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string) $parcel)) {
            $wrong[] = $redx ? 'tracking_number' : 'consignment_id';
        }

        if ($invoice !== null && (! is_scalar($invoice) || mb_strlen((string) $invoice) > 64)) {
            $wrong[] = $redx ? 'invoice_number' : 'merchant_order_id';
        }

        if (! is_string($status) || trim($status) === '' || mb_strlen($status) > 64) {
            $wrong[] = $redx ? 'status' : 'event';
        }

        if (! is_scalar($time) || mb_strlen((string) $time) > 64) {
            $wrong[] = $redx ? 'timestamp' : 'updated_at';
        }

        if ($wrong !== [] || ! is_scalar($parcel) || ! is_string($status) || ! is_scalar($time)) {
            return $wrong;
        }

        $invoice = is_scalar($invoice) ? trim((string) $invoice) : '';

        return new self((string) $parcel, $invoice === '' ? null : $invoice, trim($status), (string) $time);
    }

    /**
     * Every secret the request carries, from wherever this courier puts it.
     *
     * @return list<string>
     */
    public static function presentedSecrets(CourierProviderCode $courier, Request $request): array
    {
        $found = [];

        foreach (self::SECRET_HEADERS[$courier->value] ?? [] as $header) {
            $found[] = $request->header($header);
        }

        $found[] = $request->bearerToken();
        $found[] = $request->query('token');

        return array_values(array_filter($found, fn ($value) => is_string($value) && $value !== ''));
    }

    /** Compared whole and in constant time. */
    public static function carriesSecret(CourierProviderCode $courier, Request $request, ?string $secret): bool
    {
        if ($secret === null || $secret === '') {
            return false;
        }

        foreach (self::presentedSecrets($courier, $request) as $presented) {
            if (hash_equals($secret, $presented)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The success answer each courier expects. Pathao and Carrybee want 202 and
     * their header on every call, or they stop sending.
     */
    public static function accepted(CourierProviderCode $courier): JsonResponse
    {
        return match ($courier) {
            CourierProviderCode::Pathao => response()->json(['status' => 'success'], 202, self::PATHAO_HANDSHAKE),
            CourierProviderCode::Carrybee => response()->json(['message' => 'Event received'], 202, self::CARRYBEE_HANDSHAKE),
            default => response()->json(['status' => 'success']),
        };
    }
}
