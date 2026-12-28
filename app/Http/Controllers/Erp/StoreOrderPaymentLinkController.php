<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Exceptions\ResendTooSoon;
use App\Domain\Order\Actions\SendOrderPaymentLink;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Website\Models\Website;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The payment link of an online order the Partner took (D68): a fresh one to
 * copy and share however they like, or sent to the customer again by SMS
 * and/or email. Only by someone who runs the order's storefront; another
 * account's order is a 404.
 */
class StoreOrderPaymentLinkController extends Controller
{
    use ResolvesBusinessAccount;

    public function __construct(
        protected SendOrderPaymentLink $links,
    ) {}

    public function __invoke(Request $request, string $order): JsonResponse
    {
        $account = $this->businessAccountFor($request);
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        /** @var Order|null $record */
        $record = Order::query()
            ->where('public_id', $order)
            ->where('source', OrderSource::Website->value)
            ->where('business_account_id', $account->id)
            ->first();

        abort_if($record === null, 404);

        $website = $record->website_id === null ? null : Website::query()->withManualChannel()->find($record->website_id);
        abort_unless($website !== null && Gate::forUser($actor)->allows('manage', $website), 403);

        $validated = $request->validate([
            'sms' => ['sometimes', 'boolean'],
            'email' => ['sometimes', 'boolean'],
        ]);

        try {
            $link = $this->links->handle($record, (bool) ($validated['sms'] ?? false), (bool) ($validated['email'] ?? false), $actor);
        } catch (StoreOrderRefused $refused) {
            throw ValidationException::withMessages(['link' => $refused->getMessage()]);
        } catch (ResendTooSoon $tooSoon) {
            throw ValidationException::withMessages(['link' => $tooSoon->secondsRemaining > 0
                ? __('store_orders.paying.resend_wait', ['seconds' => $tooSoon->secondsRemaining])
                : $tooSoon->getMessage()]);
        }

        return new JsonResponse(['data' => [
            'url' => $link['url'],
            'expires_at' => $link['expires_at']->toIso8601String(),
            'sent' => $link['sent'],
            'message' => $link['sent'] === []
                ? __('store_orders.paying.link_ready')
                : __('store_orders.paying.link_sent.'.implode('_', $link['sent'])),
        ]]);
    }
}
