<?php

namespace App\Http\Controllers\Webhook;

use App\Domain\Courier\Actions\ReceiveCourierWebhook;
use App\Domain\Courier\CourierAccounts;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Http\Controllers\Controller;
use App\Integrations\Courier\Webhooks\CourierCallback;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Status callbacks from Pathao, RedX and Carrybee: the same rules as
 * Steadfast's ({@see SteadfastWebhookController}).
 *
 * The secret Banij made is checked, whole and in constant time, before the
 * body is used. Pathao's and Carrybee's "is this link working?" call changes
 * nothing and is answered first. The body is never logged or kept.
 *
 * A parcel Banij does not know, or a repeat, gets the same success answer, so
 * this cannot be used to find out which orders exist.
 */
class CourierWebhookController extends Controller
{
    public function __invoke(Request $request, string $courier, CourierAccounts $accounts, ReceiveCourierWebhook $receive): JsonResponse
    {
        $code = CourierProviderCode::from($courier);
        $body = $request->getContent();

        if (strlen($body) > CourierCallback::MAX_BODY) {
            return response()->json(['error' => 'Payload too large'], 413);
        }

        $payload = json_decode($body, true);

        if (! is_array($payload)) {
            return response()->json(['error' => 'Expected a JSON body'], 400);
        }

        $genuine = CourierCallback::carriesSecret($code, $request, $accounts->webhookSecret($code));

        if (CourierCallback::isHandshake($code, $payload)) {
            // A link check with the right secret proves the link is set up.
            if ($genuine) {
                $accounts->markWebhookSeen($code);
            }

            return CourierCallback::accepted($code);
        }

        if (! $genuine) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $accounts->markWebhookSeen($code);

        $callback = CourierCallback::read($code, $payload);

        if (is_array($callback)) {
            // Which fields, never what they held.
            return response()->json(['error' => 'Invalid payload', 'fields' => $callback], 400);
        }

        $receive->handle($code, $callback, $body);

        return CourierCallback::accepted($code);
    }
}
