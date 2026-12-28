<?php

namespace App\Domain\Order;

use App\Domain\Order\Models\Order;
use App\Domain\Website\WebsiteAddresses;
use Illuminate\Support\Facades\URL;

/**
 * Where a website order's customer is sent back to after Banij handled their
 * payment (contract §6.1, D12, D41): the address the shop asked for when it
 * submitted the order, if it still belongs to that shop, or its home page —
 * never an address from the request. The outcome rides in the query
 * (`order`, `payment`), so the storefront can greet the customer before it
 * reads the order back through its signed API.
 */
class WebsiteOrderLanding
{
    public function __construct(protected WebsiteAddresses $addresses) {}

    public function for(?Order $order, string $outcome): string
    {
        $website = $order?->website;

        if ($order === null || $website === null) {
            return url('/');
        }

        // Sold under the business's own name (D144): there is no shop to go back
        // to, so Banij tells its customer how the payment went.
        if ($website->is_manual_channel) {
            return URL::signedRoute('payments.result', ['order' => $order->public_id, 'payment' => $outcome]);
        }

        $landing = $order->storefront_return_url;

        if ($landing === null || ! $this->addresses->allows($website, $landing)) {
            $landing = $this->addresses->home($website);
        }

        // A closed website, or one no domain serves (there is no Banij
        // fallback address, D125), has nowhere to send its customer but here.
        if ($landing === null) {
            return url('/');
        }

        $separator = str_contains($landing, '?') ? '&' : '?';

        return $landing.$separator.http_build_query([
            'order' => $order->public_id,
            'payment' => $outcome,
        ]);
    }
}
