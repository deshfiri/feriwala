<?php

namespace App\Http\Controllers\Api\Storefront\V1;

use App\Domain\Location\Queries\DeliveryAreas;
use App\Domain\Order\Actions\KeepUnfinishedOrder;
use App\Domain\Order\Actions\ReviseOrderDetails;
use App\Domain\Order\Exceptions\WebsiteOrderRefused;
use App\Domain\Website\Api\StorefrontError;
use App\Domain\Website\WebsiteAddresses;
use App\Support\Localization\MobileNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * What a shopper has typed at the checkout and not sent yet (D98, contract
 * §6.0.2). A storefront passes it on as it is typed, once there is a mobile
 * number, and only while `site.checkout.unfinished_orders` says the shop wants
 * it. It is not an order: it reserves nothing and promises nothing.
 */
class UnfinishedCheckoutController extends StorefrontController
{
    public function __construct(
        protected KeepUnfinishedOrder $keep,
        protected MobileNumber $mobiles,
        protected WebsiteAddresses $addresses,
        protected DeliveryAreas $areas,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $website = $this->website($request);

        $validator = Validator::make($request->all(), [
            'reference' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]{16,64}$/'],
            'customer' => ['required', 'array'],
            'customer.mobile' => ['required', 'string', 'max:32'],
            'customer.name' => ['nullable', 'string', 'max:160'],
            'customer.email' => ['nullable', 'email', 'max:254'],
            'delivery' => ['sometimes', 'array'],
            'delivery.area_id' => ['nullable', 'string', 'max:80'],
            'delivery.line1' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.sku' => ['required', 'string', 'max:64'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000'],
            'resume_url' => ['nullable', 'string', 'max:600'],
            'locale' => ['nullable', 'string', 'in:en,bn'],
        ]);

        if ($validator->fails()) {
            return StorefrontError::respond($request, 422, 'validation_failed', 'What was typed could not be read.', ['fields' => $validator->errors()->toArray()]);
        }

        $mobile = $this->mobiles->normalise((string) $request->input('customer.mobile'));

        if ($mobile === null) {
            return StorefrontError::respond($request, 422, 'invalid_mobile_number', 'That mobile number could not be resolved.');
        }

        $resume = $request->input('resume_url');

        // Sent to the shopper later, so it must be this shop's own address.
        if (is_string($resume) && $resume !== '' && ! $this->addresses->allows($website, $resume)) {
            return StorefrontError::respond($request, 422, 'url_not_this_website', 'The link must point at this website\'s own address.');
        }

        $area = trim((string) $request->input('delivery.area_id'));
        $said = fn (string $key): ?string => ($value = trim((string) $request->input($key))) === '' ? null : $value;
        $items = [];

        foreach ((array) $request->input('items') as $item) {
            $sku = mb_strtoupper(trim((string) $item['sku']));
            $items[$sku] = ['sku' => $sku, 'quantity' => (int) $item['quantity']];
        }

        try {
            $kept = $this->keep->handle($website, [
                'reference' => (string) $request->input('reference'),
                'mobile' => $mobile,
                'name' => $said('customer.name'),
                'email' => $said('customer.email') === null ? null : mb_strtolower((string) $said('customer.email')),
                'address' => [
                    'line1' => (string) $said('delivery.line1'),
                    // Only a place Banij knows, for the order form to open on.
                    ReviseOrderDetails::AREA => $area !== '' && $this->areas->find($area) !== null ? $area : '',
                ],
                'items' => array_values($items),
                'resume_url' => is_string($resume) && $resume !== '' ? $resume : null,
                'language' => $said('locale'),
            ]);
        } catch (WebsiteOrderRefused $refused) {
            return StorefrontError::respond($request, $refused->status, $refused->errorCode, $refused->getMessage(), $refused->details);
        }

        return new JsonResponse(['data' => ['kept' => $kept !== null]], $kept === null ? 200 : 202, ['Cache-Control' => 'no-store, private']);
    }
}
